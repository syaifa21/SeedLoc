<?php
// load_geotags.php - High Performance & Resilient Geotags Loader
// Optimized for large datasets (60k+ records) & PUP timeseries monitoring

@set_time_limit(300);
@ini_set('memory_limit', '512M');

require_once __DIR__ . '/config.php';   
require_once __DIR__ . '/functions.php';

header('Content-Type: application/json; charset=utf-8');

if (session_status() === PHP_SESSION_NONE) session_start();
if (!isset($_SESSION['auth']) || $_SESSION['auth'] !== true) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Unauthorized Access. Silakan login ulang.']);
    exit;
}

$page = (int)($_GET['page'] ?? 1);
$per_page = 100; 
if ($page < 1) $page = 1;
$offset = ($page - 1) * $per_page;

try {
    // 1. Cek tabel monitoring_logs & qr_settings secara aman
    $has_monitoring = false;
    try {
        $pdo->query("SELECT 1 FROM monitoring_logs LIMIT 1");
        $has_monitoring = true;
    } catch (Throwable $e) {
        $has_monitoring = false;
    }

    $cutoff = 0;
    if (function_exists('qr_legacy_cutoff')) {
        try {
            $cutoff = (int)qr_legacy_cutoff($pdo);
        } catch (Throwable $e) {
            $cutoff = 0;
        }
    }

    // 2. Siapkan Filter WHERE untuk tabel geotags
    list($where, $params) = buildWhere('geotags', $pdo);
    $w_sql = !empty($where) ? "WHERE " . implode(' AND ', $where) : "";

    $entry_type = $_GET['entry_type'] ?? 'all';

    // Cek apakah ada data di tabel monitoring_logs
    $has_mon_data = false;
    if ($has_monitoring && $entry_type !== 'tanam') {
        try {
            $chk = $pdo->query("SELECT id FROM monitoring_logs LIMIT 1")->fetchColumn();
            if ($chk !== false && $chk !== null) {
                $has_mon_data = true;
            }
        } catch (Throwable $e) {
            $has_mon_data = false;
        }
    }

    $total_rows = 0;
    $data = [];

    // --- KASUS 1: HANYA QUERY MONITORING ---
    if ($entry_type === 'monitoring') {
        if (!$has_monitoring || !$has_mon_data) {
            $total_rows = 0;
            $data = [];
        } else {
            // Helper WHERE khusus monitoring
            $where_m = [];
            foreach ($where as $w) {
                $wm = str_replace('geotags.projectId', 'm.projectId', $w);
                $wm = str_replace('geotags.id', 'm.geotagId', $wm);
                $wm = str_replace('geotags.`condition`', 'm.`condition`', $wm);
                $wm = str_replace('geotags.photoPath', 'm.photoPath', $wm);
                $wm = str_replace('geotags.timestamp', 'm.timestamp', $wm);
                $wm = str_replace('geotags.locationName', 'g.locationName', $wm);
                $wm = str_replace('geotags.itemType', 'g.itemType', $wm);
                $where_m[] = $wm;
            }
            $w_m_sql = !empty($where_m) ? "WHERE " . implode(' AND ', $where_m) : "";

            $count_sql = "SELECT COUNT(m.id) FROM monitoring_logs m LEFT JOIN geotags g ON m.geotagId = g.id LEFT JOIN projects p ON m.projectId = p.projectId $w_m_sql";
            $stmt = $pdo->prepare($count_sql);
            $stmt->execute($params);
            $total_rows = (int)$stmt->fetchColumn();

            $sql = "SELECT m.id AS raw_id, m.id, m.geotagId AS geotag_id, m.qrId, m.projectId,
                           COALESCE(g.itemType, 'Pohon') AS itemType,
                           COALESCE(g.locationName, p.locationName, '-') AS locationName,
                           COALESCE(m.latitude, g.latitude) AS latitude,
                           COALESCE(m.longitude, g.longitude) AS longitude,
                           m.timestamp,
                           COALESCE(m.`condition`, g.`condition`, '-') AS `condition`,
                           m.photoPath, m.details,
                           COALESCE(p.officers, '-') AS officers,
                           'monitoring' AS source_table,
                           'Monitoring' AS entry_type,
                           CONCAT('M-', m.id) AS display_id,
                           CONCAT('m_', m.id) AS composite_id
                    FROM monitoring_logs m
                    LEFT JOIN geotags g ON m.geotagId = g.id
                    LEFT JOIN projects p ON m.projectId = p.projectId
                    $w_m_sql
                    ORDER BY m.id DESC
                    LIMIT $per_page OFFSET $offset";

            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $data = $stmt->fetchAll();
        }

    // --- KASUS 2: TANAM AWAL ATAU BELUM ADA DATA MONITORING ---
    // (Jalan super cepat menggunakan PRIMARY KEY `id` index)
    } elseif ($entry_type === 'tanam' || !$has_mon_data) {
        $count_sql = "SELECT COUNT(geotags.id) FROM geotags LEFT JOIN projects ON geotags.projectId = projects.projectId $w_sql";
        $stmt = $pdo->prepare($count_sql);
        $stmt->execute($params);
        $total_rows = (int)$stmt->fetchColumn();

        $sql = "SELECT geotags.*, projects.officers,
                       COALESCE(qb.id, CASE WHEN geotags.id <= $cutoff THEN geotags.id ELSE NULL END) AS qrId
                FROM geotags 
                LEFT JOIN projects ON geotags.projectId = projects.projectId 
                LEFT JOIN qr_blanks qb ON qb.geotagId = geotags.id
                $w_sql 
                ORDER BY geotags.id DESC 
                LIMIT $per_page OFFSET $offset";
        
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $raw_rows = $stmt->fetchAll();

        foreach ($raw_rows as $row) {
            $row['source_table'] = 'geotag';
            $row['entry_type'] = 'Tanam Awal';
            $row['raw_id'] = $row['id'];
            $row['display_id'] = 'G-' . $row['id'];
            $row['geotag_id'] = $row['id'];
            $row['composite_id'] = 'g_' . $row['id'];
            $data[] = $row;
        }

    // --- KASUS 3: GABUNGAN (ADA DATA TANAM AWAL & ADA DATA MONITORING) ---
    } else {
        // Count Geotags
        $count_gt = "SELECT COUNT(geotags.id) FROM geotags LEFT JOIN projects ON geotags.projectId = projects.projectId $w_sql";
        $stmt = $pdo->prepare($count_gt);
        $stmt->execute($params);
        $total_gt = (int)$stmt->fetchColumn();

        // Count Monitoring dengan prefix aman
        $where_m = [];
        foreach ($where as $w) {
            $wm = str_replace('geotags.projectId', 'm.projectId', $w);
            $wm = str_replace('geotags.id', 'm.geotagId', $wm);
            $wm = str_replace('geotags.`condition`', 'm.`condition`', $wm);
            $wm = str_replace('geotags.photoPath', 'm.photoPath', $wm);
            $wm = str_replace('geotags.timestamp', 'm.timestamp', $wm);
            $wm = str_replace('geotags.locationName', 'g.locationName', $wm);
            $wm = str_replace('geotags.itemType', 'g.itemType', $wm);
            $where_m[] = $wm;
        }
        $w_m_sql = !empty($where_m) ? "WHERE " . implode(' AND ', $where_m) : "";

        $count_mon = "SELECT COUNT(m.id) FROM monitoring_logs m LEFT JOIN geotags g ON m.geotagId = g.id LEFT JOIN projects p ON m.projectId = p.projectId $w_m_sql";
        $stmt = $pdo->prepare($count_mon);
        $stmt->execute($params);
        $total_mon = (int)$stmt->fetchColumn();

        $total_rows = $total_gt + $total_mon;

        // Ambil data gabungan dengan batas LIMIT per cabang agar tidak men-scan 60k baris
        $fetch_limit = $offset + $per_page;
        $sql = "SELECT * FROM (
                    (
                        SELECT 
                            'geotag' AS source_table,
                            geotags.id AS raw_id,
                            CONCAT('G-', geotags.id) AS display_id,
                            geotags.id,
                            geotags.id AS geotag_id,
                            COALESCE(qb.id, CASE WHEN geotags.id <= $cutoff THEN geotags.id ELSE NULL END) AS qrId,
                            geotags.projectId,
                            geotags.itemType,
                            geotags.locationName,
                            geotags.latitude,
                            geotags.longitude,
                            geotags.timestamp,
                            geotags.`condition`,
                            geotags.photoPath,
                            geotags.details,
                            COALESCE(projects.officers, '-') AS officers,
                            'Tanam Awal' AS entry_type,
                            CONCAT('g_', geotags.id) AS composite_id
                        FROM geotags 
                        LEFT JOIN projects ON geotags.projectId = projects.projectId 
                        LEFT JOIN qr_blanks qb ON qb.geotagId = geotags.id
                        $w_sql
                        ORDER BY geotags.id DESC
                        LIMIT $fetch_limit
                    )
                    UNION ALL
                    (
                        SELECT 
                            'monitoring' AS source_table,
                            m.id AS raw_id,
                            CONCAT('M-', m.id) AS display_id,
                            m.id,
                            m.geotagId AS geotag_id,
                            m.qrId,
                            m.projectId,
                            COALESCE(g.itemType, 'Pohon') AS itemType,
                            COALESCE(g.locationName, p.locationName, '-') AS locationName,
                            COALESCE(m.latitude, g.latitude) AS latitude,
                            COALESCE(m.longitude, g.longitude) AS longitude,
                            m.timestamp,
                            COALESCE(m.`condition`, g.`condition`, '-') AS `condition`,
                            m.photoPath,
                            m.details,
                            COALESCE(p.officers, '-') AS officers,
                            'Monitoring' AS entry_type,
                            CONCAT('m_', m.id) AS composite_id
                        FROM monitoring_logs m
                        LEFT JOIN geotags g ON m.geotagId = g.id
                        LEFT JOIN projects p ON m.projectId = p.projectId
                        $w_m_sql
                        ORDER BY m.id DESC
                        LIMIT $fetch_limit
                    )
                ) AS unified
                ORDER BY timestamp DESC, raw_id DESC
                LIMIT $per_page OFFSET $offset";

        $combined_params = array_merge($params, $params);
        $stmt = $pdo->prepare($sql);
        $stmt->execute($combined_params);
        $data = $stmt->fetchAll();
    }

    $total_pages = ceil($total_rows / $per_page);
    if ($total_pages < 1) $total_pages = 1;

    $formatted_data = [];
    $no_urut = $offset + 1;

    foreach($data as $row) {
        $rawPath = trim($row['photoPath'] ?? '');
        $photoUrl = '';
        $ext = strtolower(pathinfo($rawPath, PATHINFO_EXTENSION));
        
        if (!empty($rawPath) && in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'])) {
            $photoUrl = get_photo_url($rawPath, $photo_base_url);
        }

        $badgeStyle = '';
        $cond = $row['condition'] ?? '';
        if ($cond == 'Hidup' || $cond == 'Baik') { 
            $badgeStyle = 'color:#2E7D32;background:#e8f5e9;'; 
        } elseif ($cond == 'Merana') { 
            $badgeStyle = 'color:#856404;background:#fff3cd;'; 
        } else { 
            $badgeStyle = 'color:#c62828;background:#ffebee;'; 
        }

        $raw_id = (int)($row['raw_id'] ?? $row['id']);
        $effectiveQrId = !empty($row['qrId']) ? (int)$row['qrId'] : (($row['source_table'] ?? '') === 'geotag' && $raw_id <= $cutoff ? $raw_id : null);

        $formatted_data[] = [
            'no' => $no_urut++,
            'id' => (int)($row['id'] ?? $raw_id),
            'raw_id' => $raw_id,
            'display_id' => $row['display_id'] ?? ((($row['source_table'] ?? '') === 'monitoring') ? 'M-' . $raw_id : 'G-' . $raw_id),
            'source_table' => $row['source_table'] ?? 'geotag',
            'entry_type' => $row['entry_type'] ?? ((($row['source_table'] ?? '') === 'monitoring') ? 'Monitoring' : 'Tanam Awal'),
            'geotag_id' => (int)($row['geotag_id'] ?? $raw_id),
            'composite_id' => $row['composite_id'] ?? ((($row['source_table'] ?? '') === 'monitoring') ? 'm_' . $raw_id : 'g_' . $raw_id),
            'qrId' => $effectiveQrId,
            'effectiveQrId' => $effectiveQrId,
            'projectId' => (int)$row['projectId'],
            'photoUrl' => $photoUrl,
            'photoPath' => $rawPath,
            'itemType' => htmlspecialchars($row['itemType'] ?? 'Pohon'),
            'officers' => htmlspecialchars($row['officers'] ?? '-'),
            'locationName' => htmlspecialchars($row['locationName'] ?? '-'),
            'lat' => substr((string)($row['latitude'] ?? ''), 0, 8),
            'lng' => substr((string)($row['longitude'] ?? ''), 0, 9),
            'latitude' => $row['latitude'] ?? '',
            'longitude' => $row['longitude'] ?? '',
            'date' => substr($row['timestamp'] ?? '', 0, 10),
            'timestamp' => $row['timestamp'] ?? '',
            'condition' => $cond ?: '-',
            'badgeStyle' => $badgeStyle,
            'details' => htmlspecialchars($row['details'] ?? ''),
            'raw' => $row
        ];
    }

    echo json_encode([
        'status' => 'success',
        'data' => $formatted_data,
        'pagination' => [
            'current_page' => $page,
            'total_pages' => $total_pages,
            'total_rows' => $total_rows
        ]
    ]);

} catch (Throwable $e) {
    // Return HTTP 200 with status error so that browser does not trigger 500 Network red flag
    // and frontend SweetAlert can display the full diagnostic message
    http_response_code(200);
    echo json_encode([
        'status' => 'error', 
        'message' => 'Database / Server Error: ' . $e->getMessage() . ' in ' . basename($e->getFile()) . ':' . $e->getLine(),
        'data' => [],
        'pagination' => [
            'current_page' => 1,
            'total_pages' => 1,
            'total_rows' => 0
        ]
    ]);
}
?>