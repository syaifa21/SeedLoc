<?php
// admin/config.php - Konfigurasi Admin Panel SeedLoc (Versi SharePack Tanpa QR)
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// --- 1. LOAD KONFIGURASI TERPUSAT ---
$serverCfg = __DIR__ . '/../server_config.php';
if (file_exists($serverCfg)) {
    require_once $serverCfg;
}

// --- DATABASE CONNECTION ---
$db_host = defined('SEEDLOC_DB_HOST') ? SEEDLOC_DB_HOST : 'localhost';
$db_port = defined('SEEDLOC_DB_PORT') ? SEEDLOC_DB_PORT : '3306';
$db_name = defined('SEEDLOC_DB_NAME') ? SEEDLOC_DB_NAME : 'seedloc_db';
$db_user = defined('SEEDLOC_DB_USER') ? SEEDLOC_DB_USER : 'root';
$db_pass = defined('SEEDLOC_DB_PASS') ? SEEDLOC_DB_PASS : '';

try {
    $dsn = "mysql:host=$db_host;port=$db_port;dbname=$db_name;charset=utf8mb4";
    $pdo = new PDO($dsn, $db_user, $db_pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
    ]);
} catch (PDOException $e) {
    die("<h3>Database Error:</h3> " . htmlspecialchars($e->getMessage()) . "<br><small>Periksa konfigurasi database pada file <code>server_config.php</code>.</small>");
}

// --- CONFIG PATHS ---
$proto = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' || (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443)) ? "https://" : "http://";
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
$photo_base_url = $proto . $host . '/api/';

// Path untuk FOTO Geotag (di folder api/uploads)
$uploadReal = realpath(__DIR__ . '/../api/uploads');
$photo_dir = ($uploadReal ?: (__DIR__ . '/../api/uploads')) . DIRECTORY_SEPARATOR;

// Path untuk LAYER KML
$layer_dir = __DIR__ . DIRECTORY_SEPARATOR;
$kml_file_path = $layer_dir . 'admin_layer.kml';
$kml_url_path = 'admin_layer.kml';

// --- 2. LOAD METADATA ---
$meta_candidates = [
    __DIR__ . '/../api/metadata.php',
    __DIR__ . '/../../api/metadata.php',
    __DIR__ . '/api/metadata.php',
];
$metadata_path = null;
foreach ($meta_candidates as $cand) {
    if (file_exists($cand)) {
        $metadata_path = realpath($cand);
        break;
    }
}

if ($metadata_path && file_exists($metadata_path)) {
    $metadata = require $metadata_path;
    $tree_types = $metadata['treeTypes'] ?? [];
    $locations_list = $metadata['locations'] ?? [];
} else {
    $tree_types = [];
    $locations_list = [];
}

// Lengkapi dari tabel santi_metadata di database jika tersedia
if (isset($pdo) && $pdo) {
    try {
        $db_trees = $pdo->query("SELECT name FROM santi_metadata WHERE type = 'treeTypes' ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
        $db_locs = $pdo->query("SELECT name FROM santi_metadata WHERE type = 'locations' ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
        if (!empty($db_trees)) $tree_types = array_values(array_unique(array_merge($tree_types, $db_trees)));
        if (!empty($db_locs)) $locations_list = array_values(array_unique(array_merge($locations_list, $db_locs)));
    } catch (Exception $e) {}
}

if (empty($tree_types)) $tree_types = ['Mahoni', 'Jati', 'Sengon', 'Trembesi', 'Lainnya'];
if (empty($locations_list)) $locations_list = ['Blok A', 'Blok B', 'Lainnya'];

// --- SESSION STICKY FILTER UNTUK GRUP ---
if (isset($_GET['groupId'])) {
    if ($_GET['groupId'] === 'all' || trim($_GET['groupId']) === '') {
        unset($_SESSION['active_groupId']);
        unset($_GET['groupId']);
        unset($_REQUEST['groupId']);
    } else {
        $_SESSION['active_groupId'] = $_GET['groupId'];
    }
} elseif (isset($_SESSION['active_groupId'])) {
    $_GET['groupId'] = $_SESSION['active_groupId'];
    $_REQUEST['groupId'] = $_SESSION['active_groupId'];
}

// --- CONTROLLER VARS ---
$action = $_GET['action'] ?? 'dashboard';
$table = $_GET['table'] ?? 'geotags';
if ($action === 'users') { $table = 'admin_users'; }
$pk = ($table === 'projects') ? 'projectId' : 'id';

// --- AUTH HELPERS ---
if (isset($_SESSION['auth']) && $_SESSION['auth'] === true) {
    if (isset($_SESSION['auth_time']) && (time() - $_SESSION['auth_time'] > 7200)) {
        session_unset();
        session_destroy();
        header('Location: ?action=login&timeout=1');
        exit;
    }
    $_SESSION['auth_time'] = time();
}
if (!isset($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

function require_auth() { if (!isset($_SESSION['auth']) || !$_SESSION['auth']) { header('Location: ?action=login'); exit; } }
function is_admin() { return (isset($_SESSION['admin_role']) && $_SESSION['admin_role'] === 'Admin'); }
?>
