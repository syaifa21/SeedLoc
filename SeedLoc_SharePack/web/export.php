<?php
// web/export.php - Export data geotag terpilih ke format CSV (Excel)
require_once 'api/config.php';
require_once 'api/db.php';

session_start();
if (!isset($_SESSION['auth']) || $_SESSION['auth'] !== true) {
    http_response_code(403);
    die("Akses ditolak. Anda harus login sebagai Admin.");
}

try {
    $db = new Database();
    $conn = $db->getConnection();
} catch (Exception $e) {
    die("Database connection failed for export: " . $e->getMessage());
}

$selected_ids = $_POST['selected_ids'] ?? [];
if (empty($selected_ids)) {
    die("Tidak ada Geotag yang dipilih untuk diekspor.");
}

$proto = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' || (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443)) ? "https://" : "http://";
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
$photo_base_url = $proto . $host . '/api/';

$geoIds = [];
foreach ($selected_ids as $val) {
    $idInt = (int)ltrim(trim((string)$val), 'g_');
    if ($idInt > 0) $geoIds[] = $idInt;
}
$geoIds = array_values(array_unique($geoIds));

if (empty($geoIds)) {
    die("Tidak ada data valid yang dipilih.");
}

$phG = implode(',', array_fill(0, count($geoIds), '?'));
$sql = "SELECT g.id, g.projectId, COALESCE(p.officers, '-') AS officers, g.latitude, g.longitude, g.locationName, g.timestamp, g.itemType, g.`condition`, g.details, g.photoPath, g.deviceId
        FROM geotags g
        LEFT JOIN projects p ON g.projectId = p.projectId
        WHERE g.id IN ($phG)
        ORDER BY g.id DESC";
$stmt = $conn->prepare($sql);
$stmt->execute($geoIds);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="SeedLoc_Export_' . date('Ymd_His') . '.csv"');
$out = fopen('php://output', 'w');
fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
fputcsv($out, ['ID', 'Project ID', 'Petugas', 'Latitude', 'Longitude', 'Lokasi', 'Waktu', 'Jenis Pohon', 'Kondisi', 'Keterangan', 'Link Foto', 'Device ID']);

foreach ($rows as $r) {
    $photoUrl = !empty($r['photoPath']) ? (strpos($r['photoPath'], 'http') === 0 ? $r['photoPath'] : $photo_base_url . $r['photoPath']) : '';
    fputcsv($out, [
        $r['id'],
        $r['projectId'],
        $r['officers'],
        $r['latitude'],
        $r['longitude'],
        $r['locationName'],
        $r['timestamp'],
        $r['itemType'],
        $r['condition'],
        $r['details'],
        $photoUrl,
        $r['deviceId'],
    ]);
}
fclose($out);
exit;
?>
