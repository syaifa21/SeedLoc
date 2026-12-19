<?php
// ==============================================================================
// SeedLoc - Dashboard Publik Pemantauan Pohon & Geotagging
// Modern, Responsive, & High-Performance Public Geospatial Dashboard
// Sesuai Grup Project yang Ditetapkan oleh Admin
// ==============================================================================

// --- 1. KONEKSI DATABASE FLEKSIBEL & ROBUST ---
$db_connected = false;
$conn = null;

$candidate_db_files = [
    __DIR__ . '/api/db.php',
    __DIR__ . '/../api/db.php',
    dirname(__DIR__) . '/api/db.php',
];

foreach ($candidate_db_files as $f) {
    if (file_exists($f)) {
        require_once $f;
        if (class_exists('Database')) {
            try {
                $db = new Database();
                $conn = $db->getConnection();
                if ($conn) {
                    $db_connected = true;
                    break;
                }
            } catch (Exception $e) {
                // Lanjut ke fallback jika gagal
            }
        }
    }
}

// Fallback koneksi manual PDO jika class Database tidak ditemukan atau gagal
if (!$db_connected || !$conn) {
    $db_host = defined('DB_HOST') ? DB_HOST : 'localhost';
    $db_port = defined('DB_PORT') ? DB_PORT : '3306';
    $db_name = defined('DB_NAME') ? DB_NAME : 'seedlocm_apk';
    $db_user = defined('DB_USER') ? DB_USER : 'seedlocm_ali';
    $db_pass = defined('DB_PASS') ? DB_PASS : 'alialiali123!';

    try {
        $dsn = "mysql:host=$db_host;port=$db_port;dbname=$db_name;charset=utf8mb4";
        $conn = new PDO($dsn, $db_user, $db_pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
        ]);
        $db_connected = true;
    } catch (PDOException $e) {
        die("<h3>Koneksi Database Gagal:</h3> " . htmlspecialchars($e->getMessage()));
    }
}

header('Content-Type: text/html; charset=utf-8');

// --- 2. LOGIC FETCH DATA & FILTERING SESUAI GRUP PROJECT ADMIN ---

function fetch_all_project_groups($conn)
{
    try {
        $check = $conn->query("SHOW TABLES LIKE 'project_groups'")->rowCount();
        if ($check > 0) {
            $stmt = $conn->query("SELECT * FROM project_groups ORDER BY id DESC");
            return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }
    } catch (Exception $e) {
    }
    return [];
}

function fetch_group_details($conn, $groupId)
{
    if (empty($groupId) || $groupId === 'all')
        return null;
    try {
        $stmt = $conn->prepare("SELECT * FROM project_groups WHERE id = ?");
        $stmt->execute([(int) $groupId]);
        $group = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($group) {
            $stmt_p = $conn->prepare("SELECT projectId, activityName, locationName, officers FROM projects WHERE groupId = ? ORDER BY projectId DESC");
            $stmt_p->execute([(int) $groupId]);
            $group['projects'] = $stmt_p->fetchAll(PDO::FETCH_ASSOC) ?: [];
            return $group;
        }
    } catch (Exception $e) {
    }
    return null;
}

function fetch_latest_project($conn)
{
    try {
        $stmt = $conn->query("SELECT * FROM projects ORDER BY created_at DESC LIMIT 1");
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Exception $e) {
        return null;
    }
}

function ensure_public_3mode_columns($conn)
{
    static $hasCols = null;
    if ($hasCols !== null) return $hasCols;
    try {
        $existing = [];
        $st = $conn->query("SHOW COLUMNS FROM geotags");
        while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            $existing[strtolower($row['Field'])] = true;
        }
        $adds = [];
        if (empty($existing['activitymode'])) $adds[] = "ADD COLUMN activityMode varchar(32) NOT NULL DEFAULT 'penanaman'";
        if (empty($existing['plotnumber']))   $adds[] = "ADD COLUMN plotNumber varchar(64) NOT NULL DEFAULT ''";
        if (empty($existing['subtype']))      $adds[] = "ADD COLUMN subType varchar(64) NOT NULL DEFAULT ''";
        if (empty($existing['countqty']))     $adds[] = "ADD COLUMN countQty int(11) DEFAULT NULL";
        if (!empty($adds)) {
            $sqlAlter = "ALTER TABLE geotags " . implode(", ", $adds);
            try {
                $conn->exec($sqlAlter . ", ALGORITHM=INSTANT");
            } catch (Throwable $e1) {
                $conn->exec($sqlAlter);
            }
            $existing['activitymode'] = true;
        }
        $hasCols = !empty($existing['activitymode']);
    } catch (Throwable $e) {
        $hasCols = false;
    }
    return $hasCols;
}

function build_filter_query($search, $condition, $start, $end, $groupId = 'all', $mode = 'all', $has3ModeCols = true)
{
    $sql = " FROM geotags";
    $where = [];
    $params = [];

    // Filter Mode Kegiatan (Penanaman, Pemantauan, Penilaian)
    if ($has3ModeCols && !empty($mode) && $mode !== 'all') {
        if ($mode === 'penanaman') {
            $where[] = "COALESCE(NULLIF(geotags.activityMode, ''), 'penanaman') = 'penanaman'";
        } elseif (in_array($mode, ['pemantauan', 'penilaian'], true)) {
            $where[] = "geotags.activityMode = ?";
            $params[] = $mode;
        }
    }

    // Filter Berdasarkan Group Project yang Disetting Admin
    if (!empty($groupId) && $groupId !== 'all') {
        $where[] = "geotags.projectId IN (SELECT projectId FROM projects WHERE groupId = ?)";
        $params[] = (int) $groupId;
    }

    // Pencarian Multi-Kolom
    if (!empty($search)) {
        if ($has3ModeCols) {
            $where[] = "(id LIKE ? OR itemType LIKE ? OR locationName LIKE ? OR details LIKE ? OR `condition` LIKE ? OR projectId LIKE ? OR plotNumber LIKE ?)";
        } else {
            $where[] = "(id LIKE ? OR itemType LIKE ? OR locationName LIKE ? OR details LIKE ? OR `condition` LIKE ? OR projectId LIKE ?)";
        }
        $term = "%" . trim($search) . "%";
        $params[] = $term;
        $params[] = $term;
        $params[] = $term;
        $params[] = $term;
        $params[] = $term;
        $params[] = $term;
        if ($has3ModeCols) {
            $params[] = $term;
        }
    }

    // Filter Kondisi
    if (!empty($condition) && $condition !== 'all') {
        $where[] = "`condition` = ?";
        $params[] = $condition;
    }

    // Filter Rentang Tanggal
    if (!empty($start)) {
        $where[] = "timestamp >= ?";
        $params[] = $start . ' 00:00:00';
    }
    if (!empty($end)) {
        $where[] = "timestamp <= ?";
        $params[] = $end . ' 23:59:59';
    }

    if (!empty($where)) {
        $sql .= " WHERE " . implode(' AND ', $where);
    }

    return ['sql' => $sql, 'params' => $params];
}

function fetch_geotags_map($conn, $base_query, $params, $has3ModeCols = true)
{
    $modeCols = $has3ModeCols
        ? "COALESCE(NULLIF(activityMode, ''), 'penanaman') AS activityMode, COALESCE(plotNumber, '') AS plotNumber, COALESCE(subType, '') AS subType, countQty"
        : "'penanaman' AS activityMode, '' AS plotNumber, '' AS subType, NULL AS countQty";
    $sql = "SELECT id, latitude, longitude, itemType, locationName, `condition`, photoPath, details, timestamp, projectId, $modeCols " . $base_query . " ORDER BY id DESC";
    $stmt = $conn->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function fetch_geotags_table($conn, $base_query, $params, $limit, $offset, $has3ModeCols = true)
{
    $modeCols = $has3ModeCols
        ? "COALESCE(NULLIF(activityMode, ''), 'penanaman') AS activityMode, COALESCE(plotNumber, '') AS plotNumber, COALESCE(subType, '') AS subType, countQty"
        : "'penanaman' AS activityMode, '' AS plotNumber, '' AS subType, NULL AS countQty";
    $sql = "SELECT id, latitude, longitude, itemType, locationName, `condition`, photoPath, details, timestamp, projectId, $modeCols " . $base_query . " ORDER BY id DESC LIMIT $limit OFFSET $offset";
    $stmt = $conn->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function count_records($conn, $base_query, $params)
{
    $sql = "SELECT COUNT(*) " . $base_query;
    $stmt = $conn->prepare($sql);
    $stmt->execute($params);
    return (int) $stmt->fetchColumn();
}

function count_distinct_locations($conn, $base_query, $params)
{
    $sql = "SELECT COUNT(DISTINCT locationName) " . $base_query;
    $stmt = $conn->prepare($sql);
    $stmt->execute($params);
    return (int) $stmt->fetchColumn();
}

function fetch_stats_data($conn, $base_query, $params)
{
    $sql = "SELECT `condition`, COUNT(*) as total " . $base_query . " GROUP BY `condition`";
    $stmt = $conn->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];
}

// --- 3. PARAMETER REQUEST & RESOLVE GRUP ADMIN ---
$limit = 15;
$page = isset($_GET['page']) ? max(1, (int) $_GET['page']) : 1;
$offset = ($page - 1) * $limit;

@ini_set('memory_limit', '512M');
@set_time_limit(120);
$has3ModeCols = ensure_public_3mode_columns($conn);

$search = trim($_GET['search'] ?? '');
$cond = $_GET['condition'] ?? 'all';
$mode = $_GET['mode'] ?? 'all';
if (!in_array($mode, ['all', 'penanaman', 'pemantauan', 'penilaian'], true)) {
    $mode = 'all';
}
$start = $_GET['start_date'] ?? '';
$end = $_GET['end_date'] ?? '';
$view = $_GET['view'] ?? 'map';
if (!in_array($view, ['map', 'gallery', 'table'])) {
    $view = 'map';
}

// Deteksi Pengaturan Grup dari Admin
$public_group_candidates = [
    __DIR__ . '/public_group.json',
    __DIR__ . '/admin/public_group.json',
];

$admin_public_gid = null;
foreach ($public_group_candidates as $pg_path) {
    if (file_exists($pg_path)) {
        $json_data = @json_decode(file_get_contents($pg_path), true);
        if (isset($json_data['groupId'])) {
            $admin_public_gid = $json_data['groupId'];
            break;
        }
    }
}

$all_groups = fetch_all_project_groups($conn);

// Tentukan groupId yang ditetapkan khusus dari Kelola Grup Project
$default_groupId = 'all';
if ($admin_public_gid !== null && $admin_public_gid !== '') {
    $default_groupId = (string) $admin_public_gid;
} elseif (!empty($all_groups)) {
    $default_groupId = (string) $all_groups[0]['id'];
}

// Jika disetel grup spesifik oleh admin dari Kelola Grup Project, kunci dashboard publik ke grup tersebut
$is_locked_by_admin = ($admin_public_gid !== null && $admin_public_gid !== '' && $admin_public_gid !== 'all');
$selected_group = $is_locked_by_admin ? (string) $admin_public_gid : (isset($_GET['groupId']) ? $_GET['groupId'] : (string) $default_groupId);
$current_group_info = fetch_group_details($conn, $selected_group);

// Bangun query filter dengan memperhitungkan Group Project & Mode Kegiatan
$filter = build_filter_query($search, $cond, $start, $end, $selected_group, $mode, $has3ModeCols);

$total_records = count_records($conn, $filter['sql'], $filter['params']);
$total_locations = count_distinct_locations($conn, $filter['sql'], $filter['params']);
$total_pages = ceil($total_records / $limit) ?: 1;

$geotags_map = ($view !== 'table') ? fetch_geotags_map($conn, $filter['sql'], $filter['params'], $has3ModeCols) : [];
$geotags_table = ($view === 'table') ? fetch_geotags_table($conn, $filter['sql'], $filter['params'], $limit, $offset, $has3ModeCols) : [];
$chart_data = fetch_stats_data($conn, $filter['sql'], $filter['params']);
$latest_project = fetch_latest_project($conn);

// Ringkasan Statistik Kondisi
$count_hidup = ($chart_data['Hidup'] ?? 0) + ($chart_data['Baik'] ?? 0);
$count_merana = ($chart_data['Merana'] ?? 0) + ($chart_data['Rusak'] ?? 0) + ($chart_data['Cukup'] ?? 0);
$count_mati = ($chart_data['Mati'] ?? 0) + ($chart_data['Buruk'] ?? 0);

$pct_hidup = $total_records > 0 ? round(($count_hidup / $total_records) * 100, 1) : 0;
$pct_merana = $total_records > 0 ? round(($count_merana / $total_records) * 100, 1) : 0;
$pct_mati = $total_records > 0 ? round(($count_mati / $total_records) * 100, 1) : 0;

$proto = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' || (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443)) ? "https://" : "http://";
$host = $_SERVER['HTTP_HOST'] ?? 'seedloc.my.id';
$photo_base_url = $proto . $host . '/api/';
$geotags_json = json_encode($geotags_map, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);

function build_url($params = [])
{
    $current = $_GET;
    return '?' . http_build_query(array_merge($current, $params));
}
?>
<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=5.0">
    <title>SeedLoc - Portal Publik Monitoring Geotagging Pohon</title>
    <meta name="description"
        content="Dashboard publik pemantauan sebaran pohon, evaluasi kesehatan bibit/tanaman, dan data spasial geotagging SeedLoc secara real-time sesuai grup project yang diset admin.">
    <link rel="icon" href="https://seedloc.my.id/logo.png" type="image/png">

    <!-- Google Fonts: Plus Jakarta Sans -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@300;400;500;600;700;800&display=swap"
        rel="stylesheet">

    <!-- Font Awesome 6 -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">

    <!-- Leaflet & Leaflet MarkerCluster -->
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
    <link rel="stylesheet" href="https://unpkg.com/leaflet.markercluster@1.4.1/dist/MarkerCluster.css" />
    <link rel="stylesheet" href="https://unpkg.com/leaflet.markercluster@1.4.1/dist/MarkerCluster.Default.css" />

    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
    <script src="https://unpkg.com/leaflet.markercluster@1.4.1/dist/leaflet.markercluster.js"></script>

    <style>
        :root {
            --primary: #059669;
            --primary-dark: #064e3b;
            --primary-light: #10b981;
            --primary-bg: #ecfdf5;
            --accent-hidup: #10b981;
            --accent-merana: #f59e0b;
            --accent-mati: #ef4444;
            --bg-body: #f8fafc;
            --surface-card: #ffffff;
            --surface-border: #e2e8f0;
            --text-main: #0f172a;
            --text-muted: #64748b;
            --text-sub: #94a3b8;
            --radius-lg: 16px;
            --radius-md: 12px;
            --radius-sm: 8px;
            --shadow-sm: 0 1px 3px rgba(0, 0, 0, 0.05);
            --shadow-card: 0 4px 20px -2px rgba(15, 23, 42, 0.05), 0 2px 6px -1px rgba(15, 23, 42, 0.02);
            --shadow-lg: 0 20px 25px -5px rgba(15, 23, 42, 0.08), 0 8px 10px -6px rgba(15, 23, 42, 0.04);
            --transition-smooth: all 0.25s cubic-bezier(0.4, 0, 0.2, 1);
        }

        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        body {
            font-family: 'Plus Jakarta Sans', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
            background-color: var(--bg-body);
            color: var(--text-main);
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            overflow-x: hidden;
            line-height: 1.5;
            -webkit-font-smoothing: antialiased;
        }

        /* Top Navigation Header */
        .site-header {
            background: rgba(255, 255, 255, 0.95);
            backdrop-filter: blur(12px);
            -webkit-backdrop-filter: blur(12px);
            border-bottom: 1px solid var(--surface-border);
            position: sticky;
            top: 0;
            z-index: 1000;
            box-shadow: 0 2px 10px rgba(0, 0, 0, 0.02);
        }

        .header-inner {
            max-width: 1440px;
            margin: 0 auto;
            padding: 12px 24px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
        }

        .brand-group {
            display: flex;
            align-items: center;
            gap: 14px;
            text-decoration: none;
            color: inherit;
        }

        .brand-logo-wrap {
            position: relative;
            width: 44px;
            height: 44px;
            background: linear-gradient(135deg, #ecfdf5 0%, #d1fae5 100%);
            border: 1px solid #a7f3d0;
            border-radius: var(--radius-md);
            display: flex;
            align-items: center;
            justify-content: center;
            box-shadow: 0 4px 10px rgba(5, 150, 105, 0.12);
        }

        .brand-logo-wrap img {
            width: 30px;
            height: 30px;
            object-fit: contain;
        }

        .brand-info h1 {
            font-size: 19px;
            font-weight: 800;
            color: var(--primary-dark);
            letter-spacing: -0.02em;
            display: flex;
            align-items: center;
            gap: 8px;
            line-height: 1.2;
        }

        .brand-badge {
            font-size: 10px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            background: #dcfce7;
            color: #15803d;
            padding: 2px 8px;
            border-radius: 20px;
            border: 1px solid #bbf7d0;
        }

        .brand-info p {
            font-size: 12px;
            color: var(--text-muted);
            font-weight: 500;
            margin-top: 2px;
        }

        /* View Mode Navigation Switcher */
        .view-switcher {
            display: flex;
            align-items: center;
            background: #f1f5f9;
            padding: 4px;
            border-radius: var(--radius-md);
            gap: 3px;
        }

        .view-pill {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 8px 16px;
            border-radius: 9px;
            font-size: 13px;
            font-weight: 600;
            color: var(--text-muted);
            text-decoration: none;
            transition: var(--transition-smooth);
        }

        .view-pill:hover {
            color: var(--primary);
            background: rgba(255, 255, 255, 0.6);
        }

        .view-pill.active {
            background: var(--surface-card);
            color: var(--primary-dark);
            box-shadow: var(--shadow-sm);
        }

        .view-pill i {
            font-size: 14px;
        }

        /* Header Quick Actions */
        .header-actions {
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .btn-header {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            padding: 8px 14px;
            border-radius: var(--radius-md);
            font-size: 12.5px;
            font-weight: 600;
            text-decoration: none;
            transition: var(--transition-smooth);
            cursor: pointer;
            border: 1px solid transparent;
        }

        .btn-guide {
            background: #f8fafc;
            color: var(--text-main);
            border-color: var(--surface-border);
        }

        .btn-guide:hover {
            background: #f1f5f9;
            color: var(--primary-dark);
        }

        .btn-admin {
            background: linear-gradient(135deg, var(--primary) 0%, var(--primary-dark) 100%);
            color: #ffffff;
            box-shadow: 0 2px 8px rgba(5, 150, 105, 0.25);
        }

        .btn-admin:hover {
            opacity: 0.95;
            transform: translateY(-1px);
        }

        /* Main Container */
        .app-main {
            flex: 1;
            max-width: 1440px;
            width: 100%;
            margin: 0 auto;
            padding: 20px 24px 40px;
            display: flex;
            flex-direction: column;
            gap: 20px;
        }

        /* Hero Group Project Showcase Banner */
        .group-hero-card {
            background: linear-gradient(135deg, #064e3b 0%, #065f46 60%, #047857 100%);
            border-radius: var(--radius-lg);
            padding: 22px 28px;
            color: #ffffff;
            box-shadow: var(--shadow-card);
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 20px;
            position: relative;
            overflow: hidden;
        }

        .group-hero-card::before {
            content: '';
            position: absolute;
            top: -50px;
            right: -50px;
            width: 200px;
            height: 200px;
            background: radial-gradient(circle, rgba(16, 185, 129, 0.25) 0%, rgba(0, 0, 0, 0) 70%);
            border-radius: 50%;
            pointer-events: none;
        }

        .group-hero-content {
            flex: 1;
            min-width: 280px;
            position: relative;
            z-index: 2;
        }

        .group-hero-meta {
            display: flex;
            align-items: center;
            gap: 10px;
            margin-bottom: 8px;
            flex-wrap: wrap;
        }

        .group-tag-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: rgba(255, 255, 255, 0.15);
            backdrop-filter: blur(8px);
            padding: 4px 12px;
            border-radius: 20px;
            font-size: 11.5px;
            font-weight: 700;
            letter-spacing: 0.04em;
            text-transform: uppercase;
            border: 1px solid rgba(255, 255, 255, 0.2);
        }

        .group-tag-admin {
            background: #dcfce7;
            color: #14532d;
            border-color: #86efac;
        }

        .group-hero-title {
            font-size: 22px;
            font-weight: 800;
            letter-spacing: -0.02em;
            margin-bottom: 6px;
            color: #ffffff;
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .group-hero-desc {
            font-size: 13.5px;
            color: #d1fae5;
            line-height: 1.5;
            max-width: 800px;
        }

        .group-project-chips {
            display: flex;
            align-items: center;
            gap: 8px;
            margin-top: 12px;
            flex-wrap: wrap;
        }

        .project-chip {
            background: rgba(0, 0, 0, 0.2);
            border: 1px solid rgba(255, 255, 255, 0.15);
            padding: 4px 10px;
            border-radius: 8px;
            font-size: 12px;
            font-weight: 600;
            color: #ecfdf5;
            display: inline-flex;
            align-items: center;
            gap: 5px;
        }

        .group-hero-stats {
            display: flex;
            align-items: center;
            gap: 16px;
            position: relative;
            z-index: 2;
        }

        .hero-stat-box {
            background: rgba(255, 255, 255, 0.12);
            backdrop-filter: blur(8px);
            border: 1px solid rgba(255, 255, 255, 0.18);
            border-radius: var(--radius-md);
            padding: 12px 18px;
            text-align: center;
            min-width: 100px;
        }

        .hero-stat-num {
            font-size: 22px;
            font-weight: 800;
            line-height: 1.1;
        }

        .hero-stat-lbl {
            font-size: 11px;
            color: #a7f3d0;
            font-weight: 600;
            text-transform: uppercase;
            margin-top: 2px;
        }

        /* Executive KPI Statistics Grid */
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
            gap: 16px;
        }

        .stat-card {
            background: var(--surface-card);
            border: 1px solid var(--surface-border);
            border-radius: var(--radius-lg);
            padding: 18px 20px;
            box-shadow: var(--shadow-card);
            display: flex;
            align-items: center;
            gap: 16px;
            position: relative;
            overflow: hidden;
            transition: var(--transition-smooth);
        }

        .stat-card:hover {
            transform: translateY(-2px);
            box-shadow: var(--shadow-lg);
        }

        .stat-card::after {
            content: '';
            position: absolute;
            bottom: 0;
            left: 0;
            right: 0;
            height: 3px;
            background: transparent;
        }

        .stat-card.card-total::after {
            background: #3b82f6;
        }

        .stat-card.card-hidup::after {
            background: var(--accent-hidup);
        }

        .stat-card.card-merana::after {
            background: var(--accent-merana);
        }

        .stat-card.card-mati::after {
            background: var(--accent-mati);
        }

        .stat-card.card-lokasi::after {
            background: #8b5cf6;
        }

        .stat-icon {
            width: 48px;
            height: 48px;
            border-radius: var(--radius-md);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 20px;
            flex-shrink: 0;
        }

        .icon-blue {
            background: #eff6ff;
            color: #2563eb;
        }

        .icon-green {
            background: #ecfdf5;
            color: #059669;
        }

        .icon-amber {
            background: #fffbeb;
            color: #d97706;
        }

        .icon-red {
            background: #fef2f2;
            color: #dc2626;
        }

        .icon-purple {
            background: #faf5ff;
            color: #7c3aed;
        }

        .stat-details {
            flex: 1;
            min-width: 0;
        }

        .stat-label {
            font-size: 12px;
            font-weight: 600;
            color: var(--text-muted);
            text-transform: uppercase;
            letter-spacing: 0.04em;
            margin-bottom: 2px;
        }

        .stat-value-group {
            display: flex;
            align-items: baseline;
            gap: 8px;
        }

        .stat-number {
            font-size: 26px;
            font-weight: 800;
            color: var(--text-main);
            letter-spacing: -0.02em;
            line-height: 1.1;
        }

        .stat-badge {
            font-size: 11px;
            font-weight: 700;
            padding: 2px 7px;
            border-radius: 12px;
        }

        .badge-green {
            background: #dcfce7;
            color: #166534;
        }

        .badge-amber {
            background: #fef3c7;
            color: #92400e;
        }

        .badge-red {
            background: #fee2e2;
            color: #991b1b;
        }

        .stat-meta {
            font-size: 11.5px;
            color: var(--text-sub);
            margin-top: 4px;
        }

        /* Filter Controls Container */
        .filter-panel {
            background: var(--surface-card);
            border: 1px solid var(--surface-border);
            border-radius: var(--radius-lg);
            padding: 16px 20px;
            box-shadow: var(--shadow-card);
        }

        .filter-form {
            display: flex;
            align-items: flex-end;
            gap: 12px;
            flex-wrap: wrap;
        }

        .filter-col {
            flex: 1;
            min-width: 160px;
        }

        .filter-col.col-search {
            flex: 2;
            min-width: 220px;
        }

        .filter-col.col-group {
            flex: 1.8;
            min-width: 220px;
        }

        .filter-col label {
            display: block;
            font-size: 11.5px;
            font-weight: 700;
            color: var(--text-muted);
            text-transform: uppercase;
            letter-spacing: 0.03em;
            margin-bottom: 6px;
        }

        .input-group {
            position: relative;
            display: flex;
            align-items: center;
        }

        .input-icon {
            position: absolute;
            left: 12px;
            color: var(--text-sub);
            font-size: 14px;
            pointer-events: none;
        }

        .form-control {
            width: 100%;
            height: 40px;
            background: #f8fafc;
            border: 1px solid var(--surface-border);
            border-radius: var(--radius-md);
            padding: 8px 12px 8px 36px;
            font-size: 13.5px;
            color: var(--text-main);
            font-family: inherit;
            transition: var(--transition-smooth);
            outline: none;
        }

        .form-control.no-icon {
            padding-left: 12px;
        }

        .form-control:focus {
            background: #ffffff;
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(5, 150, 105, 0.12);
        }

        .filter-buttons {
            display: flex;
            gap: 8px;
            align-items: center;
        }

        .btn-submit {
            height: 40px;
            padding: 0 18px;
            background: var(--primary);
            color: white;
            border: none;
            border-radius: var(--radius-md);
            font-weight: 600;
            font-size: 13.5px;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            cursor: pointer;
            transition: var(--transition-smooth);
        }

        .btn-submit:hover {
            background: var(--primary-dark);
            transform: translateY(-1px);
        }

        .btn-reset {
            height: 40px;
            padding: 0 14px;
            background: #f1f5f9;
            color: var(--text-muted);
            border: 1px solid var(--surface-border);
            border-radius: var(--radius-md);
            display: inline-flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            text-decoration: none;
            transition: var(--transition-smooth);
        }

        .btn-reset:hover {
            background: #e2e8f0;
            color: var(--text-main);
        }

        /* Filter Badges & Results Counter */
        .filter-summary {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 10px;
            margin-top: 12px;
            padding-top: 12px;
            border-top: 1px dashed var(--surface-border);
            font-size: 12.5px;
            color: var(--text-muted);
        }

        .filter-tags {
            display: flex;
            align-items: center;
            gap: 6px;
            flex-wrap: wrap;
        }

        .tag-pill {
            background: #ecfdf5;
            color: var(--primary-dark);
            border: 1px solid #a7f3d0;
            padding: 3px 10px;
            border-radius: 20px;
            font-size: 11.5px;
            font-weight: 600;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }

        /* ==================== VIEW 1: MAP VIEW ==================== */
        .map-wrapper {
            position: relative;
            background: var(--surface-card);
            border: 1px solid var(--surface-border);
            border-radius: var(--radius-lg);
            overflow: hidden;
            box-shadow: var(--shadow-card);
        }

        #map {
            width: 100%;
            height: calc(100vh - 350px);
            min-height: 540px;
            z-index: 1;
        }

        /* Floating Controls on Map */
        .map-floating-bar {
            position: absolute;
            top: 16px;
            right: 16px;
            z-index: 1000;
            background: rgba(255, 255, 255, 0.95);
            backdrop-filter: blur(8px);
            padding: 6px;
            border-radius: var(--radius-md);
            box-shadow: 0 4px 15px rgba(0, 0, 0, 0.12);
            border: 1px solid rgba(255, 255, 255, 0.8);
            display: flex;
            gap: 6px;
        }

        .map-btn {
            background: transparent;
            border: 1px solid var(--surface-border);
            padding: 7px 12px;
            border-radius: var(--radius-sm);
            font-size: 12px;
            font-weight: 600;
            color: var(--text-main);
            cursor: pointer;
            display: flex;
            align-items: center;
            gap: 6px;
            transition: var(--transition-smooth);
        }

        .map-btn:hover,
        .map-btn.active {
            background: var(--primary);
            color: white;
            border-color: var(--primary);
        }

        .map-legend {
            position: absolute;
            bottom: 20px;
            left: 20px;
            z-index: 1000;
            background: rgba(255, 255, 255, 0.94);
            backdrop-filter: blur(8px);
            padding: 12px 16px;
            border-radius: var(--radius-md);
            box-shadow: 0 4px 15px rgba(0, 0, 0, 0.1);
            border: 1px solid rgba(255, 255, 255, 0.9);
            font-size: 12px;
            display: flex;
            flex-direction: column;
            gap: 6px;
        }

        .legend-title {
            font-weight: 700;
            font-size: 11px;
            color: var(--text-muted);
            text-transform: uppercase;
            letter-spacing: 0.05em;
            margin-bottom: 2px;
        }

        .legend-item {
            display: flex;
            align-items: center;
            gap: 8px;
            font-weight: 600;
            color: var(--text-main);
        }

        .legend-dot {
            width: 12px;
            height: 12px;
            border-radius: 50%;
            border: 2px solid white;
            box-shadow: 0 0 4px rgba(0, 0, 0, 0.3);
        }

        /* Marker Pin Styling */
        .custom-pin {
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 50%;
            border: 2.5px solid #ffffff;
            box-shadow: 0 3px 8px rgba(0, 0, 0, 0.35);
            transition: transform 0.2s ease;
            cursor: pointer;
        }

        .custom-pin:hover {
            transform: scale(1.25);
            z-index: 9999 !important;
        }

        /* Custom Leaflet Popup */
        .leaflet-popup-content-wrapper {
            border-radius: var(--radius-md);
            padding: 0;
            overflow: hidden;
            box-shadow: 0 10px 25px -5px rgba(0, 0, 0, 0.2);
        }

        .leaflet-popup-content {
            margin: 0;
            line-height: 1.4;
            min-width: 220px;
        }

        .popup-card {
            padding: 12px;
        }

        .popup-img {
            width: 100%;
            height: 110px;
            object-fit: cover;
            border-radius: var(--radius-sm);
            margin-bottom: 8px;
            background: #eee;
        }

        .popup-title {
            font-size: 14px;
            font-weight: 700;
            color: var(--text-main);
            margin-bottom: 4px;
        }

        .popup-badge {
            display: inline-block;
            font-size: 10px;
            font-weight: 700;
            padding: 2px 6px;
            border-radius: 4px;
            margin-bottom: 6px;
        }

        .popup-meta {
            font-size: 11px;
            color: var(--text-muted);
            margin-bottom: 8px;
        }

        .popup-btn {
            display: block;
            text-align: center;
            background: var(--primary);
            color: white !important;
            padding: 6px 10px;
            border-radius: 6px;
            font-size: 11.5px;
            font-weight: 600;
            text-decoration: none;
            transition: var(--transition-smooth);
        }

        .popup-btn:hover {
            background: var(--primary-dark);
        }

        /* ==================== VIEW 2: GALLERY VIEW ==================== */
        .gallery-location-section {
            background: var(--surface-card);
            border: 1px solid var(--surface-border);
            border-radius: var(--radius-lg);
            padding: 20px;
            margin-bottom: 24px;
            box-shadow: var(--shadow-card);
        }

        .gallery-location-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            border-bottom: 2px solid #f1f5f9;
            padding-bottom: 12px;
            margin-bottom: 16px;
        }

        .gallery-location-title {
            font-size: 17px;
            font-weight: 700;
            color: var(--primary-dark);
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .gallery-location-count {
            background: #ecfdf5;
            color: var(--primary-dark);
            border: 1px solid #a7f3d0;
            padding: 3px 10px;
            border-radius: 12px;
            font-size: 12px;
            font-weight: 700;
        }

        .gallery-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(260px, 1fr));
            gap: 16px;
        }

        .gallery-card {
            background: #ffffff;
            border: 1px solid var(--surface-border);
            border-radius: var(--radius-md);
            overflow: hidden;
            display: flex;
            flex-direction: column;
            transition: var(--transition-smooth);
            cursor: pointer;
            position: relative;
        }

        .gallery-card:hover {
            transform: translateY(-4px);
            box-shadow: var(--shadow-lg);
            border-color: #cbd5e1;
        }

        .card-img-container {
            position: relative;
            height: 180px;
            background: #e2e8f0;
            overflow: hidden;
        }

        .card-img-container img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            transition: transform 0.4s ease;
        }

        .gallery-card:hover .card-img-container img {
            transform: scale(1.05);
        }

        .no-photo-box {
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            height: 100%;
            color: var(--text-sub);
            gap: 6px;
            font-size: 12px;
        }

        .card-condition-badge {
            position: absolute;
            top: 10px;
            right: 10px;
            padding: 4px 10px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 700;
            box-shadow: 0 2px 6px rgba(0, 0, 0, 0.25);
            backdrop-filter: blur(4px);
        }

        .card-body {
            padding: 14px;
            flex: 1;
            display: flex;
            flex-direction: column;
            gap: 6px;
        }

        .card-tree-type {
            font-size: 15px;
            font-weight: 700;
            color: var(--text-main);
        }

        .card-tree-id {
            font-size: 11.5px;
            font-weight: 600;
            color: var(--primary);
            display: flex;
            align-items: center;
            gap: 4px;
        }

        .card-tree-meta {
            font-size: 12px;
            color: var(--text-muted);
            display: flex;
            align-items: center;
            gap: 6px;
        }

        .card-tree-notes {
            font-size: 12.5px;
            color: #475569;
            line-height: 1.4;
            display: -webkit-box;
            -webkit-line-clamp: 2;
            -webkit-box-orient: vertical;
            overflow: hidden;
            margin-top: 4px;
            background: #f8fafc;
            padding: 6px 8px;
            border-radius: 6px;
        }

        /* ==================== VIEW 3: TABLE VIEW ==================== */
        .table-wrapper {
            background: var(--surface-card);
            border: 1px solid var(--surface-border);
            border-radius: var(--radius-lg);
            overflow: hidden;
            box-shadow: var(--shadow-card);
        }

        .custom-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 13px;
        }

        .custom-table th {
            background: #f8fafc;
            color: var(--text-muted);
            font-weight: 700;
            text-align: left;
            padding: 14px 16px;
            border-bottom: 1px solid var(--surface-border);
            font-size: 12px;
            text-transform: uppercase;
            letter-spacing: 0.03em;
        }

        .custom-table td {
            padding: 12px 16px;
            border-bottom: 1px solid var(--surface-border);
            color: var(--text-main);
            vertical-align: middle;
        }

        .custom-table tbody tr {
            transition: var(--transition-smooth);
            cursor: pointer;
        }

        .custom-table tbody tr:hover {
            background: #f8fafc;
        }

        .table-thumb {
            width: 44px;
            height: 44px;
            border-radius: 8px;
            object-fit: cover;
            border: 1px solid var(--surface-border);
        }

        .table-empty-thumb {
            width: 44px;
            height: 44px;
            border-radius: 8px;
            background: #f1f5f9;
            display: flex;
            align-items: center;
            justify-content: center;
            color: var(--text-sub);
            font-size: 16px;
        }

        /* Badge Styles */
        .badge {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 4px 9px;
            border-radius: 6px;
            font-size: 11.5px;
            font-weight: 700;
        }

        .badge.Hidup,
        .badge.Baik {
            background: #ecfdf5;
            color: #065f46;
            border: 1px solid #a7f3d0;
        }

        .badge.Merana,
        .badge.Rusak,
        .badge.Cukup {
            background: #fffbeb;
            color: #92400e;
            border: 1px solid #fde68a;
        }

        .badge.Mati,
        .badge.Buruk {
            background: #fef2f2;
            color: #991b1b;
            border: 1px solid #fecaca;
        }

        /* Pagination */
        .pagination-bar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 16px 20px;
            background: #ffffff;
            border-top: 1px solid var(--surface-border);
            font-size: 13px;
            color: var(--text-muted);
            flex-wrap: wrap;
            gap: 10px;
        }

        .pagination-nav {
            display: flex;
            gap: 5px;
            align-items: center;
        }

        .page-link {
            padding: 7px 12px;
            border-radius: 6px;
            border: 1px solid var(--surface-border);
            text-decoration: none;
            color: var(--text-main);
            font-weight: 600;
            font-size: 12.5px;
            transition: var(--transition-smooth);
        }

        .page-link:hover {
            background: #f1f5f9;
            border-color: #cbd5e1;
        }

        .page-link.active {
            background: var(--primary);
            color: white;
            border-color: var(--primary);
        }

        .page-link.disabled {
            opacity: 0.5;
            pointer-events: none;
        }

        /* ==================== SIDE DETAIL PANEL ==================== */
        .side-panel {
            position: fixed;
            top: 0;
            right: -460px;
            width: 440px;
            max-width: 100vw;
            height: 100vh;
            background: #ffffff;
            box-shadow: -10px 0 30px rgba(0, 0, 0, 0.15);
            z-index: 2500;
            transition: right 0.35s cubic-bezier(0.16, 1, 0.3, 1);
            display: flex;
            flex-direction: column;
        }

        .side-panel.open {
            right: 0;
        }

        .side-backdrop {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(15, 23, 42, 0.4);
            backdrop-filter: blur(2px);
            z-index: 2400;
        }

        .side-backdrop.open {
            display: block;
        }

        .sp-header {
            padding: 18px 24px;
            background: linear-gradient(135deg, var(--primary-dark) 0%, var(--primary) 100%);
            color: white;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        .sp-header h3 {
            font-size: 16px;
            font-weight: 700;
            margin: 0;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .sp-close-btn {
            background: rgba(255, 255, 255, 0.2);
            border: none;
            color: white;
            width: 32px;
            height: 32px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            transition: var(--transition-smooth);
            font-size: 16px;
        }

        .sp-close-btn:hover {
            background: rgba(255, 255, 255, 0.35);
        }

        .sp-body {
            padding: 24px;
            overflow-y: auto;
            flex: 1;
            display: flex;
            flex-direction: column;
            gap: 16px;
        }

        .sp-photo-wrapper {
            position: relative;
            width: 100%;
            height: 240px;
            border-radius: var(--radius-md);
            overflow: hidden;
            background: #f1f5f9;
            border: 1px solid var(--surface-border);
            cursor: pointer;
        }

        .sp-photo-wrapper img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            transition: transform 0.3s ease;
        }

        .sp-photo-wrapper:hover img {
            transform: scale(1.03);
        }

        .sp-photo-zoom-hint {
            position: absolute;
            bottom: 10px;
            right: 10px;
            background: rgba(0, 0, 0, 0.65);
            color: white;
            font-size: 11px;
            padding: 4px 8px;
            border-radius: 6px;
            backdrop-filter: blur(4px);
            display: flex;
            align-items: center;
            gap: 5px;
        }

        .sp-info-table {
            background: #f8fafc;
            border: 1px solid var(--surface-border);
            border-radius: var(--radius-md);
            overflow: hidden;
        }

        .sp-info-row {
            display: flex;
            padding: 12px 16px;
            border-bottom: 1px solid var(--surface-border);
            align-items: center;
            justify-content: space-between;
            font-size: 13px;
        }

        .sp-info-row:last-child {
            border-bottom: none;
        }

        .sp-label {
            color: var(--text-muted);
            font-weight: 600;
            font-size: 12px;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .sp-value {
            color: var(--text-main);
            font-weight: 700;
            text-align: right;
            max-width: 60%;
            word-break: break-word;
        }

        .sp-notes-box {
            background: #fff;
            border: 1px solid var(--surface-border);
            border-radius: var(--radius-md);
            padding: 14px 16px;
        }

        .sp-notes-title {
            font-size: 12px;
            font-weight: 700;
            color: var(--text-muted);
            text-transform: uppercase;
            letter-spacing: 0.04em;
            margin-bottom: 6px;
        }

        .sp-notes-text {
            font-size: 13px;
            color: #334155;
            line-height: 1.5;
        }

        .sp-action-bar {
            display: flex;
            gap: 10px;
            margin-top: 4px;
        }

        .sp-btn-map {
            flex: 1;
            padding: 10px;
            background: #f1f5f9;
            color: var(--text-main);
            border: 1px solid var(--surface-border);
            border-radius: var(--radius-md);
            font-size: 12.5px;
            font-weight: 600;
            text-decoration: none;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            transition: var(--transition-smooth);
        }

        .sp-btn-map:hover {
            background: #e2e8f0;
            color: var(--primary-dark);
        }

        /* Fullscreen Lightbox Modal */
        .photo-modal {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(15, 23, 42, 0.92);
            backdrop-filter: blur(10px);
            z-index: 3500;
            align-items: center;
            justify-content: center;
            padding: 20px;
        }

        .photo-modal.open {
            display: flex;
        }

        .modal-content-wrap {
            position: relative;
            max-width: 90vw;
            max-height: 90vh;
            display: flex;
            flex-direction: column;
            align-items: center;
        }

        .modal-img {
            max-width: 100%;
            max-height: 82vh;
            border-radius: var(--radius-md);
            box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.5);
            object-fit: contain;
        }

        .modal-close-btn {
            position: absolute;
            top: -45px;
            right: 0;
            color: white;
            background: rgba(255, 255, 255, 0.15);
            border: none;
            width: 36px;
            height: 36px;
            border-radius: 50%;
            font-size: 20px;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            transition: var(--transition-smooth);
        }

        .modal-close-btn:hover {
            background: rgba(255, 255, 255, 0.3);
        }

        /* Footer */
        .site-footer {
            background: #ffffff;
            border-top: 1px solid var(--surface-border);
            padding: 20px 24px;
            margin-top: auto;
            text-align: center;
            font-size: 12.5px;
            color: var(--text-muted);
        }

        .footer-inner {
            max-width: 1440px;
            margin: 0 auto;
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px;
        }

        /* Mobile Adjustments */
        @media (max-width: 900px) {
            .header-inner {
                flex-direction: column;
                align-items: stretch;
                padding: 12px 16px;
                gap: 12px;
            }

            .header-top-row {
                display: flex;
                align-items: center;
                justify-content: space-between;
                width: 100%;
            }

            .view-switcher {
                width: 100%;
                justify-content: space-between;
            }

            .view-pill {
                flex: 1;
                justify-content: center;
                padding: 8px 10px;
                font-size: 12px;
            }

            .header-actions {
                width: 100%;
                justify-content: stretch;
            }

            .btn-header {
                flex: 1;
                justify-content: center;
            }

            .app-main {
                padding: 16px 16px 32px;
            }

            .group-hero-card {
                padding: 18px 20px;
            }

            .group-hero-stats {
                width: 100%;
                justify-content: space-between;
            }

            .hero-stat-box {
                flex: 1;
            }

            #map {
                height: 480px;
            }

            .side-panel {
                width: 100%;
                right: -100%;
            }

            .filter-form {
                flex-direction: column;
                align-items: stretch;
            }

            .filter-buttons {
                width: 100%;
            }

            .btn-submit {
                flex: 1;
                justify-content: center;
            }

            .footer-inner {
                flex-direction: column;
                text-align: center;
            }
        }
    </style>
</head>

<body>

    <!-- Top Site Navigation Header -->
    <header class="site-header">
        <div class="header-inner">
            <div class="header-top-row">
                <a href="index.php" class="brand-group">
                    <div class="brand-logo-wrap">
                        <img src="https://seedloc.my.id/logo.png" alt="SeedLoc Logo">
                    </div>
                    <div class="brand-info">
                        <h1>SeedLoc <span class="brand-badge">Publik</span></h1>
                        <p>Sistem Pemantauan Geotagging & Kesehatan Tanaman</p>
                    </div>
                </a>

                <div class="header-actions" style="display: none;" id="mobileAdminOnly">
                    <a href="/admin/index.php" class="btn-header btn-admin"><i class="fas fa-lock"></i></a>
                </div>
            </div>

            <!-- View Switcher (Map, Gallery, Table) -->
            <nav class="view-switcher" aria-label="Mode Tampilan">
                <a href="<?php echo build_url(['view' => 'map']); ?>"
                    class="view-pill <?php echo $view === 'map' ? 'active' : ''; ?>">
                    <i class="fas fa-map-marked-alt"></i>
                    <span>Peta Sebaran</span>
                </a>
                <a href="<?php echo build_url(['view' => 'gallery']); ?>"
                    class="view-pill <?php echo $view === 'gallery' ? 'active' : ''; ?>">
                    <i class="fas fa-images"></i>
                    <span>Galeri Foto</span>
                </a>
                <a href="<?php echo build_url(['view' => 'table']); ?>"
                    class="view-pill <?php echo $view === 'table' ? 'active' : ''; ?>">
                    <i class="fas fa-table-list"></i>
                    <span>Tabel Data</span>
                </a>
            </nav>

            <!-- Quick Action Buttons -->
            <div class="header-actions">
                <a href="api/help.pdf" target="_blank" class="btn-header btn-guide" title="Unduh Buku Panduan">
                    <i class="fas fa-file-pdf"></i>
                    <span>Panduan</span>
                </a>
                <a href="/admin/index.php" class="btn-header btn-admin" title="Masuk ke Halaman Pengelola">
                    <i class="fas fa-shield-halved"></i>
                    <span>Login Admin</span>
                </a>
            </div>
        </div>
    </header>

    <!-- Side Backdrop for Detail Drawer -->
    <div id="sideBackdrop" class="side-backdrop" onclick="closeSidePanel()"></div>

    <!-- Side Detail Panel (Offcanvas) -->
    <aside id="sidePanel" class="side-panel" aria-label="Panel Detail Pohon">
        <div class="sp-header">
            <h3 id="spTitle"><i class="fas fa-tree"></i> Detail Data Geotag</h3>
            <button class="sp-close-btn" onclick="closeSidePanel()" aria-label="Tutup Panel">&times;</button>
        </div>
        <div class="sp-body" id="spBody">
            <!-- Isi detail diisi secara dinamis via JavaScript -->
        </div>
    </aside>

    <!-- Photo Lightbox Modal -->
    <div id="photoModal" class="photo-modal" onclick="closeModal()">
        <div class="modal-content-wrap" onclick="event.stopPropagation()">
            <button class="modal-close-btn" onclick="closeModal()" aria-label="Tutup Foto">&times;</button>
            <img id="modalImg" src="" alt="Tampilan Foto Penuh" class="modal-img">
            <div id="modalCaption"
                style="color:#e2e8f0; font-size:13px; margin-top:10px; font-weight:600; text-align:center;"></div>
        </div>
    </div>

    <!-- Main Content Area -->
    <main class="app-main">

        <!-- ==================== HERO BANNER: GRUP PROJECT ADMIN ==================== -->
        <?php if ($current_group_info): ?>
            <section class="group-hero-card" aria-label="Informasi Grup Kegiatan Terpilih">
                <div class="group-hero-content">
                    <div class="group-hero-meta">
                        <span class="group-tag-pill"><i class="fas fa-layer-group"></i> Grup Kegiatan</span>
                        <?php if ((string) $selected_group === (string) $admin_public_gid): ?>
                            <span class="group-tag-pill group-tag-admin"><i class="fas fa-check-circle"></i> Sesuai Setting
                                Admin</span>
                        <?php endif; ?>
                    </div>
                    <h2 class="group-hero-title">
                        <i class="fas fa-mountain-sun"></i>
                        <span><?php echo htmlspecialchars($current_group_info['name']); ?></span>
                    </h2>
                    <?php if (!empty($current_group_info['description'])): ?>
                        <p class="group-hero-desc"><?php echo htmlspecialchars($current_group_info['description']); ?></p>
                    <?php else: ?>
                        <p class="group-hero-desc">Pemantauan data spasial dan geotagging untuk kegiatan ini secara terpadu.</p>
                    <?php endif; ?>
                </div>

                <div class="group-hero-stats">
                    <div class="hero-stat-box">
                        <div class="hero-stat-num"><?php echo number_format($total_records); ?></div>
                        <div class="hero-stat-lbl">Geotag Pohon</div>
                    </div>
                    <div class="hero-stat-box">
                        <div class="hero-stat-num"><?php echo number_format($total_locations); ?></div>
                        <div class="hero-stat-lbl">Titik Lokasi</div>
                    </div>
                </div>
            </section>
        <?php else: ?>
            <section class="group-hero-card" style="background: linear-gradient(135deg, #1e293b 0%, #334155 100%);"
                aria-label="Informasi Semua Grup Kegiatan">
                <div class="group-hero-content">
                    <div class="group-hero-meta">
                        <span class="group-tag-pill"><i class="fas fa-globe"></i> Mode Agregat</span>
                    </div>
                    <h2 class="group-hero-title">
                        <i class="fas fa-layer-group"></i>
                        <span>Semua Grup Kegiatan & Proyek</span>
                    </h2>
                    <p class="group-hero-desc">Menampilkan akumulasi seluruh data penanaman dan geotagging pohon dari semua
                        proyek yang tercatat di sistem.</p>
                </div>
                <div class="group-hero-stats">
                    <div class="hero-stat-box">
                        <div class="hero-stat-num"><?php echo count($all_groups); ?></div>
                        <div class="hero-stat-lbl">Total Grup</div>
                    </div>
                    <div class="hero-stat-box">
                        <div class="hero-stat-num"><?php echo number_format($total_records); ?></div>
                        <div class="hero-stat-lbl">Total Geotag</div>
                    </div>
                </div>
            </section>
        <?php endif; ?>

        <!-- Executive KPI Statistics Bar -->
        <section class="stats-grid" aria-label="Ringkasan Statistik">
            <div class="stat-card card-total">
                <div class="stat-icon icon-blue">
                    <i class="fas fa-seedling"></i>
                </div>
                <div class="stat-details">
                    <div class="stat-label">Total Geotag</div>
                    <div class="stat-value-group">
                        <span class="stat-number"><?php echo number_format($total_records); ?></span>
                    </div>
                    <div class="stat-meta">Titik pohon terdata</div>
                </div>
            </div>

            <div class="stat-card card-hidup">
                <div class="stat-icon icon-green">
                    <i class="fas fa-heart-pulse"></i>
                </div>
                <div class="stat-details">
                    <div class="stat-label">Pohon Hidup / Baik</div>
                    <div class="stat-value-group">
                        <span class="stat-number"><?php echo number_format($count_hidup); ?></span>
                        <span class="stat-badge badge-green"><?php echo $pct_hidup; ?>%</span>
                    </div>
                    <div class="stat-meta">Kondisi tumbuh sehat</div>
                </div>
            </div>

            <div class="stat-card card-merana">
                <div class="stat-icon icon-amber">
                    <i class="fas fa-triangle-exclamation"></i>
                </div>
                <div class="stat-details">
                    <div class="stat-label">Pohon Merana</div>
                    <div class="stat-value-group">
                        <span class="stat-number"><?php echo number_format($count_merana); ?></span>
                        <span class="stat-badge badge-amber"><?php echo $pct_merana; ?>%</span>
                    </div>
                    <div class="stat-meta">Butuh perawatan</div>
                </div>
            </div>

            <div class="stat-card card-mati">
                <div class="stat-icon icon-red">
                    <i class="fas fa-circle-xmark"></i>
                </div>
                <div class="stat-details">
                    <div class="stat-label">Pohon Mati</div>
                    <div class="stat-value-group">
                        <span class="stat-number"><?php echo number_format($count_mati); ?></span>
                        <span class="stat-badge badge-red"><?php echo $pct_mati; ?>%</span>
                    </div>
                    <div class="stat-meta">Perlu penyulaman bibit</div>
                </div>
            </div>

            <div class="stat-card card-lokasi">
                <div class="stat-icon icon-purple">
                    <i class="fas fa-map-location-dot"></i>
                </div>
                <div class="stat-details">
                    <div class="stat-label">Sebaran Wilayah</div>
                    <div class="stat-value-group">
                        <span class="stat-number"><?php echo number_format($total_locations); ?></span>
                    </div>
                    <div class="stat-meta">Wilayah / Blok lokasi</div>
                </div>
            </div>
        </section>

        <!-- Filter Controls Panel -->
        <section class="filter-panel" aria-label="Filter Data">
            <form class="filter-form" method="GET" action="index.php">
                <input type="hidden" name="view" value="<?php echo htmlspecialchars($view); ?>">

                <!-- Filter Grup Project Admin -->
                <?php if ($is_locked_by_admin && $current_group_info): ?>
                    <input type="hidden" name="groupId" value="<?php echo htmlspecialchars($selected_group); ?>">
                    <div class="filter-col col-group">
                        <label><i class="fas fa-layer-group"></i> Grup Project</label>
                        <div style="height: 40px; display: flex; align-items: center; background: #ecfdf5; border: 1px solid #a7f3d0; border-radius: var(--radius-md); padding: 0 12px; font-size: 13px; font-weight: 700; color: #065f46;" title="Grup project ini disetel dari Kelola Grup Project">
                            <i class="fas fa-lock" style="font-size: 11px; margin-right: 7px; color: #059669;"></i>
                            <span style="white-space:nowrap; overflow:hidden; text-overflow:ellipsis;"><?php echo htmlspecialchars($current_group_info['name']); ?></span>
                        </div>
                    </div>
                <?php else: ?>
                    <div class="filter-col col-group">
                        <label for="filterGroup"><i class="fas fa-layer-group"></i> Grup Project</label>
                        <div class="input-group">
                            <select id="filterGroup" name="groupId" class="form-control no-icon" onchange="this.form.submit()">
                                <option value="all" <?php echo $selected_group === 'all' ? 'selected' : ''; ?>>-- Semua Grup Project --</option>
                                <?php foreach ($all_groups as $g): ?>
                                    <option value="<?php echo $g['id']; ?>" <?php echo (string) $selected_group === (string) $g['id'] ? 'selected' : ''; ?>>
                                        📁 <?php echo htmlspecialchars($g['name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                <?php endif; ?>

                <!-- Filter Mode Kegiatan -->
                <div class="filter-col">
                    <label for="filterMode"><i class="fas fa-layer-group"></i> Mode Kegiatan</label>
                    <div class="input-group">
                        <select id="filterMode" name="mode" class="form-control no-icon" onchange="this.form.submit()">
                            <option value="all" <?php echo $mode === 'all' ? 'selected' : ''; ?>>Semua Mode (3 Mode)</option>
                            <option value="penanaman" <?php echo $mode === 'penanaman' ? 'selected' : ''; ?>>🌱 1. Penanaman</option>
                            <option value="pemantauan" <?php echo $mode === 'pemantauan' ? 'selected' : ''; ?>>📋 2. Pemantauan</option>
                            <option value="penilaian" <?php echo $mode === 'penilaian' ? 'selected' : ''; ?>>🏆 3. Penilaian</option>
                        </select>
                    </div>
                </div>

                <!-- Pencarian Cepat -->
                <div class="filter-col col-search">
                    <label for="filterSearch"><i class="fas fa-magnifying-glass"></i> Cari Data</label>
                    <div class="input-group">
                        <i class="fas fa-search input-icon"></i>
                        <input type="text" id="filterSearch" name="search" class="form-control"
                            placeholder="Cari ID, jenis pohon, lokasi, catatan..."
                            value="<?php echo htmlspecialchars($search); ?>">
                    </div>
                </div>

                <!-- Filter Kondisi -->
                <div class="filter-col">
                    <label for="filterCondition"><i class="fas fa-filter"></i> Kondisi Pohon</label>
                    <div class="input-group">
                        <select id="filterCondition" name="condition" class="form-control no-icon">
                            <option value="all">Semua Kondisi</option>
                            <option value="Hidup" <?php echo $cond === 'Hidup' ? 'selected' : ''; ?>>🟢 Hidup / Baik
                            </option>
                            <option value="Merana" <?php echo $cond === 'Merana' ? 'selected' : ''; ?>>🟡 Merana / Cukup
                            </option>
                            <option value="Mati" <?php echo $cond === 'Mati' ? 'selected' : ''; ?>>🔴 Mati / Buruk
                            </option>
                        </select>
                    </div>
                </div>

                <!-- Rentang Tanggal Mulai -->
                <div class="filter-col">
                    <label for="filterStartDate"><i class="fas fa-calendar-day"></i> Dari Tanggal</label>
                    <div class="input-group">
                        <input type="date" id="filterStartDate" name="start_date" class="form-control no-icon"
                            value="<?php echo htmlspecialchars($start); ?>">
                    </div>
                </div>

                <!-- Rentang Tanggal Akhir -->
                <div class="filter-col">
                    <label for="filterEndDate"><i class="fas fa-calendar-check"></i> Sampai Tanggal</label>
                    <div class="input-group">
                        <input type="date" id="filterEndDate" name="end_date" class="form-control no-icon"
                            value="<?php echo htmlspecialchars($end); ?>">
                    </div>
                </div>

                <!-- Tombol Submit & Reset -->
                <div class="filter-buttons">
                    <button type="submit" class="btn-submit" title="Terapkan Filter">
                        <i class="fas fa-sliders"></i>
                        <span>Terapkan</span>
                    </button>
                    <?php if (!empty($search) || $cond !== 'all' || !empty($start) || !empty($end) || (string) $selected_group !== (string) $default_groupId): ?>
                        <a href="<?php echo build_url(['search' => '', 'condition' => 'all', 'start_date' => '', 'end_date' => '', 'groupId' => $default_groupId]); ?>"
                            class="btn-reset" title="Reset Filter ke Default Admin">
                            <i class="fas fa-rotate-left"></i>
                        </a>
                    <?php endif; ?>
                </div>
            </form>

            <!-- Ringkasan Filter Aktif -->
            <div class="filter-summary">
                <div class="filter-tags">
                    <span><i class="fas fa-layer-group"></i> Menampilkan
                        <b><?php echo number_format($total_records); ?></b> titik geotag</span>
                    <?php if ($current_group_info): ?>
                        <span class="tag-pill" style="background:#e0f2fe; color:#0369a1; border-color:#bae6fd;"><i
                                class="fas fa-folder-open"></i> Grup:
                            "<?php echo htmlspecialchars($current_group_info['name']); ?>"</span>
                    <?php endif; ?>
                    <?php if (!empty($search)): ?>
                        <span class="tag-pill"><i class="fas fa-tag"></i> Keyword:
                            "<?php echo htmlspecialchars($search); ?>"</span>
                    <?php endif; ?>
                    <?php if ($cond !== 'all'): ?>
                        <span class="tag-pill"><i class="fas fa-circle-notch"></i> Kondisi:
                            <?php echo htmlspecialchars($cond); ?></span>
                    <?php endif; ?>
                    <?php if (!empty($start) || !empty($end)): ?>
                        <span class="tag-pill"><i class="fas fa-calendar"></i>
                            <?php echo htmlspecialchars($start ?: 'Awal'); ?> s/d
                            <?php echo htmlspecialchars($end ?: 'Kini'); ?></span>
                    <?php endif; ?>
                </div>
                <div>
                    <span style="font-size: 11.5px; color: var(--text-sub);">
                        <i class="fas fa-clock"></i> Diperbarui: <?php echo date('d M Y H:i'); ?> WIB
                    </span>
                </div>
            </div>
        </section>

        <!-- ==================== VIEW 1: INTERACTIVE MAP ==================== -->
        <?php if ($view === 'map'): ?>
            <section class="map-wrapper" aria-label="Peta Sebaran Spasial">
                <div id="map"></div>

                <!-- Floating Bar: Kontrol Layer & Fokus Peta -->
                <div class="map-floating-bar">
                    <button type="button" class="map-btn" id="btnFitBounds" onclick="fitAllMarkers()"
                        title="Fokuskan ke seluruh titik lokasi">
                        <i class="fas fa-compress"></i> Fokus Semua
                    </button>
                    <button type="button" class="map-btn" id="btnToggleBasemap" onclick="toggleBasemap()"
                        title="Ganti antara Peta Jalan & Satelit">
                        <i class="fas fa-earth-asia"></i> <span id="basemapLabel">Citra Satelit</span>
                    </button>
                </div>

                <!-- Floating Map Legend -->
                <div class="map-legend">
                    <div class="legend-title"><i class="fas fa-circle-info"></i> Legenda Kondisi</div>
                    <div class="legend-item">
                        <span class="legend-dot" style="background:#10b981;"></span>
                        <span>Hidup / Sehat (<?php echo number_format($count_hidup); ?>)</span>
                    </div>
                    <div class="legend-item">
                        <span class="legend-dot" style="background:#f59e0b;"></span>
                        <span>Merana (<?php echo number_format($count_merana); ?>)</span>
                    </div>
                    <div class="legend-item">
                        <span class="legend-dot" style="background:#ef4444;"></span>
                        <span>Mati (<?php echo number_format($count_mati); ?>)</span>
                    </div>
                </div>
            </section>
        <?php endif; ?>

        <!-- ==================== VIEW 2: PHOTO GALLERY ==================== -->
        <?php if ($view === 'gallery'): ?>
            <section aria-label="Galeri Foto Per Lokasi">
                <?php
                // Kelompokkan data berdasarkan Nama Lokasi
                $grouped_data = [];
                foreach ($geotags_map as $row) {
                    $loc = !empty($row['locationName']) ? $row['locationName'] : 'Lokasi Tidak Terdefinisi';
                    $grouped_data[$loc][] = $row;
                }
                ?>

                <?php if (empty($grouped_data)): ?>
                    <div
                        style="background:white; border-radius:16px; border:1px solid var(--surface-border); padding:60px 20px; text-align:center;">
                        <i class="fas fa-camera-slash" style="font-size:48px; color:#cbd5e1; margin-bottom:12px;"></i>
                        <h3 style="font-size:18px; color:var(--text-main); margin-bottom:6px;">Tidak Ada Foto Geotag di Grup Ini
                        </h3>
                        <p style="font-size:13px; color:var(--text-muted);">Coba pilih grup project lain atau sesuaikan kata
                            kunci pencarian Anda.</p>
                    </div>
                <?php else: ?>
                    <?php foreach ($grouped_data as $lokasi => $items): ?>
                        <div class="gallery-location-section">
                            <div class="gallery-location-header">
                                <h3 class="gallery-location-title">
                                    <i class="fas fa-map-pin" style="color:var(--primary);"></i>
                                    <span><?php echo htmlspecialchars($lokasi); ?></span>
                                </h3>
                                <span class="gallery-location-count"><?php echo count($items); ?> Foto Pohon</span>
                            </div>

                            <div class="gallery-grid">
                                <?php foreach ($items as $row):
                                    $img_src = '';
                                    if (!empty($row['photoPath'])) {
                                        $img_src = (strpos($row['photoPath'], 'http') === 0) ? $row['photoPath'] : $photo_base_url . $row['photoPath'];
                                    }
                                    $row_json = htmlspecialchars(json_encode($row), ENT_QUOTES, 'UTF-8');

                                    $cond_name = $row['condition'] ?: 'Tidak Ada Data';
                                    $badge_class = 'Hidup';
                                    if (in_array($cond_name, ['Merana', 'Rusak', 'Cukup']))
                                        $badge_class = 'Merana';
                                    elseif (in_array($cond_name, ['Mati', 'Buruk']))
                                        $badge_class = 'Mati';
                                    ?>
                                    <article class="gallery-card" onclick="openSidePanelByData(<?php echo $row_json; ?>)">
                                        <div class="card-img-container">
                                            <?php if (!empty($img_src)): ?>
                                                <img src="<?php echo htmlspecialchars($img_src); ?>"
                                                    alt="<?php echo htmlspecialchars($row['itemType']); ?>" loading="lazy">
                                            <?php else: ?>
                                                <div class="no-photo-box">
                                                    <i class="fas fa-image fa-2x"></i>
                                                    <span>Tanpa Foto</span>
                                                </div>
                                            <?php endif; ?>
                                            <span class="card-condition-badge badge <?php echo $badge_class; ?>">
                                                <?php echo htmlspecialchars($cond_name); ?>
                                            </span>
                                        </div>
                                        <div class="card-body">
                                            <div class="card-tree-id">
                                                <i class="fas fa-hashtag"></i> ID #<?php echo htmlspecialchars($row['id']); ?>
                                            </div>
                                            <h4 class="card-tree-type"><?php echo htmlspecialchars($row['itemType'] ?: 'Pohon'); ?></h4>
                                            <div class="card-tree-meta">
                                                <i class="far fa-clock"></i>
                                                <span><?php echo !empty($row['timestamp']) ? date('d M Y, H:i', strtotime($row['timestamp'])) : '-'; ?></span>
                                            </div>
                                            <?php if (!empty($row['details'])): ?>
                                                <div class="card-tree-notes" title="<?php echo htmlspecialchars($row['details']); ?>">
                                                    <?php echo htmlspecialchars($row['details']); ?>
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                    </article>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <!-- ==================== VIEW 3: TABLE VIEW ==================== -->
        <?php if ($view === 'table'): ?>
            <section class="table-wrapper" aria-label="Tabel Data Spasial">
                <div style="overflow-x:auto;">
                    <table class="custom-table">
                        <thead>
                            <tr>
                                <th style="width: 60px;">Foto</th>
                                <th style="width: 80px;">ID</th>
                                <th>Jenis Pohon / Objek</th>
                                <th>Lokasi / Wilayah</th>
                                <th>Status Kondisi</th>
                                <th>Koordinat GPS</th>
                                <th>Waktu Perekaman</th>
                                <th style="text-align: right; width: 100px;">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($geotags_table)): ?>
                                <tr>
                                    <td colspan="8" style="text-align:center; padding: 40px; color: var(--text-muted);">
                                        <i class="fas fa-inbox fa-2x"
                                            style="margin-bottom:8px; display:block; color:#cbd5e1;"></i>
                                        Tidak ada data yang sesuai dengan kriteria grup project dan filter saat ini.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($geotags_table as $row):
                                    $img_src = '';
                                    if (!empty($row['photoPath'])) {
                                        $img_src = (strpos($row['photoPath'], 'http') === 0) ? $row['photoPath'] : $photo_base_url . $row['photoPath'];
                                    }
                                    $row_json = htmlspecialchars(json_encode($row), ENT_QUOTES, 'UTF-8');

                                    $cond_name = $row['condition'] ?: 'Tidak Ada Data';
                                    $badge_class = 'Hidup';
                                    if (in_array($cond_name, ['Merana', 'Rusak', 'Cukup']))
                                        $badge_class = 'Merana';
                                    elseif (in_array($cond_name, ['Mati', 'Buruk']))
                                        $badge_class = 'Mati';
                                    ?>
                                    <tr onclick="openSidePanelByData(<?php echo $row_json; ?>)">
                                        <td>
                                            <?php if (!empty($img_src)): ?>
                                                <img src="<?php echo htmlspecialchars($img_src); ?>" class="table-thumb" alt="Thumb"
                                                    loading="lazy">
                                            <?php else: ?>
                                                <div class="table-empty-thumb"><i class="fas fa-tree"></i></div>
                                            <?php endif; ?>
                                        </td>
                                        <td><b style="color:var(--primary-dark);">#<?php echo htmlspecialchars($row['id']); ?></b>
                                        </td>
                                        <td>
                                            <?php
                                            $rowMode = $row['activityMode'] ?? 'penanaman';
                                            $modeBadge = $rowMode === 'pemantauan'
                                                ? '<span style="background:#f3e5f5;color:#6a1b9a;padding:2px 7px;border-radius:8px;font-size:10.5px;font-weight:700;display:inline-block;margin-bottom:3px;">Pemantauan</span>'
                                                : ($rowMode === 'penilaian'
                                                    ? '<span style="background:#fef3c7;color:#b45309;padding:2px 7px;border-radius:8px;font-size:10.5px;font-weight:700;display:inline-block;margin-bottom:3px;">Penilaian</span>'
                                                    : '<span style="background:#e8f5e9;color:#2e7d32;padding:2px 7px;border-radius:8px;font-size:10.5px;font-weight:700;display:inline-block;margin-bottom:3px;">Penanaman</span>');
                                            echo $modeBadge;
                                            if (!empty($row['plotNumber'])) {
                                                echo ' <span style="background:#e0f2fe;color:#0369a1;padding:2px 7px;border-radius:8px;font-size:10.5px;font-weight:700;display:inline-block;margin-bottom:3px;">Plot ' . htmlspecialchars($row['plotNumber']) . '</span>';
                                            }
                                            ?>
                                            <div style="font-weight:700; color:var(--text-main);">
                                                <?php echo htmlspecialchars($row['itemType'] ?: 'Pohon'); ?>
                                                <?php if (!empty($row['subType'])): ?>
                                                    <small style="color:#475569;font-weight:600;">(<?php echo htmlspecialchars($row['subType']); ?>)</small>
                                                <?php endif; ?>
                                            </div>
                                            <?php if (!empty($row['details'])): ?>
                                                <small
                                                    style="color:var(--text-muted); display:block; max-width:240px; white-space:nowrap; overflow:hidden; text-overflow:ellipsis;">
                                                    <?php echo htmlspecialchars($row['details']); ?>
                                                </small>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <span style="font-weight:600;"><i class="fas fa-location-dot"
                                                    style="color:#ef4444; font-size:11px; margin-right:4px;"></i><?php echo htmlspecialchars($row['locationName'] ?: '-'); ?></span>
                                        </td>
                                        <td>
                                            <span class="badge <?php echo $badge_class; ?>">
                                                <?php echo htmlspecialchars($cond_name); ?>
                                            </span>
                                        </td>
                                        <td>
                                            <code
                                                style="font-size:11.5px; background:#f1f5f9; padding:2px 6px; border-radius:4px; color:#475569;">
                                                            <?php echo number_format((float) $row['latitude'], 5); ?>, <?php echo number_format((float) $row['longitude'], 5); ?>
                                                        </code>
                                        </td>
                                        <td>
                                            <span style="font-size:12px; color:var(--text-muted);">
                                                <?php echo !empty($row['timestamp']) ? date('d/m/Y H:i', strtotime($row['timestamp'])) : '-'; ?>
                                            </span>
                                        </td>
                                        <td style="text-align: right;">
                                            <button type="button" class="btn-guide"
                                                style="padding:4px 10px; border-radius:6px; font-size:11.5px; cursor:pointer;"
                                                onclick="event.stopPropagation(); openSidePanelByData(<?php echo $row_json; ?>)">
                                                Detail <i class="fas fa-arrow-right"></i>
                                            </button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <!-- Navigasi Paginasi -->
                <?php if ($total_pages > 1): ?>
                    <div class="pagination-bar">
                        <div>
                            Halaman <b><?php echo $page; ?></b> dari <b><?php echo $total_pages; ?></b> (Total
                            <?php echo number_format($total_records); ?> data)
                        </div>
                        <div class="pagination-nav">
                            <?php if ($page > 1): ?>
                                <a href="<?php echo build_url(['page' => $page - 1]); ?>" class="page-link"><i
                                        class="fas fa-chevron-left"></i> Sebelumnya</a>
                            <?php endif; ?>

                            <?php
                            $start_p = max(1, $page - 2);
                            $end_p = min($total_pages, $page + 2);
                            for ($p = $start_p; $p <= $end_p; $p++):
                                ?>
                                <a href="<?php echo build_url(['page' => $p]); ?>"
                                    class="page-link <?php echo $p === $page ? 'active' : ''; ?>">
                                    <?php echo $p; ?>
                                </a>
                            <?php endfor; ?>

                            <?php if ($page < $total_pages): ?>
                                <a href="<?php echo build_url(['page' => $page + 1]); ?>" class="page-link">Berikutnya <i
                                        class="fas fa-chevron-right"></i></a>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endif; ?>
            </section>
        <?php endif; ?>

    </main>

    <!-- Footer -->
    <footer class="site-footer">
        <div class="footer-inner">
            <div>
                &copy; <?php echo date('Y'); ?> <b>SeedLoc</b> - Sistem Monitoring Geotagging Pohon & Konservasi Alam.
            </div>
            <div style="display:flex; gap:16px;">
                <a href="<?php echo build_url(['view' => 'map']); ?>" style="color:inherit; text-decoration:none;"><i
                        class="fas fa-map"></i> Peta</a>
                <a href="<?php echo build_url(['view' => 'gallery']); ?>"
                    style="color:inherit; text-decoration:none;"><i class="fas fa-images"></i> Galeri</a>
                <a href="api/help.pdf" target="_blank" style="color:inherit; text-decoration:none;"><i
                        class="fas fa-book"></i> Dokumentasi</a>
                <a href="/admin/index.php" style="color:inherit; text-decoration:none;"><i class="fas fa-lock"></i>
                    Portal Petugas</a>
            </div>
        </div>
    </footer>

    <!-- JavaScript & Leaflet Scripting -->
    <script>
        const mapData = <?php echo $geotags_json; ?>;
        const photoBase = '<?php echo $photo_base_url; ?>';
        const currentView = '<?php echo $view; ?>';

        let map = null;
        let clusterGroup = null;
        let streetsLayer = null;
        let satelliteLayer = null;
        let activeLayerName = 'streets';

        document.addEventListener('DOMContentLoaded', () => {
            if (currentView === 'map' && document.getElementById('map')) {
                initLeafletMap();
            }
        });

        function initLeafletMap() {
            // Basemap Layers
            streetsLayer = L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                attribution: '&copy; OpenStreetMap contributors',
                maxZoom: 19
            });

            satelliteLayer = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', {
                attribution: 'Tiles &copy; Esri, Earthstar Geographics',
                maxZoom: 19
            });

            // Titik Awal Default (Indonesia / Jakarta atau titik pertama data)
            let defaultCenter = [-6.2088, 106.8456];
            let defaultZoom = 12;

            if (mapData.length > 0) {
                let firstLat = parseFloat(mapData[0].latitude);
                let firstLng = parseFloat(mapData[0].longitude);
                if (!isNaN(firstLat) && !isNaN(firstLng)) {
                    defaultCenter = [firstLat, firstLng];
                }
            }

            // Restore pilihan layer dari localStorage
            const savedLayer = localStorage.getItem('seedloc_public_basemap') || 'streets';
            activeLayerName = savedLayer;

            const initialLayer = (savedLayer === 'satellite') ? satelliteLayer : streetsLayer;

            map = L.map('map', {
                center: defaultCenter,
                zoom: defaultZoom,
                layers: [initialLayer],
                zoomControl: false
            });

            // Pindahkan Zoom Control ke kanan bawah agar rapi
            L.control.zoom({ position: 'bottomright' }).addTo(map);

            updateBasemapUI();

            // Cluster Group
            clusterGroup = L.markerClusterGroup({
                showCoverageOnHover: false,
                maxClusterRadius: 40,
                spiderfyOnMaxZoom: true
            });

            // Tambahkan markers
            mapData.forEach(item => {
                let lat = parseFloat(item.latitude);
                let lng = parseFloat(item.longitude);
                if (isNaN(lat) || isNaN(lng)) return;

                let cond = item.condition || '';
                let pinColor = '#10b981'; // Hijau / Hidup
                if (['Merana', 'Rusak', 'Cukup'].includes(cond)) {
                    pinColor = '#f59e0b'; // Amber
                } else if (['Mati', 'Buruk'].includes(cond)) {
                    pinColor = '#ef4444'; // Merah
                }

                // Custom DivIcon
                const icon = L.divIcon({
                    className: 'custom-pin-wrap',
                    html: `<div class="custom-pin" style="background:${pinColor}; width:16px; height:16px;"></div>`,
                    iconSize: [16, 16],
                    iconAnchor: [8, 8],
                    popupAnchor: [0, -10]
                });

                const marker = L.marker([lat, lng], { icon: icon });

                // Gambar Thumbnail Popup
                let imgUrl = item.photoPath ? (item.photoPath.startsWith('http') ? item.photoPath : photoBase + item.photoPath) : '';
                let imgTag = imgUrl ? `<img src="${imgUrl}" class="popup-img" alt="Foto">` : '';

                let popupHtml = `
                    <div class="popup-card">
                        ${imgTag}
                        <div class="popup-title">${item.itemType || 'Pohon'}</div>
                        <div class="popup-badge" style="background:${pinColor}22; color:${pinColor};">${cond || 'Data Ada'}</div>
                        <div class="popup-meta"><i class="fas fa-location-dot"></i> ${item.locationName || '-'}</div>
                        <a href="javascript:void(0)" class="popup-btn" onclick='openSidePanelByData(${JSON.stringify(item)})'>Lihat Detail Lengkap</a>
                    </div>
                `;

                marker.bindPopup(popupHtml);

                marker.on('click', () => {
                    // Pan perlahan dan buka side panel
                    map.panTo([lat, lng]);
                });

                clusterGroup.addLayer(marker);
            });

            map.addLayer(clusterGroup);

            // Sesuaikan batas pandangan agar seluruh marker terlihat
            if (clusterGroup.getBounds().isValid()) {
                map.fitBounds(clusterGroup.getBounds(), { padding: [40, 40], maxZoom: 16 });
            }
        }

        function toggleBasemap() {
            if (!map) return;
            if (activeLayerName === 'streets') {
                map.removeLayer(streetsLayer);
                map.addLayer(satelliteLayer);
                activeLayerName = 'satellite';
            } else {
                map.removeLayer(satelliteLayer);
                map.addLayer(streetsLayer);
                activeLayerName = 'streets';
            }
            localStorage.setItem('seedloc_public_basemap', activeLayerName);
            updateBasemapUI();
        }

        function updateBasemapUI() {
            const label = document.getElementById('basemapLabel');
            const btn = document.getElementById('btnToggleBasemap');
            if (label && btn) {
                if (activeLayerName === 'satellite') {
                    label.innerText = 'Peta Jalan';
                    btn.classList.add('active');
                } else {
                    label.innerText = 'Citra Satelit';
                    btn.classList.remove('active');
                }
            }
        }

        function fitAllMarkers() {
            if (map && clusterGroup && clusterGroup.getBounds().isValid()) {
                map.fitBounds(clusterGroup.getBounds(), { padding: [40, 40], maxZoom: 16 });
            }
        }

        // ==================== SIDE DETAIL PANEL ====================
        function openSidePanelByData(data) {
            const panel = document.getElementById('sidePanel');
            const backdrop = document.getElementById('sideBackdrop');
            const body = document.getElementById('spBody');
            const title = document.getElementById('spTitle');

            if (!panel || !body) return;

            let imgUrl = data.photoPath ? (data.photoPath.startsWith('http') ? data.photoPath : photoBase + data.photoPath) : '';
            let photoElement = '';

            if (imgUrl) {
                photoElement = `
                    <div class="sp-photo-wrapper" onclick="openModal('${imgUrl}', '${encodeURIComponent(data.itemType || 'Pohon')}')">
                        <img src="${imgUrl}" alt="Foto Geotag">
                        <div class="sp-photo-zoom-hint"><i class="fas fa-magnifying-glass-plus"></i> Klik untuk perbesar</div>
                    </div>
                `;
            } else {
                photoElement = `
                    <div style="height:120px; background:#f1f5f9; border-radius:12px; display:flex; flex-direction:column; align-items:center; justify-content:center; color:#94a3b8; gap:8px;">
                        <i class="fas fa-camera-slash fa-2x"></i>
                        <span style="font-size:12px;">Tidak ada rekaman foto</span>
                    </div>
                `;
            }

            let cond = data.condition || '-';
            let condBadge = `<span class="badge ${cond}">${cond}</span>`;

            let lat = parseFloat(data.latitude) || 0;
            let lng = parseFloat(data.longitude) || 0;
            let gmapsUrl = `https://www.google.com/maps?q=${lat},${lng}`;

            title.innerHTML = `<i class="fas fa-tree"></i> ID #${data.id} - ${data.itemType || 'Pohon'}`;

            body.innerHTML = `
                ${photoElement}

                <div class="sp-info-table">
                    <div class="sp-info-row">
                        <span class="sp-label"><i class="fas fa-hashtag"></i> ID Geotag</span>
                        <span class="sp-value">#${data.id}</span>
                    </div>
                    <div class="sp-info-row">
                        <span class="sp-label"><i class="fas fa-leaf"></i> Jenis Tanaman</span>
                        <span class="sp-value">${data.itemType || '-'}</span>
                    </div>
                    <div class="sp-info-row">
                        <span class="sp-label"><i class="fas fa-location-dot"></i> Wilayah / Lokasi</span>
                        <span class="sp-value">${data.locationName || '-'}</span>
                    </div>
                    <div class="sp-info-row">
                        <span class="sp-label"><i class="fas fa-heart-pulse"></i> Status Kondisi</span>
                        <span class="sp-value">${condBadge}</span>
                    </div>
                    <div class="sp-info-row">
                        <span class="sp-label"><i class="fas fa-compass"></i> Koordinat GPS</span>
                        <span class="sp-value" style="font-family:monospace; font-size:12px;">${lat.toFixed(6)}, ${lng.toFixed(6)}</span>
                    </div>
                    <div class="sp-info-row">
                        <span class="sp-label"><i class="far fa-clock"></i> Waktu Pengambilan</span>
                        <span class="sp-value">${data.timestamp || '-'}</span>
                    </div>
                    ${data.projectId ? `
                    <div class="sp-info-row">
                        <span class="sp-label"><i class="fas fa-folder"></i> ID Proyek</span>
                        <span class="sp-value">${data.projectId}</span>
                    </div>` : ''}
                </div>

                <div class="sp-notes-box">
                    <div class="sp-notes-title"><i class="fas fa-clipboard-list"></i> Keterangan & Catatan Lapangan</div>
                    <div class="sp-notes-text">${data.details ? data.details : '<em>Tidak ada catatan khusus yang disertakan pada geotag ini.</em>'}</div>
                </div>

                <div class="sp-action-bar">
                    <a href="${gmapsUrl}" target="_blank" class="sp-btn-map" title="Buka di Google Maps">
                        <i class="fas fa-diamond-turn-right" style="color:#2563eb;"></i> Petunjuk Arah Google Maps
                    </a>
                    <button type="button" class="sp-btn-map" onclick="copyCoordinates('${lat}', '${lng}')" title="Salin Koordinat">
                        <i class="far fa-copy"></i> Salin GPS
                    </button>
                </div>
            `;

            panel.classList.add('open');
            if (backdrop) backdrop.classList.add('open');
        }

        function closeSidePanel() {
            const panel = document.getElementById('sidePanel');
            const backdrop = document.getElementById('sideBackdrop');
            if (panel) panel.classList.remove('open');
            if (backdrop) backdrop.classList.remove('open');
        }

        function copyCoordinates(lat, lng) {
            const text = `${lat}, ${lng}`;
            navigator.clipboard.writeText(text).then(() => {
                alert(`Koordinat berhasil disalin:\n${text}`);
            }).catch(() => {
                prompt("Salin koordinat:", text);
            });
        }

        // ==================== LIGHTBOX MODAL ====================
        function openModal(src, caption) {
            const modal = document.getElementById('photoModal');
            const img = document.getElementById('modalImg');
            const cap = document.getElementById('modalCaption');
            if (modal && img) {
                img.src = src;
                if (cap) cap.innerText = caption ? decodeURIComponent(caption) : '';
                modal.classList.add('open');
            }
        }

        function closeModal() {
            const modal = document.getElementById('photoModal');
            if (modal) modal.classList.remove('open');
        }

        // ESC Key listener untuk menutup modal & panel
        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape') {
                closeModal();
                closeSidePanel();
            }
        });
    </script>
</body>

</html>