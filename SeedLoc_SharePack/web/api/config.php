<?php
// Memuat konfigurasi terpusat dari ../server_config.php
$serverCfg = __DIR__ . '/../server_config.php';
if (file_exists($serverCfg)) {
    require_once $serverCfg;
}

// Database configuration
if (!defined('DB_HOST')) define('DB_HOST', defined('SEEDLOC_DB_HOST') ? SEEDLOC_DB_HOST : 'localhost');
if (!defined('DB_PORT')) define('DB_PORT', defined('SEEDLOC_DB_PORT') ? SEEDLOC_DB_PORT : '3306');
if (!defined('DB_NAME')) define('DB_NAME', defined('SEEDLOC_DB_NAME') ? SEEDLOC_DB_NAME : 'seedloc_db');
if (!defined('DB_USER')) define('DB_USER', defined('SEEDLOC_DB_USER') ? SEEDLOC_DB_USER : 'root');
if (!defined('DB_PASS')) define('DB_PASS', defined('SEEDLOC_DB_PASS') ? SEEDLOC_DB_PASS : '');

// CORS headers (hanya kirim header JSON jika dipanggil oleh endpoint API langsung)
if (!headers_sent()) {
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization, X-API-KEY, x-api-key');
}

// Handle preflight requests
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(200);
    exit();
}
?>
