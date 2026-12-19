<?php
// config.php
session_start();

// --- DATABASE CONNECTION ---
$db_file = __DIR__ . '/api/db.php';
$conn = null;

if (file_exists($db_file)) {
    require_once $db_file;
    try {
        $database = new Database();
        $pdo = $database->getConnection();
    } catch (Exception $e) { $manual_connect = true; }
} else { $manual_connect = true; }

if (isset($manual_connect)) {
    $db_host = 'localhost';
    $db_name = 'seedlocm_apk'; 
    $db_user = 'seedlocm_ali'; 
    $db_pass = 'alialiali123!'; 
    $dsn = "mysql:host=$db_host;dbname=$db_name;charset=utf8mb4";
    try {
        $pdo = new PDO($dsn, $db_user, $db_pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
        ]);
    } catch (PDOException $e) { die("<h3>Database Error:</h3> " . htmlspecialchars($e->getMessage())); }
}

// --- CONFIG PATHS ---
// Deteksi URL dasar API secara dinamis sesuai domain/IP server yang sedang digunakan
$proto = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' || (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443)) ? "https://" : "http://";
$host = $_SERVER['HTTP_HOST'] ?? 'seedloc.my.id';
$photo_base_url = $proto . $host . '/api/'; 

// Path untuk FOTO Geotag (Tetap di folder API)
$photo_dir = realpath(__DIR__ . '/../api/uploads') . DIRECTORY_SEPARATOR;

// Path untuk LAYER KML (FIX: Disimpan di folder Admin ini saja)
$layer_dir = __DIR__ . DIRECTORY_SEPARATOR;
$kml_file_path = $layer_dir . 'admin_layer.kml'; 
$kml_url_path = 'admin_layer.kml'; // URL Relatif terhadap index.php

// --- 2. LOAD METADATA ---
$meta_candidates = [
    __DIR__ . '/../../api/metadata.php',
    __DIR__ . '/../api/metadata.php',
    __DIR__ . '/api/metadata.php',
    dirname(dirname(__DIR__)) . '/api/metadata.php',
    dirname(__DIR__) . '/api/metadata.php'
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

// Coba lengkapi dari tabel santi_metadata atau database jika pdo tersedia
if (isset($pdo) && $pdo) {
    try {
        $db_trees = $pdo->query("SELECT name FROM santi_metadata WHERE type = 'treeTypes' ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
        $db_locs = $pdo->query("SELECT name FROM santi_metadata WHERE type = 'locations' ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
        if (!empty($db_trees)) $tree_types = array_values(array_unique(array_merge($tree_types, $db_trees)));
        if (!empty($db_locs)) $locations_list = array_values(array_unique(array_merge($locations_list, $db_locs)));
    } catch(Exception $e) {}
}

if (empty($tree_types)) $tree_types = ['Puspa (Schima wallichii)', 'Saninten (Castanopsis argentea)', 'Lainnya'];
if (empty($locations_list)) $locations_list = ['Sayangkaak', 'Simpangangin', 'Lainnya'];

// --- SESSION STICKY FILTER UNTUK GRUP (KHUSUS ADMIN DASHBOARD) ---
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
    if (isset($_SESSION['auth_time']) && (time() - $_SESSION['auth_time'] > 7200)) { session_unset(); session_destroy(); header('Location: ?action=login&timeout=1'); exit; }
    $_SESSION['auth_time'] = time();
}
if (!isset($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

function require_auth() { if (!isset($_SESSION['auth']) || !$_SESSION['auth']) { header('Location: ?action=login'); exit; } }
function is_admin() { return (isset($_SESSION['admin_role']) && $_SESSION['admin_role'] === 'Admin'); }

// --- HELPER QR (satu file dengan API supaya rahasia/token QR selalu sama) ---
foreach ([__DIR__ . '/../api/qr_helper.php', __DIR__ . '/../../api/qr_helper.php'] as $qr_helper_file) {
    if (file_exists($qr_helper_file)) { require_once $qr_helper_file; break; }
}
?>