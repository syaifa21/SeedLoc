<?php
// api/qr_helper.php
// Logika bersama untuk QR Blanko / Pemantauan (dipakai API dan Dashboard Admin).
//
// PENTING: Ganti QR_SECRET dengan nilai rahasia milik Anda sendiri SEBELUM mencetak QR.
// Jika nilai ini diganti setelah QR dicetak, QR lama (yang punya token) tidak lagi valid.

if (!defined('QR_SECRET')) {
    define('QR_SECRET', '9f3c1a7be2d84f60a5c93e17b8d2f4a6c0e1b7395d8a2f46e3b9c71a0d5e8f24');
}

/** Token pendek (12 hex) yang mengikat id QR + projectId, supaya QR tidak bisa dipalsukan. */
function qr_token($qrId, $projectId)
{
    return substr(hash_hmac('sha256', ((int) $qrId) . ':' . ((int) $projectId), QR_SECRET), 0, 12);
}

function qr_verify_token($qrId, $projectId, $token)
{
    return is_string($token) && $token !== '' && hash_equals(qr_token($qrId, $projectId), $token);
}

function qr_fail($code, $message, $http = 409)
{
    return ['ok' => false, 'code' => $code, 'message' => $message, 'http' => $http];
}

/**
 * Membuat tabel yang dibutuhkan jika belum ada (aman dipanggil berulang).
 *  - qr_blanks       : daftar QR (unused -> used) beserta tautan ke geotag-nya
 *  - monitoring_logs : riwayat pemantauan berulang per bibit
 *  - export_log      : checkpoint download dashboard (sampai ID berapa sudah diunduh)
 *  - qr_settings     : pengaturan internal (batas QR lama/legacy)
 */
function qr_ensure_schema(PDO $pdo)
{
    static $done = false;
    if ($done) {
        return;
    }
    try {
        $pdo->query("SELECT 1 FROM qr_settings LIMIT 1");
        $done = true;
        return;
    } catch (Exception $e) {
        // tabel belum ada -> buat di bawah
    }

    $pdo->exec("CREATE TABLE IF NOT EXISTS `qr_blanks` (
        `id` int(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
        `projectId` int(11) NOT NULL,
        `status` varchar(10) NOT NULL DEFAULT 'unused',
        `geotagId` int(11) DEFAULT NULL,
        `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
        `used_at` datetime DEFAULT NULL,
        `used_by` varchar(255) DEFAULT NULL,
        KEY `idx_qr_project` (`projectId`),
        KEY `idx_qr_geotag` (`geotagId`),
        KEY `idx_qr_status` (`status`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS `monitoring_logs` (
        `id` int(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
        `qrId` int(11) NOT NULL,
        `geotagId` int(11) NOT NULL,
        `projectId` int(11) NOT NULL,
        `latitude` double DEFAULT NULL,
        `longitude` double DEFAULT NULL,
        `timestamp` varchar(50) NOT NULL,
        `condition` varchar(50) DEFAULT NULL,
        `details` text,
        `photoPath` varchar(500) DEFAULT '',
        `deviceId` varchar(255) NOT NULL DEFAULT '',
        `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY `uq_monitor_once` (`qrId`, `deviceId`, `timestamp`),
        KEY `idx_mon_geotag` (`geotagId`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS `export_log` (
        `id` int(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
        `scope` varchar(20) NOT NULL,
        `type` varchar(20) NOT NULL,
        `mode` varchar(12) NOT NULL DEFAULT 'full',
        `since_id` int(11) NOT NULL DEFAULT 0,
        `last_id` int(11) NOT NULL DEFAULT 0,
        `row_count` int(11) NOT NULL DEFAULT 0,
        `admin` varchar(100) DEFAULT NULL,
        `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
        KEY `idx_export_scope` (`scope`, `type`, `id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS `qr_settings` (
        `k` varchar(50) NOT NULL PRIMARY KEY,
        `v` varchar(255) NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // QR lama (sebelum fitur ini) memakai geotags.id sebagai serverId. Semua id <= cutoff
    // diperlakukan sebagai QR legacy, sedangkan QR baru dimulai dari cutoff + 1.
    $ins = $pdo->prepare("INSERT IGNORE INTO qr_settings (k, v) SELECT 'legacy_cutoff', COALESCE(MAX(id), 0) FROM geotags");
    $ins->execute();
    if ($ins->rowCount() === 1) {
        $cutoff = (int) $pdo->query("SELECT v FROM qr_settings WHERE k='legacy_cutoff'")->fetchColumn();
        $pdo->exec("ALTER TABLE `qr_blanks` AUTO_INCREMENT = " . ($cutoff + 1));
    }
    $done = true;
}

function qr_legacy_cutoff(PDO $pdo)
{
    static $cutoff = null;
    if ($cutoff === null) {
        qr_ensure_schema($pdo);
        $cutoff = (int) $pdo->query("SELECT v FROM qr_settings WHERE k='legacy_cutoff'")->fetchColumn();
    }
    return $cutoff;
}

/**
 * Memvalidasi isi QR dan menentukan statusnya.
 * Sukses : ['ok'=>true, 'legacy'=>bool, 'state'=>'unused'|'used', 'geotagId'=>int|null, 'projectId'=>int]
 * Gagal  : ['ok'=>false, 'code'=>..., 'message'=>..., 'http'=>...]
 */
function qr_resolve(PDO $pdo, $qrId, $projectId, $token)
{
    qr_ensure_schema($pdo);
    $qrId = (int) $qrId;
    $projectId = (int) $projectId;
    if ($qrId <= 0 || $projectId <= 0) {
        return qr_fail('QR_INVALID', 'Data QR tidak lengkap.', 400);
    }

    // --- QR legacy: serverId = geotags.id, tanpa token ---
    if ($qrId <= qr_legacy_cutoff($pdo)) {
        $st = $pdo->prepare("SELECT id, projectId, itemType FROM geotags WHERE id = ?");
        $st->execute([$qrId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return qr_fail('QR_NOT_FOUND', 'QR tidak dikenali oleh server.', 404);
        }
        if ((int) $row['projectId'] !== $projectId) {
            return qr_fail('QR_PROJECT_MISMATCH', 'Project pada QR tidak sesuai dengan data di server.');
        }
        return [
            'ok' => true, 'legacy' => true, 'projectId' => $projectId, 'geotagId' => $qrId,
            'state' => ($row['itemType'] === 'BLANKO') ? 'unused' : 'used',
        ];
    }

    // --- QR baru: qr_blanks + token HMAC ---
    $st = $pdo->prepare("SELECT * FROM qr_blanks WHERE id = ?");
    $st->execute([$qrId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return qr_fail('QR_NOT_FOUND', 'QR tidak dikenali oleh server.', 404);
    }
    if ((int) $row['projectId'] !== $projectId) {
        return qr_fail('QR_PROJECT_MISMATCH', 'Project pada QR tidak sesuai dengan data di server.');
    }
    if (!qr_verify_token($qrId, $projectId, $token)) {
        return qr_fail('QR_BAD_TOKEN', 'QR tidak valid (tanda tangan salah). Cetak ulang QR dari dashboard.', 403);
    }
    return [
        'ok' => true, 'legacy' => false, 'projectId' => $projectId,
        'geotagId' => $row['geotagId'] !== null ? (int) $row['geotagId'] : null,
        'state' => ($row['status'] === 'unused') ? 'unused' : 'used',
    ];
}

/**
 * Pastikan setiap geotag punya QR (untuk mencetak QR bibit yang sudah ada / dipantau khusus).
 * Mengembalikan daftar [id => qrId, projectId, legacy].
 */
function qr_ensure_for_geotags(PDO $pdo, array $geotagIds)
{
    qr_ensure_schema($pdo);
    $cutoff = qr_legacy_cutoff($pdo);
    $out = [];
    $geotagIds = array_values(array_unique(array_map('intval', $geotagIds)));
    foreach (array_chunk($geotagIds, 1000) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        $st = $pdo->prepare("SELECT id, projectId FROM geotags WHERE id IN ($ph)");
        $st->execute($chunk);
        $geos = $st->fetchAll(PDO::FETCH_ASSOC);

        $st = $pdo->prepare("SELECT id, geotagId FROM qr_blanks WHERE geotagId IN ($ph)");
        $st->execute($chunk);
        $existing = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $q) {
            $existing[(int) $q['geotagId']] = (int) $q['id'];
        }

        $insert = $pdo->prepare("INSERT INTO qr_blanks (projectId, status, geotagId, used_at) VALUES (?, 'used', ?, NOW())");
        foreach ($geos as $g) {
            $gid = (int) $g['id'];
            $pid = (int) $g['projectId'];
            if ($gid <= $cutoff) {
                // Bibit lama: QR lama (serverId = geotags.id) tetap berlaku, tanpa token.
                $out[] = ['qrId' => $gid, 'projectId' => $pid, 'legacy' => true];
            } elseif (isset($existing[$gid])) {
                $out[] = ['qrId' => $existing[$gid], 'projectId' => $pid, 'legacy' => false];
            } else {
                $insert->execute([$pid, $gid]);
                $out[] = ['qrId' => (int) $pdo->lastInsertId(), 'projectId' => $pid, 'legacy' => false];
            }
        }
    }
    return $out;
}
