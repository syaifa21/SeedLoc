<?php
// Dashboard/export_geotags.php - Script untuk mengkonversi data geotag terpilih ke format CSV (Excel)

// Gunakan konfigurasi dan koneksi database yang sama
require_once 'api/config.php';
require_once 'api/db.php';

// Atur sesi (diperlukan untuk keamanan dan konteks admin)
session_start();

// Cek autentikasi sederhana
if (!isset($_SESSION['auth']) || $_SESSION['auth'] !== true) {
    http_response_code(403);
    die("Akses ditolak. Anda harus login sebagai Admin.");
}

// --- 1. KONEKSI KE DATABASE ---
try {
    $db = new Database();
    $conn = $db->getConnection();
} catch (Exception $e) {
    die("Database connection failed for export: " . $e->getMessage());
}

// --- 2. LOGIKA EXPORT ---
$selected_ids = $_POST['selected_ids'] ?? [];

if (empty($selected_ids)) {
    die("Tidak ada Geotag yang dipilih untuk diekspor.");
}

$proto = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' || (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443)) ? "https://" : "http://";
$host = $_SERVER['HTTP_HOST'] ?? 'seedloc.my.id';
$photo_base_url = $proto . $host . '/api/';

$geoIds = [];
$monIds = [];
foreach ($selected_ids as $val) {
    $val = trim((string)$val);
    if (strpos($val, 'm_') === 0) $monIds[] = (int)substr($val, 2);
    else $geoIds[] = (int)ltrim($val, 'g_');
}

$unionParts = [];
$params = [];
if (!empty($geoIds)) {
    $phG = implode(',', array_fill(0, count($geoIds), '?'));
    $unionParts[] = "SELECT CONCAT('G-', g.id) AS id, 'Tanam Awal' AS entry_type, COALESCE(qb.id, '-') AS qrId, g.id AS geotag_id, g.projectId, COALESCE(p.officers, '-') AS officers, g.latitude, g.longitude, g.locationName, g.timestamp, g.itemType, g.condition, g.details, g.photoPath, g.deviceId FROM geotags g LEFT JOIN projects p ON g.projectId = p.projectId LEFT JOIN qr_blanks qb ON qb.geotagId = g.id WHERE g.id IN ($phG)";
    $params = array_merge($params, $geoIds);
}
if (!empty($monIds)) {
    $phM = implode(',', array_fill(0, count($monIds), '?'));
    $unionParts[] = "SELECT CONCAT('M-', m.id) AS id, 'Monitoring' AS entry_type, COALESCE(m.qrId, '-') AS qrId, m.geotagId AS geotag_id, m.projectId, COALESCE(p.officers, '-') AS officers, COALESCE(m.latitude, g.latitude) AS latitude, COALESCE(m.longitude, g.longitude) AS longitude, COALESCE(g.locationName, p.locationName, '-') AS locationName, m.timestamp, COALESCE(g.itemType, 'Pohon') AS itemType, COALESCE(m.condition, g.condition, '-') AS condition, m.details, m.photoPath, m.deviceId FROM monitoring_logs m LEFT JOIN geotags g ON m.geotagId = g.id LEFT JOIN projects p ON m.projectId = p.projectId WHERE m.id IN ($phM)";
    $params = array_merge($params, $monIds);
}

if (empty($unionParts)) {
    die("Tidak ada data valid yang dipilih.");
}

$sql = implode(" UNION ALL ", $unionParts) . " ORDER BY timestamp DESC, id DESC";
$stmt = $conn->prepare($sql);
$stmt->execute($params);
$geotags = $stmt->fetchAll(PDO::FETCH_ASSOC);

if (empty($geotags)) {
    die("Data Geotag tidak ditemukan untuk ID yang dipilih.");
}

// Nama file output (menggunakan tanggal)
$filename = "seedloc_geotags_selected_" . date('Ymd_His') . ".csv";

// Set header untuk file CSV (memaksa download dan format Excel)
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Pragma: no-cache');
header('Expires: 0');

$output = fopen('php://output', 'w');
fputs($output, "\xEF\xBB\xBF"); // BOM UTF-8

// Menulis header kolom CSV
fputcsv($output, [
    'ID', 
    'Tipe Entri',
    'QR Code',
    'ID Bibit Asal',
    'Project ID', 
    'Petugas',
    'Latitude', 
    'Longitude', 
    'Location Name', 
    'Timestamp', 
    'Item Type', 
    'Condition', 
    'Details', 
    'Photo Path (Full URL)',
    'Device ID'
]);

// Menulis baris data
foreach ($geotags as $row) {
    $photo_path = $row['photoPath'];
    
    // Pastikan path foto adalah URL lengkap
    if (!empty($photo_path) && strpos($photo_path, 'http') !== 0) {
        $row['photoPath'] = $photo_base_url . $photo_path; 
    }
    
    fputcsv($output, array_values($row));
}

fclose($output);
exit;
?>