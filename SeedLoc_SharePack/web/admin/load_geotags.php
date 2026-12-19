<?php
// load_geotags.php - High Performance Geotags Loader (Versi SharePack Tanpa QR)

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
    list($where, $params) = buildWhere('geotags', $pdo);
    $w_sql = !empty($where) ? "WHERE " . implode(' AND ', $where) : "";

    $count_sql = "SELECT COUNT(geotags.id) FROM geotags LEFT JOIN projects ON geotags.projectId = projects.projectId $w_sql";
    $stmt = $pdo->prepare($count_sql);
    $stmt->execute($params);
    $total_rows = (int)$stmt->fetchColumn();

    $sql = "SELECT geotags.id AS raw_id, geotags.id, geotags.id AS geotag_id,
                   geotags.projectId, geotags.itemType, geotags.locationName,
                   geotags.latitude, geotags.longitude, geotags.timestamp,
                   geotags.`condition`, geotags.photoPath, geotags.details,
                   COALESCE(projects.officers, '-') AS officers,
                   'geotag' AS source_table,
                   CONCAT('#', geotags.id) AS display_id,
                   CONCAT('g_', geotags.id) AS composite_id
            FROM geotags
            LEFT JOIN projects ON geotags.projectId = projects.projectId
            $w_sql
            ORDER BY geotags.id DESC
            LIMIT $per_page OFFSET $offset";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $data = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $total_pages = max(1, (int)ceil($total_rows / $per_page));
    $formatted_data = [];
    $no_urut = $offset + 1;

    foreach ($data as $row) {
        $rawPath = trim($row['photoPath'] ?? '');
        $photoUrl = '';
        $ext = strtolower(pathinfo($rawPath, PATHINFO_EXTENSION));
        if (!empty($rawPath) && in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'])) {
            $photoUrl = get_photo_url($rawPath, $photo_base_url);
        }

        $cond = $row['condition'] ?? '';
        if ($cond == 'Hidup' || $cond == 'Baik') {
            $badgeStyle = 'color:#2E7D32;background:#e8f5e9;';
        } elseif ($cond == 'Merana') {
            $badgeStyle = 'color:#856404;background:#fff3cd;';
        } else {
            $badgeStyle = 'color:#c62828;background:#ffebee;';
        }

        $raw_id = (int)$row['id'];
        $formatted_data[] = [
            'no' => $no_urut++,
            'id' => $raw_id,
            'raw_id' => $raw_id,
            'display_id' => '#' . $raw_id,
            'source_table' => 'geotag',
            'geotag_id' => $raw_id,
            'composite_id' => 'g_' . $raw_id,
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
    http_response_code(200);
    echo json_encode([
        'status' => 'error',
        'message' => 'Database / Server Error: ' . $e->getMessage(),
        'data' => [],
        'pagination' => ['current_page' => 1, 'total_pages' => 1, 'total_rows' => 0]
    ]);
}
?>
