<?php
// api/index.php - Tahap 6: Centralized Metadata

require_once 'config.php';
require_once 'db.php';
require_once 'qr_helper.php';

// --- 1. CONFIG SECURITY ---
$API_KEY_SECRET = 'SeedLoc_Secret_Key_2025_Secure';

function isAuthorized()
{
    global $API_KEY_SECRET;
    
    // 1. Cek $_SERVER
    if (!empty($_SERVER['HTTP_X_API_KEY'])) {
        if ($_SERVER['HTTP_X_API_KEY'] === $API_KEY_SECRET) return true;
    }
    if (!empty($_SERVER['X_API_KEY'])) {
        if ($_SERVER['X_API_KEY'] === $API_KEY_SECRET) return true;
    }
    
    // 2. Cek getallheaders() secara case-insensitive
    if (function_exists('getallheaders')) {
        $headers = getallheaders();
        if (is_array($headers)) {
            foreach ($headers as $k => $v) {
                if (strcasecmp($k, 'X-API-KEY') === 0 || strcasecmp($k, 'X_API_KEY') === 0) {
                    if ($v === $API_KEY_SECRET) return true;
                }
            }
        }
    }
    
    // 3. Cek parameter query atau POST
    $paramKey = $_REQUEST['api_key'] ?? $_REQUEST['key'] ?? '';
    if (!empty($paramKey) && $paramKey === $API_KEY_SECRET) {
        return true;
    }
    
    return false;
}

// --- HELPER METADATA SANTI (Satu Sumber Data Inti, Terpisah per Group Project) ---
function ensureSantiSchema(PDO $conn)
{
    try {
        $conn->exec("CREATE TABLE IF NOT EXISTS santi_metadata (
            id INT AUTO_INCREMENT PRIMARY KEY,
            groupId INT NOT NULL DEFAULT 0,
            type VARCHAR(50) NOT NULL,
            name VARCHAR(255) NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_group_type_name (groupId, type, name)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // Migrasi otomatis jika tabel lama belum punya kolom groupId
        $hasGroupCol = $conn->query("SHOW COLUMNS FROM santi_metadata LIKE 'groupId'")->rowCount() > 0;
        if (!$hasGroupCol) {
            $conn->exec("ALTER TABLE santi_metadata ADD COLUMN groupId INT NOT NULL DEFAULT 0 AFTER id");
        }
        // Pastikan index lama uq_type_name diganti ke uq_group_type_name agar tiap grup bisa punya item sendiri
        $oldIdx = $conn->query("SHOW INDEX FROM santi_metadata WHERE Key_name = 'uq_type_name'")->rowCount() > 0;
        if ($oldIdx) {
            try { $conn->exec("ALTER TABLE santi_metadata DROP INDEX uq_type_name"); } catch (Exception $e) {}
            try { $conn->exec("ALTER TABLE santi_metadata ADD UNIQUE KEY uq_group_type_name (groupId, type, name)"); } catch (Exception $e) {}
        }
    } catch (Exception $e) {}
}

function getSantiMetadata(PDO $conn, int $groupId = 0, int $projectId = 0)
{
    $defaultFile = __DIR__ . '/metadata.php';
    $metaFromFile = file_exists($defaultFile) ? (include $defaultFile) : ['treeTypes' => [], 'locations' => []];
    if (!is_array($metaFromFile)) {
        $metaFromFile = ['treeTypes' => [], 'locations' => []];
    }
    $fileTrees = $metaFromFile['treeTypes'] ?? [];
    $fileLocs = $metaFromFile['locations'] ?? [];

    $projectInfo = null;
    if ($projectId > 0) {
        try {
            $pSt = $conn->prepare("SELECT p.projectId, p.activityName, p.locationName, p.officers, p.status, COALESCE(p.groupId, 0) AS groupId, COALESCE(pg.name, '') AS groupName FROM projects p LEFT JOIN project_groups pg ON pg.id = p.groupId WHERE p.projectId = ? LIMIT 1");
            $pSt->execute([$projectId]);
            $pRow = $pSt->fetch(PDO::FETCH_ASSOC);
            if ($pRow) {
                $projectInfo = [
                    'projectId' => (int)$pRow['projectId'],
                    'activityName' => (string)($pRow['activityName'] ?? ''),
                    'locationName' => (string)($pRow['locationName'] ?? ''),
                    'officers' => (string)($pRow['officers'] ?? ''),
                    'status' => (string)($pRow['status'] ?? 'Active'),
                    'groupId' => (int)($pRow['groupId'] ?? 0),
                    'groupName' => (string)($pRow['groupName'] ?? ''),
                ];
                if ($groupId <= 0 && $projectInfo['groupId'] > 0) {
                    $groupId = $projectInfo['groupId'];
                }
            }
        } catch (Exception $e) {}
    }

    $santiTrees = [];
    $santiLocs = [];

    // 1. Ambil dari tabel santi_metadata (Utamakan sesuai groupId, fallback ke Global groupId = 0)
    try {
        ensureSantiSchema($conn);

        if ($groupId > 0) {
            $stT = $conn->prepare("SELECT name FROM santi_metadata WHERE groupId = ? AND type = 'treeTypes' ORDER BY id ASC");
            $stT->execute([$groupId]);
            $santiTrees = $stT->fetchAll(PDO::FETCH_COLUMN);

            $stL = $conn->prepare("SELECT name FROM santi_metadata WHERE groupId = ? AND type = 'locations' ORDER BY id ASC");
            $stL->execute([$groupId]);
            $santiLocs = $stL->fetchAll(PDO::FETCH_COLUMN);
        }

        // Fallback ke Global (groupId = 0) bila grup tersebut belum disetting khusus
        if (empty($santiTrees)) {
            $santiTrees = $conn->query("SELECT name FROM santi_metadata WHERE groupId = 0 AND type = 'treeTypes' ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
        }
        if (empty($santiLocs)) {
            $santiLocs = $conn->query("SELECT name FROM santi_metadata WHERE groupId = 0 AND type = 'locations' ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
        }
    } catch (Exception $e) {}

    // Jika admin sudah mengelola SANTI, gunakan SANTI sebagai master
    if (!empty($santiTrees)) {
        $finalTrees = $santiTrees;
    } else {
        $finalTrees = $fileTrees;
        try {
            $gtTrees = $conn->query("SELECT DISTINCT itemType FROM geotags WHERE itemType IS NOT NULL AND itemType != '' AND itemType != 'BLANKO'")->fetchAll(PDO::FETCH_COLUMN);
            if (!empty($gtTrees)) $finalTrees = array_merge($finalTrees, $gtTrees);
        } catch (Exception $e) {}
    }

    if (!empty($santiLocs)) {
        $finalLocs = $santiLocs;
    } else {
        $finalLocs = $fileLocs;
        try {
            $gtLocs = $conn->query("SELECT DISTINCT locationName FROM geotags WHERE locationName IS NOT NULL AND locationName != ''")->fetchAll(PDO::FETCH_COLUMN);
            $prLocs = $conn->query("SELECT DISTINCT locationName FROM projects WHERE locationName IS NOT NULL AND locationName != ''")->fetchAll(PDO::FETCH_COLUMN);
            if (!empty($gtLocs)) $finalLocs = array_merge($finalLocs, $gtLocs);
            if (!empty($prLocs)) $finalLocs = array_merge($finalLocs, $prLocs);
        } catch (Exception $e) {}
    }

    // Pastikan lokasi yang diset pada Project selalu masuk dalam daftar locations
    if ($projectInfo && !empty($projectInfo['locationName']) && $projectInfo['locationName'] !== '-') {
        array_unshift($finalLocs, $projectInfo['locationName']);
    }

    // Bersihkan spasi kosong dan nilai tidak valid
    $cleanTrees = array_values(array_filter(array_map('trim', $finalTrees), function($v) {
        return $v !== '' && $v !== 'BLANKO' && $v !== 'Metadata File Not Found';
    }));

    $cleanLocs = array_values(array_filter(array_map('trim', $finalLocs), function($v) {
        return $v !== '' && $v !== 'Metadata File Not Found';
    }));

    // Format list: case-insensitive unique & taruh 'Lainnya' di akhir jika ada
    $formatList = function($list) {
        $hasLainnya = false;
        $filtered = [];
        foreach ($list as $item) {
            if (strcasecmp($item, 'Lainnya') === 0 || strcasecmp($item, 'Lainnnya') === 0) {
                $hasLainnya = true;
            } else {
                $filtered[] = $item;
            }
        }
        $unique = [];
        $lowerSeen = [];
        foreach ($filtered as $it) {
            $low = strtolower($it);
            if (!isset($lowerSeen[$low])) {
                $lowerSeen[$low] = true;
                $unique[] = $it;
            }
        }
        if ($hasLainnya) {
            $unique[] = 'Lainnya';
        }
        return array_values($unique);
    };

    return [
        'groupId' => $groupId,
        'project' => $projectInfo,
        'treeTypes' => $formatList($cleanTrees),
        'locations' => $formatList($cleanLocs)
    ];
}

// --- 2. IMAGE COMPRESSION ---
function compressAndResizeImage($source, $destination, $quality, $maxWidth)
{
    $info = getimagesize($source);
    if (!$info)
        return false;
    $mime = $info['mime'];

    if ($mime == 'image/jpeg')
        $image = imagecreatefromjpeg($source);
    elseif ($mime == 'image/png')
        $image = imagecreatefrompng($source);
    else
        return false;

    $width = imagesx($image);
    $height = imagesy($image);

    if ($width > $maxWidth) {
        $newWidth = $maxWidth;
        $newHeight = floor($height * ($maxWidth / $width));
        $image_p = imagecreatetruecolor($newWidth, $newHeight);
        if ($mime == 'image/png') {
            imagealphablending($image_p, false);
            imagesavealpha($image_p, true);
        }
        imagecopyresampled($image_p, $image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
        $image = $image_p;
    }

    if ($mime == 'image/png')
        imagepng($image, $destination, 8);
    else
        imagejpeg($image, $destination, $quality);

    imagedestroy($image);
    return true;
}

function ensureActivityModeColumns(PDO $conn)
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        // 1. Kolom 3-Mode & Tally Sheet pada tabel geotags (1x ALTER agar cepat & aman di tabel besar)
        $gCols = [];
        $stG = $conn->query("SHOW COLUMNS FROM geotags");
        while ($row = $stG->fetch(PDO::FETCH_ASSOC)) {
            $gCols[strtolower($row['Field'])] = true;
        }
        $gAdds = [];
        if (empty($gCols['activitymode'])) $gAdds[] = "ADD COLUMN activityMode varchar(32) NOT NULL DEFAULT 'penanaman'";
        if (empty($gCols['plotnumber']))   $gAdds[] = "ADD COLUMN plotNumber varchar(64) NOT NULL DEFAULT ''";
        if (empty($gCols['subtype']))      $gAdds[] = "ADD COLUMN subType varchar(64) NOT NULL DEFAULT ''";
        if (empty($gCols['countqty']))     $gAdds[] = "ADD COLUMN countQty int(11) DEFAULT NULL";
        if (!empty($gAdds)) {
            $sqlAlter = "ALTER TABLE geotags " . implode(", ", $gAdds);
            try { $conn->exec($sqlAlter . ", ALGORITHM=INSTANT"); } catch (Throwable $e1) { $conn->exec($sqlAlter); }
        }

        // Index untuk mempercepat filter Mode, Plot, dan Sub-Tipe (Tally Sheet 1/2/3)
        try {
            $idxRows = $conn->query("SHOW INDEX FROM geotags")->fetchAll(PDO::FETCH_ASSOC);
            $idxNames = [];
            foreach ($idxRows as $ir) $idxNames[strtolower($ir['Key_name'])] = true;
            if (empty($idxNames['idx_geotags_mode']))    $conn->exec("ALTER TABLE geotags ADD INDEX idx_geotags_mode (activityMode)");
            if (empty($idxNames['idx_geotags_plot']))    $conn->exec("ALTER TABLE geotags ADD INDEX idx_geotags_plot (plotNumber)");
            if (empty($idxNames['idx_geotags_subtype'])) $conn->exec("ALTER TABLE geotags ADD INDEX idx_geotags_subtype (subType)");
        } catch (Throwable $eIdx) {}

        // 2. Kolom plotNumber pada monitoring_logs
        if ($conn->query("SHOW COLUMNS FROM monitoring_logs LIKE 'plotNumber'")->rowCount() === 0) {
            $conn->exec("ALTER TABLE monitoring_logs ADD COLUMN plotNumber varchar(64) NOT NULL DEFAULT ''");
        }

        // 3. Kolom Header Tally Sheet (areaHa & desaKecamatan) pada projects
        $pCols = [];
        $stP = $conn->query("SHOW COLUMNS FROM projects");
        while ($pr = $stP->fetch(PDO::FETCH_ASSOC)) {
            $pCols[strtolower($pr['Field'])] = true;
        }
        $pAdds = [];
        if (empty($pCols['areaha']))        $pAdds[] = "ADD COLUMN areaHa varchar(64) NOT NULL DEFAULT ''";
        if (empty($pCols['desakecamatan'])) $pAdds[] = "ADD COLUMN desaKecamatan varchar(255) NOT NULL DEFAULT ''";
        if (!empty($pAdds)) {
            $conn->exec("ALTER TABLE projects " . implode(", ", $pAdds));
        }
    } catch (Throwable $e) {}
}

// --- 2b. SIMPAN GEOTAG (manual / QR) ---
// Mengembalikan ['ok'=>true,'id'=>..,'mode'=>insert|fill|monitoring|duplicate] atau ['ok'=>false,'code','message','http'].
function apiSaveGeotag(PDO $conn, array $g)
{
    $deviceId = $g['deviceId'] ?? '';
    $timestamp = $g['timestamp'] ?? '';
    $height = isset($g['heightCm']) && $g['heightCm'] !== '' ? (float) $g['heightCm'] : null;
    $diameter = isset($g['diameterCm']) && $g['diameterCm'] !== '' ? (float) $g['diameterCm'] : null;
    $officer = mb_substr(trim((string) ($g['officerName'] ?? '')), 0, 100);
    $rawMode = strtolower(trim((string) ($g['activityMode'] ?? 'penanaman')));
    $activityMode = in_array($rawMode, ['penanaman', 'pemantauan', 'penilaian'], true) ? $rawMode : 'penanaman';
    $plotNumber = mb_substr(trim((string) ($g['plotNumber'] ?? '')), 0, 64);
    $subType = mb_substr(trim((string) ($g['subType'] ?? '')), 0, 64);
    $countQty = isset($g['countQty']) && $g['countQty'] !== '' && $g['countQty'] !== null ? (int) $g['countQty'] : null;

    // Isi otomatis Lokasi Penanaman & Nama Petugas berdasarkan setting Admin pada Project ID (jika lokasi belum dipilih di lapangan)
    try {
        $pSt = $conn->prepare("SELECT locationName, officers FROM projects WHERE projectId = ? LIMIT 1");
        $pSt->execute([$g['projectId'] ?? 0]);
        $pRow = $pSt->fetch(PDO::FETCH_ASSOC);
        if ($pRow) {
            $projLoc = trim((string)($pRow['locationName'] ?? ''));
            $submittedLoc = trim((string)($g['locationName'] ?? ''));
            if (($submittedLoc === '' || $submittedLoc === '-') && $projLoc !== '' && $projLoc !== '-') {
                $g['locationName'] = $projLoc;
            }
            $projOfficers = trim((string)($pRow['officers'] ?? ''));
            if ($officer === '' && $projOfficers !== '' && $projOfficers !== '-') {
                $officer = mb_substr($projOfficers, 0, 100);
            }
        }
    } catch (Exception $e) {}

    $vals = [$g['projectId'], $g['latitude'], $g['longitude'], $g['locationName'] ?? '', $timestamp, $g['itemType'], $g['condition'], $g['details'] ?? '', $g['photoPath'] ?? '', $deviceId, $height, $diameter, $officer, $activityMode, $plotNumber, $subType, $countQty];
    $insertSql = "INSERT INTO geotags (projectId, latitude, longitude, locationName, timestamp, itemType, `condition`, details, photoPath, isSynced, deviceId, heightCm, diameterCm, officerName, activityMode, plotNumber, subType, countQty) VALUES (?,?,?,?,?,?,?,?,?,1,?,?,?,?,?,?,?,?)";

    // Ganti nama file foto agar rapi (hanya untuk file lokal di server)
    $renamePhoto = function ($oldPath, $loc, $type, $time, $id) {
        if (empty($oldPath) || strpos($oldPath, 'http') === 0 || !file_exists($oldPath))
            return $oldPath;
        $cleanLoc = preg_replace('/[^A-Za-z0-9]/', '_', $loc ?? '');
        $cleanType = preg_replace('/[^A-Za-z0-9]/', '_', $type ?? '');
        $date = date('Y-m-d', strtotime($time ?: 'now'));
        $ext = pathinfo($oldPath, PATHINFO_EXTENSION) ?: 'jpg';
        $newPath = 'uploads/' . $cleanLoc . '_' . $cleanType . '_' . $date . '_' . $id . '.' . $ext;
        return rename($oldPath, $newPath) ? $newPath : $oldPath;
    };
    $finalizeGeotagPhoto = function ($geotagId) use ($conn, $g, $renamePhoto) {
        $old = $g['photoPath'] ?? '';
        $new = $renamePhoto($old, $g['locationName'] ?? '', $g['itemType'] ?? '', $g['timestamp'] ?? '', $geotagId);
        if ($new !== $old)
            $conn->prepare("UPDATE geotags SET photoPath = ? WHERE id = ?")->execute([$new, $geotagId]);
    };

    $serverId = (int) ($g['serverId'] ?? 0);

    // 1) Input manual (tanpa QR): selalu data baru
    if ($serverId <= 0) {
        // Anti-dobel: data yang sama persis (perangkat+waktu+lokasi) dari retry/sync ganda tidak disimpan lagi
        if ($deviceId !== '' && $timestamp !== '') {
            $dup = $conn->prepare("SELECT id FROM geotags WHERE projectId = ? AND deviceId = ? AND timestamp = ? AND ABS(latitude - ?) < 0.0000001 AND ABS(longitude - ?) < 0.0000001 LIMIT 1");
            $dup->execute([$g['projectId'], $deviceId, $timestamp, $g['latitude'], $g['longitude']]);
            $existing = $dup->fetchColumn();
            if ($existing) {
                return ['ok' => true, 'id' => (int) $existing, 'mode' => 'duplicate'];
            }
        }
        $conn->prepare($insertSql)->execute($vals);
        $newId = (int) $conn->lastInsertId();
        $finalizeGeotagPhoto($newId);
        return ['ok' => true, 'id' => $newId, 'mode' => 'insert'];
    }

    // 2) Input via QR: validasi dulu (Terkunci ke Group Project, lokasi penanaman & project di dalam grup bebas dipilih di lapangan)
    $r = qr_resolve($conn, $serverId, $g['projectId'] ?? 0, $g['qrToken'] ?? '', $g['groupId'] ?? 0);
    if (!$r['ok'])
        return $r;

    // 2a) QR masih kosong -> isi pertama kali (diklaim atomik supaya tidak bisa terisi dua kali)
    if ($r['state'] === 'unused') {
        if ($r['legacy']) {
            $up = $conn->prepare("UPDATE geotags SET projectId=?, latitude=?, longitude=?, locationName=?, timestamp=?, itemType=?, `condition`=?, details=?, photoPath=?, isSynced=1, deviceId=?, heightCm=?, diameterCm=?, officerName=? WHERE id=? AND itemType='BLANKO'");
            $up->execute(array_merge($vals, [$r['geotagId']]));
            if ($up->rowCount() === 1) {
                $finalizeGeotagPhoto($r['geotagId']);
                return ['ok' => true, 'id' => $r['geotagId'], 'mode' => 'fill'];
            }
        } else {
            $conn->beginTransaction();
            try {
                $claim = $conn->prepare("UPDATE qr_blanks SET status='used', used_at=NOW(), used_by=?, projectId=?, locationName=?, groupId=COALESCE(NULLIF(groupId, 0), ?) WHERE id=? AND status='unused'");
                $claim->execute([
                    $deviceId,
                    (int) ($g['projectId'] ?? 0),
                    (string) ($g['locationName'] ?? ''),
                    !empty($r['groupId']) ? (int) $r['groupId'] : null,
                    $serverId
                ]);
                if ($claim->rowCount() === 1) {
                    $conn->prepare($insertSql)->execute($vals);
                    $newId = (int) $conn->lastInsertId();
                    $conn->prepare("UPDATE qr_blanks SET geotagId=? WHERE id=?")->execute([$newId, $serverId]);
                    $conn->commit();
                    $finalizeGeotagPhoto($newId);
                    return ['ok' => true, 'id' => $newId, 'mode' => 'fill'];
                }
                $conn->commit();
            } catch (Throwable $e) {
                if ($conn->inTransaction())
                    $conn->rollBack();
                throw $e;
            }
        }
        // Kalah balapan dengan perangkat lain -> hitung ulang statusnya
        $r = qr_resolve($conn, $serverId, $g['projectId'] ?? 0, $g['qrToken'] ?? '', $g['groupId'] ?? 0);
        if (!$r['ok'])
            return $r;
    }

    // 2b) QR sudah terisi -> bukan menimpa, melainkan catatan pemantauan
    $geotagId = (int) $r['geotagId'];
    $gs = $conn->prepare("SELECT id, deviceId, timestamp FROM geotags WHERE id = ?");
    $gs->execute([$geotagId]);
    $row = $gs->fetch(PDO::FETCH_ASSOC);
    if (!$row)
        return qr_fail('QR_ORPHAN', 'Data bibit untuk QR ini sudah dihapus dari server.');

    // Kiriman ulang dari pengisian pertama (jaringan putus saat sinkron) -> anggap sukses
    if ($row['deviceId'] === $deviceId && $row['timestamp'] === $timestamp)
        return ['ok' => true, 'id' => $geotagId, 'mode' => 'duplicate'];

    $conn->prepare("INSERT IGNORE INTO monitoring_logs (qrId, geotagId, projectId, latitude, longitude, timestamp, `condition`, details, photoPath, deviceId, heightCm, diameterCm, officerName, plotNumber) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
        ->execute([$serverId, $geotagId, $g['projectId'], $g['latitude'], $g['longitude'], $timestamp, $g['condition'], $g['details'] ?? '', $g['photoPath'] ?? '', $deviceId, $height, $diameter, $officer, $plotNumber]);
    $logId = (int) $conn->lastInsertId();
    if ($logId > 0) {
        // Kondisi terbaru bibit ikut diperbarui; data awal (lokasi/jenis/foto) tidak diubah
        $conn->prepare("UPDATE geotags SET `condition` = ? WHERE id = ?")->execute([$g['condition'], $geotagId]);
        $old = $g['photoPath'] ?? '';
        $new = $renamePhoto($old, $g['locationName'] ?? '', $g['itemType'] ?? '', $timestamp, $geotagId . '_m' . $logId);
        if ($new !== $old)
            $conn->prepare("UPDATE monitoring_logs SET photoPath = ? WHERE id = ?")->execute([$new, $logId]);
    }
    return ['ok' => true, 'id' => $geotagId, 'mode' => 'monitoring', 'logId' => $logId];
}

// --- 3. INIT DB ---
try {
    $db = new Database();
    $conn = $db->getConnection();
    qr_ensure_measure_columns($conn);
    ensureActivityModeColumns($conn);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'DB Error']);
    exit();
}

// --- 4. ROUTING ---
$method = $_SERVER['REQUEST_METHOD'];
$path = isset($_GET['path']) ? trim($_GET['path'], '/') : '';

// Fallback jika URL rewrite tidak mengisi query parameter 'path'
if ($path === '') {
    $reqUri = $_SERVER['REQUEST_URI'] ?? '';
    $scriptName = $_SERVER['SCRIPT_NAME'] ?? '';
    $uriPath = parse_url($reqUri, PHP_URL_PATH);
    $uriPath = preg_replace('#^' . preg_quote(dirname($scriptName), '#') . '#', '', $uriPath);
    $uriPath = preg_replace('#^/api/#', '', $uriPath);
    $path = trim($uriPath, '/');
}

// Master data SANTI (meta/metadata), status & cek versi aplikasi bersifat publik agar selalu bisa ditarik oleh APK
$isPublic = ($path === '' || $path === 'status' || $path === 'meta' || $path === 'metadata' || $path === 'api/meta' || $path === 'api/metadata' || $path === 'app_version' || $path === 'api/app_version' || $path === 'app_download' || $path === 'api/app_download');

if (!$isPublic && !isAuthorized()) {
    http_response_code(401);
    die(json_encode(['success' => false, 'message' => 'Unauthorized']));
}

switch ($path) {
    case '':
    case 'status':
        echo json_encode(['status' => 'online', 'version' => '1.1', 'time' => date('Y-m-d H:i:s'), 'Sinkronisasi Berhasil']);
        break;

    case 'meta':
    case 'metadata':
    case 'api/meta':
    case 'api/metadata':
        $reqGroupId = isset($_GET['groupId']) ? (int)$_GET['groupId'] : 0;
        $reqProjectId = isset($_GET['projectId']) ? (int)$_GET['projectId'] : 0;
        $metaData = getSantiMetadata($conn, $reqGroupId, $reqProjectId);
        echo json_encode(['success' => true, 'data' => $metaData]);
        break;

    case 'projects':
        if ($method === 'GET') {
            $stmt = $conn->query("SELECT p.*, COALESCE(pg.name, '') AS groupName FROM projects p LEFT JOIN project_groups pg ON pg.id = p.groupId ORDER BY p.projectId DESC");
            echo json_encode(['success' => true, 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
        } elseif ($method === 'POST') {
            $data = json_decode(file_get_contents('php://input'), true);
            // Jangan timpa setting locationName/officers milik Admin jika projectId sudah dibuat Admin di server
            $chk = $conn->prepare("SELECT projectId FROM projects WHERE projectId = ? LIMIT 1");
            $chk->execute([$data['projectId']]);
            if (!$chk->fetchColumn()) {
                $sql = "INSERT INTO projects (projectId, activityName, locationName, officers, status) VALUES (?,?,?,?,?)";
                $conn->prepare($sql)->execute([$data['projectId'], $data['activityName'], $data['locationName'], $data['officers'], $data['status'] ?? 'Active']);
            }
            echo json_encode(['success' => true, 'message' => 'Project synced']);
        }
        break;

    case 'geotags':
        if ($method === 'GET') {
            if (isset($_GET['projectId'])) {
                $pid = (int) $_GET['projectId'];
                // Sertakan juga pohon ber-QR dalam Group Project yang sama agar bisa dipantau lintas project/lokasi di grup tersebut
                $sql = "SELECT geotags.*, qb.id AS serverId, COALESCE(NULLIF(qb.groupId, 0), p.groupId, 0) AS groupId
                        FROM geotags
                        LEFT JOIN qr_blanks qb ON qb.geotagId = geotags.id
                        LEFT JOIN projects p ON p.projectId = geotags.projectId
                        WHERE geotags.projectId = ?
                           OR (qb.id IS NOT NULL AND COALESCE(NULLIF(qb.groupId, 0), p.groupId, 0) > 0
                               AND COALESCE(NULLIF(qb.groupId, 0), p.groupId, 0) = (SELECT COALESCE(groupId, 0) FROM projects WHERE projectId = ? LIMIT 1))
                        ORDER BY geotags.id DESC";
                $stmt = $conn->prepare($sql);
                $stmt->execute([$pid, $pid]);
            } else {
                $sql = "SELECT geotags.*, qb.id AS serverId, COALESCE(NULLIF(qb.groupId, 0), p.groupId, 0) AS groupId
                        FROM geotags
                        LEFT JOIN qr_blanks qb ON qb.geotagId = geotags.id
                        LEFT JOIN projects p ON p.projectId = geotags.projectId
                        ORDER BY geotags.id DESC";
                $stmt = $conn->prepare($sql);
                $stmt->execute();
            }
            echo json_encode(['success' => true, 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
        } elseif ($method === 'POST') {
            $data = json_decode(file_get_contents('php://input'), true);

            if (isset($data['geotags']) && is_array($data['geotags'])) {
                // Bulk: tiap item diproses mandiri; yang gagal dilaporkan, yang lain tetap tersimpan
                $okCount = 0;
                $failed = [];
                foreach ($data['geotags'] as $i => $g) {
                    try {
                        $res = apiSaveGeotag($conn, $g);
                        if ($res['ok'])
                            $okCount++;
                        else
                            $failed[] = ['index' => $i, 'serverId' => $g['serverId'] ?? null, 'code' => $res['code'], 'message' => $res['message']];
                    } catch (Throwable $e) {
                        $failed[] = ['index' => $i, 'serverId' => $g['serverId'] ?? null, 'code' => 'SERVER_ERROR', 'message' => 'Kesalahan server'];
                    }
                }
                echo json_encode(['success' => empty($failed), 'message' => empty($failed) ? 'Bulk synced' : 'Sebagian data ditolak', 'synced' => $okCount, 'failed' => $failed]);
            } else {
                try {
                    $res = apiSaveGeotag($conn, is_array($data) ? $data : []);
                } catch (Throwable $e) {
                    http_response_code(500);
                    echo json_encode(['success' => false, 'code' => 'SERVER_ERROR', 'message' => 'Kesalahan server']);
                    break;
                }
                if ($res['ok']) {
                    echo json_encode(['success' => true, 'id' => $res['id'], 'mode' => $res['mode']]);
                } else {
                    http_response_code($res['http']);
                    echo json_encode(['success' => false, 'code' => $res['code'], 'message' => $res['message']]);
                }
            }
        }
        break;

    case 'monitoring':
        // Riwayat pengukuran semua petugas untuk satu project / Group Project (diunduh agar bisa dilihat offline)
        if ($method === 'GET') {
            $pid = (int) ($_GET['projectId'] ?? 0);
            if ($pid <= 0) {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'projectId wajib diisi']);
                break;
            }
            $stmt = $conn->prepare("SELECT m.qrId, m.timestamp, m.`condition`, m.details, m.heightCm, m.diameterCm, m.officerName, m.deviceId, m.plotNumber
                                    FROM monitoring_logs m
                                    LEFT JOIN qr_blanks qb ON qb.id = m.qrId
                                    LEFT JOIN projects p ON p.projectId = m.projectId
                                    WHERE m.projectId = ?
                                       OR (COALESCE(NULLIF(qb.groupId, 0), p.groupId, 0) > 0
                                           AND COALESCE(NULLIF(qb.groupId, 0), p.groupId, 0) = (SELECT COALESCE(groupId, 0) FROM projects WHERE projectId = ? LIMIT 1))
                                    ORDER BY m.qrId ASC, m.timestamp ASC");
            $stmt->execute([$pid, $pid]);
            echo json_encode(['success' => true, 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
        }
        break;

    case 'qr':
        // Cek QR sebelum form diisi (dipakai aplikasi saat online): valid? kosong atau sudah terisi?
        if ($method === 'GET') {
            $r = qr_resolve($conn, $_GET['id'] ?? 0, $_GET['projectId'] ?? 0, $_GET['t'] ?? '', $_GET['groupId'] ?? 0);
            if (!$r['ok']) {
                http_response_code($r['http']);
                echo json_encode(['success' => false, 'code' => $r['code'], 'message' => $r['message']]);
                break;
            }
            $out = [
                'success' => true,
                'state' => $r['state'],
                'projectId' => $r['projectId'],
                'groupId' => $r['groupId'] ?? 0,
                'groupName' => $r['groupName'] ?? '',
                'geotagId' => $r['geotagId'],
                'trackingCode' => qr_tracking_code($_GET['id'] ?? 0, $r['groupName'] ?? '', $r['projectId'] ?? 0, $r['groupId'] ?? 0),
            ];
            if ($r['state'] === 'used') {
                $gs = $conn->prepare("SELECT itemType, locationName, `condition`, timestamp, latitude, longitude FROM geotags WHERE id = ?");
                $gs->execute([$r['geotagId']]);
                $info = $gs->fetch(PDO::FETCH_ASSOC);
                if (!$info) {
                    http_response_code(409);
                    echo json_encode(['success' => false, 'code' => 'QR_ORPHAN', 'message' => 'Data bibit untuk QR ini sudah dihapus dari server.']);
                    break;
                }
                $ms = $conn->prepare("SELECT COUNT(*) AS total, MAX(timestamp) AS last_at FROM monitoring_logs WHERE qrId = ?");
                $ms->execute([(int) ($_GET['id'] ?? 0)]);
                $m = $ms->fetch(PDO::FETCH_ASSOC);
                $out['info'] = $info;
                // Pengisian pertama QR kosong dihitung sebagai Pemantauan Pertama (Sesi #1)
                $out['monitoringCount'] = 1 + (int) ($m['total'] ?? 0);
                $out['lastMonitoredAt'] = !empty($m['last_at']) ? $m['last_at'] : ($info['timestamp'] ?? null);
            }
            echo json_encode($out);
        }
        break;

    case 'upload':
        if ($method === 'POST' && isset($_FILES['photo'])) {
            $uploadDir = 'uploads/';
            if (!file_exists($uploadDir))
                mkdir($uploadDir, 0755, true);
            $file = $_FILES['photo'];
            $targetPath = $uploadDir . $file['name'];

            // Deteksi URL base API secara dinamis sesuai host/domain/IP yang sedang aktif
            $proto = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' || (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443)) ? "https://" : "http://";
            $host = $_SERVER['HTTP_HOST'] ?? 'seedloc.my.id';
            $scriptDir = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\');
            $apiUrl = $proto . $host . ($scriptDir ? $scriptDir . '/' : '/');
            $fullPhotoUrl = $apiUrl . $targetPath;

            if (getimagesize($file['tmp_name'])) {
                if (compressAndResizeImage($file['tmp_name'], $targetPath, 75, 1000)) {
                    echo json_encode(['success' => true, 'path' => $targetPath, 'url' => $fullPhotoUrl]);
                } else {
                    if (move_uploaded_file($file['tmp_name'], $targetPath))
                        echo json_encode(['success' => true, 'path' => $targetPath, 'url' => $fullPhotoUrl]);
                    else {
                        http_response_code(500);
                        echo json_encode(['success' => false, 'message' => 'Gagal menyimpan file ke folder uploads/. Pastikan izin folder 0755/0777.']);
                    }
                }
            } else {
                http_response_code(400);
                echo json_encode(['success' => false, 'message' => 'File yang diupload bukan format gambar valid']);
            }
        }
        break;

    case 'stats':
        $stats = [
            'totalProjects' => $conn->query("SELECT COUNT(*) FROM projects")->fetchColumn(),
            'totalGeotags' => $conn->query("SELECT COUNT(*) FROM geotags")->fetchColumn(),
            'syncedGeotags' => $conn->query("SELECT COUNT(*) FROM geotags WHERE isSynced=1")->fetchColumn()
        ];
        echo json_encode(['success' => true, 'data' => $stats]);
        break;

    case 'app_version':
    case 'api/app_version':
        try {
            $conn->exec("CREATE TABLE IF NOT EXISTS app_versions (
                id INT AUTO_INCREMENT PRIMARY KEY,
                versionCode INT NOT NULL,
                versionName VARCHAR(32) NOT NULL,
                apkFileName VARCHAR(255) NOT NULL DEFAULT '',
                apkUrl VARCHAR(512) NOT NULL DEFAULT '',
                fileSize BIGINT DEFAULT 0,
                sha256 VARCHAR(64) DEFAULT '',
                changelog TEXT,
                forceUpdate TINYINT(1) DEFAULT 0,
                isActive TINYINT(1) DEFAULT 1,
                createdAt TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

            $row = $conn->query("SELECT * FROM app_versions WHERE isActive = 1 ORDER BY versionCode DESC, id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);

            if (!$row) {
                echo json_encode([
                    'success' => true,
                    'hasRelease' => false,
                    'versionCode' => 1,
                    'versionName' => '1.0.0',
                    'apkUrl' => '',
                    'fileSize' => 0,
                    'sha256' => '',
                    'changelog' => 'Versi awal aplikasi SeedLoc.',
                    'forceUpdate' => false,
                ]);
                break;
            }

            $proto = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' || (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443)) ? "https://" : "http://";
            $host = $_SERVER['HTTP_HOST'] ?? 'seedloc.my.id';
            $scriptDir = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\');
            $baseApiUrl = $proto . $host . ($scriptDir ? $scriptDir . '/' : '/');

            $fileName = basename((string)($row['apkFileName'] ?? ''));
            $docRoot = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/\\');
            $candidateFiles = [
                __DIR__ . '/releases/' . $fileName,
                dirname(__DIR__) . '/releases/' . $fileName,
                dirname(dirname(__DIR__)) . '/releases/' . $fileName,
                dirname(__DIR__) . '/api/releases/' . $fileName,
                dirname(dirname(__DIR__)) . '/api/releases/' . $fileName,
                dirname(__DIR__) . '/admin/releases/' . $fileName,
                dirname(__DIR__) . '/dashboard/releases/' . $fileName,
                dirname(__DIR__) . '/Dashboard/releases/' . $fileName,
                dirname(__DIR__) . '/Dashboard/admin/releases/' . $fileName,
                dirname(__DIR__) . '/dashboard/admin/releases/' . $fileName,
            ];
            if ($docRoot !== '') {
                $candidateFiles[] = $docRoot . '/releases/' . $fileName;
                $candidateFiles[] = $docRoot . '/api/releases/' . $fileName;
                $candidateFiles[] = $docRoot . '/admin/releases/' . $fileName;
                $candidateFiles[] = $docRoot . '/Dashboard/admin/releases/' . $fileName;
            }
            $foundLocalFile = null;
            if ($fileName !== '') {
                foreach ($candidateFiles as $cf) {
                    if (is_file($cf)) {
                        $foundLocalFile = $cf;
                        break;
                    }
                }
                if ($foundLocalFile === null) {
                    $globs = array_merge(
                        glob(dirname(__DIR__) . '/*/releases/' . $fileName) ?: [],
                        glob(dirname(__DIR__) . '/*/*/releases/' . $fileName) ?: []
                    );
                    foreach ($globs as $gf) {
                        if (is_file($gf)) {
                            $foundLocalFile = $gf;
                            break;
                        }
                    }
                }
            }

            $downloadUrl = trim((string)($row['apkUrl'] ?? ''));
            if ($foundLocalFile !== null || $fileName !== '') {
                $downloadUrl = $baseApiUrl . 'index.php?path=app_download&id=' . (int)$row['id'];
            }

            $directUrl = $downloadUrl;
            if ($fileName !== '' && $foundLocalFile !== null) {
                $realFound = str_replace('\\', '/', realpath($foundLocalFile) ?: $foundLocalFile);
                $realDocRoot = $docRoot !== '' ? str_replace('\\', '/', realpath($docRoot) ?: $docRoot) : '';
                if ($realDocRoot !== '' && strpos($realFound, $realDocRoot . '/') === 0) {
                    $relWebPath = substr($realFound, strlen($realDocRoot) + 1);
                    $parts = array_map('rawurlencode', explode('/', $relWebPath));
                    $directUrl = $proto . $host . '/' . implode('/', $parts);
                } elseif (is_file(__DIR__ . '/releases/' . $fileName)) {
                    $directUrl = $baseApiUrl . 'releases/' . rawurlencode($fileName);
                } elseif (is_file(dirname(__DIR__) . '/releases/' . $fileName)) {
                    $directUrl = $proto . $host . '/releases/' . rawurlencode($fileName);
                }
            }

            // Utamakan URL statis langsung (directUrl) sebagai apkUrl utama agar bebas timeout PHP saat unduh 70+ MB
            echo json_encode([
                'success' => true,
                'hasRelease' => true,
                'id' => (int)$row['id'],
                'versionCode' => (int)$row['versionCode'],
                'versionName' => (string)$row['versionName'],
                'apkUrl' => $directUrl ?: $downloadUrl,
                'directApkUrl' => $directUrl ?: $downloadUrl,
                'fallbackApkUrl' => $downloadUrl,
                'fileSize' => (int)($row['fileSize'] ?? 0),
                'sha256' => (string)($row['sha256'] ?? ''),
                'changelog' => (string)($row['changelog'] ?? ''),
                'forceUpdate' => ((int)($row['forceUpdate'] ?? 0)) === 1,
                'releasedAt' => (string)($row['createdAt'] ?? ''),
            ]);
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Gagal memeriksa versi aplikasi: ' . $e->getMessage()]);
        }
        break;

    case 'app_download':
    case 'api/app_download':
        try {
            @set_time_limit(0);
            @ini_set('max_execution_time', '0');
            @ini_set('zlib.output_compression', 'Off');
            $id = (int)($_GET['id'] ?? 0);
            if ($id > 0) {
                $st = $conn->prepare("SELECT * FROM app_versions WHERE id = ? LIMIT 1");
                $st->execute([$id]);
                $row = $st->fetch(PDO::FETCH_ASSOC);
            } else {
                $row = $conn->query("SELECT * FROM app_versions WHERE isActive = 1 ORDER BY versionCode DESC, id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            }
            if (!$row) {
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'Rilis APK belum tersedia di server.']);
                break;
            }
            $fileName = basename((string)($row['apkFileName'] ?? ''));
            $docRoot = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/\\');
            $candidateFiles = [
                __DIR__ . '/releases/' . $fileName,
                dirname(__DIR__) . '/releases/' . $fileName,
                dirname(dirname(__DIR__)) . '/releases/' . $fileName,
                dirname(__DIR__) . '/api/releases/' . $fileName,
                dirname(dirname(__DIR__)) . '/api/releases/' . $fileName,
                dirname(__DIR__) . '/admin/releases/' . $fileName,
                dirname(__DIR__) . '/dashboard/releases/' . $fileName,
                dirname(__DIR__) . '/Dashboard/releases/' . $fileName,
                dirname(__DIR__) . '/Dashboard/admin/releases/' . $fileName,
                dirname(__DIR__) . '/dashboard/admin/releases/' . $fileName,
            ];
            if ($docRoot !== '') {
                $candidateFiles[] = $docRoot . '/releases/' . $fileName;
                $candidateFiles[] = $docRoot . '/api/releases/' . $fileName;
                $candidateFiles[] = $docRoot . '/admin/releases/' . $fileName;
                $candidateFiles[] = $docRoot . '/Dashboard/admin/releases/' . $fileName;
            }
            $filePath = null;
            if ($fileName !== '') {
                foreach ($candidateFiles as $cf) {
                    if (is_file($cf)) {
                        $filePath = $cf;
                        break;
                    }
                }
                if ($filePath === null) {
                    $globs = array_merge(
                        glob(dirname(__DIR__) . '/*/releases/' . $fileName) ?: [],
                        glob(dirname(__DIR__) . '/*/*/releases/' . $fileName) ?: []
                    );
                    foreach ($globs as $gf) {
                        if (is_file($gf)) {
                            $filePath = $gf;
                            break;
                        }
                    }
                }
            }
            if ($filePath !== null && is_file($filePath)) {
                while (ob_get_level()) {
                    ob_end_clean();
                }
                header('Content-Description: File Transfer');
                header('Content-Type: application/vnd.android.package-archive');
                header('Content-Disposition: attachment; filename="SeedLoc-v' . preg_replace('/[^0-9A-Za-z._-]/', '', $row['versionName']) . '.apk"');
                header('Content-Transfer-Encoding: binary');
                header('Expires: 0');
                header('Cache-Control: must-revalidate');
                header('Pragma: public');
                header('Content-Length: ' . filesize($filePath));
                $fp = @fopen($filePath, 'rb');
                if ($fp) {
                    while (!feof($fp)) {
                        echo fread($fp, 1048576);
                        @flush();
                    }
                    fclose($fp);
                } else {
                    readfile($filePath);
                }
                exit;
            } elseif (!empty($row['apkUrl']) && strpos($row['apkUrl'], 'app_download') === false) {
                header('Location: ' . $row['apkUrl']);
                exit;
            } else {
                http_response_code(404);
                echo json_encode(['success' => false, 'message' => 'File APK tidak ditemukan di server (' . $fileName . ').']);
            }
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Gagal mengunduh APK: ' . $e->getMessage()]);
        }
        break;

    default:
        http_response_code(404);
        echo json_encode(['error' => 'Not Found']);
        break;
}
?>