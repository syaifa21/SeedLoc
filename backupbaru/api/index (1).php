<?php
// api/index.php - Tahap 6: Centralized Metadata

require_once 'config.php';
require_once 'db.php';
require_once 'qr_helper.php';

// --- LOAD METADATA DARI FILE TERPISAH ---
$metadata = require 'metadata.php'; // Load array dari file

// --- 1. CONFIG SECURITY ---
$API_KEY_SECRET = 'SeedLoc_Secret_Key_2025_Secure';

function isAuthorized()
{
    global $API_KEY_SECRET;
    $headers = getallheaders();
    $clientKey = $headers['X-API-KEY'] ?? $_SERVER['HTTP_X_API_KEY'] ?? '';
    return $clientKey === $API_KEY_SECRET;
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

// --- 2b. SIMPAN GEOTAG (manual / QR) ---
// Mengembalikan ['ok'=>true,'id'=>..,'mode'=>insert|fill|monitoring|duplicate] atau ['ok'=>false,'code','message','http'].
function apiSaveGeotag(PDO $conn, array $g)
{
    $deviceId = $g['deviceId'] ?? '';
    $timestamp = $g['timestamp'] ?? '';
    $vals = [$g['projectId'], $g['latitude'], $g['longitude'], $g['locationName'] ?? '', $timestamp, $g['itemType'], $g['condition'], $g['details'] ?? '', $g['photoPath'] ?? '', $deviceId];
    $insertSql = "INSERT INTO geotags (projectId, latitude, longitude, locationName, timestamp, itemType, `condition`, details, photoPath, isSynced, deviceId) VALUES (?,?,?,?,?,?,?,?,?,1,?)";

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
        $conn->prepare($insertSql)->execute($vals);
        $newId = (int) $conn->lastInsertId();
        $finalizeGeotagPhoto($newId);
        return ['ok' => true, 'id' => $newId, 'mode' => 'insert'];
    }

    // 2) Input via QR: validasi dulu
    $r = qr_resolve($conn, $serverId, $g['projectId'] ?? 0, $g['qrToken'] ?? '');
    if (!$r['ok'])
        return $r;

    // 2a) QR masih kosong -> isi pertama kali (diklaim atomik supaya tidak bisa terisi dua kali)
    if ($r['state'] === 'unused') {
        if ($r['legacy']) {
            $up = $conn->prepare("UPDATE geotags SET projectId=?, latitude=?, longitude=?, locationName=?, timestamp=?, itemType=?, `condition`=?, details=?, photoPath=?, isSynced=1, deviceId=? WHERE id=? AND itemType='BLANKO'");
            $up->execute(array_merge($vals, [$r['geotagId']]));
            if ($up->rowCount() === 1) {
                $finalizeGeotagPhoto($r['geotagId']);
                return ['ok' => true, 'id' => $r['geotagId'], 'mode' => 'fill'];
            }
        } else {
            $conn->beginTransaction();
            try {
                $claim = $conn->prepare("UPDATE qr_blanks SET status='used', used_at=NOW(), used_by=? WHERE id=? AND status='unused'");
                $claim->execute([$deviceId, $serverId]);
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
        $r = qr_resolve($conn, $serverId, $g['projectId'] ?? 0, $g['qrToken'] ?? '');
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

    $conn->prepare("INSERT IGNORE INTO monitoring_logs (qrId, geotagId, projectId, latitude, longitude, timestamp, `condition`, details, photoPath, deviceId) VALUES (?,?,?,?,?,?,?,?,?,?)")
        ->execute([$serverId, $geotagId, $g['projectId'], $g['latitude'], $g['longitude'], $timestamp, $g['condition'], $g['details'] ?? '', $g['photoPath'] ?? '', $deviceId]);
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
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'DB Error']);
    exit();
}

// --- 4. ROUTING ---
$method = $_SERVER['REQUEST_METHOD'];
$path = isset($_GET['path']) ? trim($_GET['path'], '/') : '';

if ($path !== '' && $path !== 'status' && !isAuthorized()) {
    http_response_code(401);
    die(json_encode(['success' => false, 'message' => 'Unauthorized']));
}

switch ($path) {
    case '':
    case 'status':
        echo json_encode(['status' => 'online', 'version' => '1.1', 'time' => date('Y-m-d H:i:s'), 'Sinkronisasi Berhasil']);
        break;

    case 'meta':
        // CUKUP RETURN VARIABLE $metadata YANG SUDAH DI-INCLUDE DI ATAS
        if ($method === 'GET') {
            echo json_encode(['success' => true, 'data' => $metadata]);
        }
        break;

    case 'projects':
        if ($method === 'GET') {
            $stmt = $conn->query("SELECT * FROM projects ORDER BY projectId DESC");
            echo json_encode(['success' => true, 'data' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
        } elseif ($method === 'POST') {
            $data = json_decode(file_get_contents('php://input'), true);
            $sql = "INSERT INTO projects (projectId, activityName, locationName, officers, status) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE activityName=VALUES(activityName), locationName=VALUES(locationName), officers=VALUES(officers), status=VALUES(status)";
            $conn->prepare($sql)->execute([$data['projectId'], $data['activityName'], $data['locationName'], $data['officers'], $data['status'] ?? 'Active']);
            echo json_encode(['success' => true, 'message' => 'Project synced']);
        }
        break;

    case 'geotags':
        if ($method === 'GET') {
            $sql = isset($_GET['projectId']) ? "SELECT * FROM geotags WHERE projectId = ? ORDER BY id DESC" : "SELECT * FROM geotags ORDER BY id DESC";
            $stmt = $conn->prepare($sql);
            isset($_GET['projectId']) ? $stmt->execute([$_GET['projectId']]) : $stmt->execute();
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

    case 'qr':
        // Cek QR sebelum form diisi (dipakai aplikasi saat online): valid? kosong atau sudah terisi?
        if ($method === 'GET') {
            $r = qr_resolve($conn, $_GET['id'] ?? 0, $_GET['projectId'] ?? 0, $_GET['t'] ?? '');
            if (!$r['ok']) {
                http_response_code($r['http']);
                echo json_encode(['success' => false, 'code' => $r['code'], 'message' => $r['message']]);
                break;
            }
            $out = ['success' => true, 'state' => $r['state'], 'projectId' => $r['projectId'], 'geotagId' => $r['geotagId']];
            if ($r['state'] === 'used') {
                $gs = $conn->prepare("SELECT itemType, locationName, `condition`, timestamp FROM geotags WHERE id = ?");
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
                $out['monitoringCount'] = (int) $m['total'];
                $out['lastMonitoredAt'] = $m['last_at'];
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
            if (getimagesize($file['tmp_name'])) {
                if (compressAndResizeImage($file['tmp_name'], $targetPath, 75, 1000)) {
                    echo json_encode(['success' => true, 'path' => $targetPath, 'url' => 'https://seedloc.my.id/api/' . $targetPath]);
                } else {
                    if (move_uploaded_file($file['tmp_name'], $targetPath))
                        echo json_encode(['success' => true, 'path' => $targetPath]);
                    else {
                        http_response_code(500);
                        echo json_encode(['success' => false]);
                    }
                }
            } else {
                http_response_code(400);
                echo json_encode(['success' => false]);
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

    default:
        http_response_code(404);
        echo json_encode(['error' => 'Not Found']);
        break;
}
?>