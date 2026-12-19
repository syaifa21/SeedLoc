<?php
// api/qr_helper.php
// Logika bersama untuk QR Blanko / Pemantauan (dipakai API dan Dashboard Admin).
//
// PENTING: Ganti QR_SECRET dengan nilai rahasia milik Anda sendiri SEBELUM mencetak QR.
// Jika nilai ini diganti setelah QR dicetak, QR lama (yang punya token) tidak lagi valid.

if (!defined('QR_SECRET')) {
    define('QR_SECRET', '9f3c1a7be2d84f60a5c93e17b8d2f4a6c0e1b7395d8a2f46e3b9c71a0d5e8f24');
}

/**
 * Token pendek (12 hex) yang mengikat id QR ke Group Project (atau fallback projectId untuk kompatibilitas lama).
 * QR bersifat global di dalam Group Project: bebas dipakai di lokasi mana pun & project mana pun dalam grup tersebut.
 */
function qr_token($qrId, $projectId = 0, $groupId = 0)
{
    if ((int) $groupId > 0) {
        return substr(hash_hmac('sha256', 'G:' . ((int) $qrId) . ':' . ((int) $groupId), QR_SECRET), 0, 12);
    }
    return substr(hash_hmac('sha256', ((int) $qrId) . ':' . ((int) $projectId), QR_SECRET), 0, 12);
}

function qr_verify_token($qrId, $projectId, $token, $groupId = 0)
{
    if (!is_string($token) || $token === '') {
        return false;
    }
    // 1. Cek token berbasis Group Project (mode global grup)
    if ((int) $groupId > 0 && hash_equals(qr_token($qrId, 0, $groupId), $token)) {
        return true;
    }
    // 2. Kompatibilitas dengan QR cetakan lama (berbasis projectId atau projectId=0)
    if (hash_equals(qr_token($qrId, $projectId, 0), $token)) {
        return true;
    }
    if (hash_equals(qr_token($qrId, 0, 0), $token)) {
        return true;
    }
    return false;
}

/**
 * Menghasilkan kode pendek 3-4 huruf dari nama Group Project (misal "Penanaman Jabar" -> "PJB", "Rehabilitasi DAS" -> "RDS")
 * agar mudah dilacak dan tidak tertukar antar Group Project.
 */
function qr_group_code($groupName, $groupId = 0, $projectId = 0)
{
    $grp = trim((string) $groupName);
    if ($grp === '' || $grp === '-' || strcasecmp($grp, 'Unassigned') === 0 || strcasecmp($grp, 'Tanpa Grup') === 0) {
        if ((int) $groupId > 0) {
            return 'GRP' . (int) $groupId;
        }
        return 'PRJ' . ((int) $projectId > 0 ? (int) $projectId : '');
    }
    $clean = strtoupper(preg_replace('/[^A-Za-z0-9\s]/', ' ', $grp));
    $words = array_values(array_filter(preg_split('/\s+/', $clean)));
    if (count($words) >= 3) {
        return substr($words[0], 0, 1) . substr($words[1], 0, 1) . substr($words[2], 0, 1);
    }
    if (count($words) === 2) {
        $w1 = $words[0];
        $w2 = $words[1];
        if (strlen($w2) <= 2 && ctype_alnum($w2)) {
            return substr($w1, 0, 2) . $w2;
        }
        return substr($w1, 0, 1) . substr($w2, 0, 2);
    }
    $single = $words[0] ?? 'GRP';
    $consonants = preg_replace('/[AEIOU]/', '', substr($single, 1));
    $code = substr($single, 0, 1) . $consonants;
    if (strlen($code) < 3) {
        $code = substr($single, 0, 3);
    }
    return strtoupper(substr($code, 0, 4));
}

/** Alias kompatibilitas */
function qr_location_code($name, $projectId = 0)
{
    return qr_group_code($name, 0, $projectId);
}

/**
 * Menghasilkan kode tracking lengkap per Group Project (contoh: "PJB-00125").
 */
function qr_tracking_code($qrId, $groupName, $projectId = 0, $groupId = 0)
{
    $prefix = qr_group_code($groupName, $groupId, $projectId);
    return $prefix . '-' . str_pad((string) ((int) $qrId), 5, '0', STR_PAD_LEFT);
}

function qr_fail($code, $message, $http = 409)
{
    return ['ok' => false, 'code' => $code, 'message' => $message, 'http' => $http];
}

/**
 * Membuat tabel yang dibutuhkan jika belum ada (aman dipanggil berulang).
 *  - project_groups  : daftar Group Project
 *  - qr_blanks       : daftar QR (unused -> used) beserta tautan ke groupId, projectId & geotag-nya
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
        $pdo->exec("CREATE TABLE IF NOT EXISTS `project_groups` (
            `id` int(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
            `name` varchar(255) NOT NULL,
            `description` text DEFAULT NULL,
            `created_at` timestamp DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $stPCol = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'projects' AND COLUMN_NAME = 'groupId'");
        $stPCol->execute();
        if ((int) $stPCol->fetchColumn() === 0) {
            $pdo->exec("ALTER TABLE `projects` ADD COLUMN `groupId` int(11) DEFAULT NULL");
        }
    } catch (Exception $e) {
    }

    try {
        $pdo->query("SELECT 1 FROM qr_settings LIMIT 1");
        // Pastikan kolom groupId ada di qr_blanks untuk penguncian per Group Project
        $stGCol = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'qr_blanks' AND COLUMN_NAME = 'groupId'");
        $stGCol->execute();
        if ((int) $stGCol->fetchColumn() === 0) {
            $pdo->exec("ALTER TABLE `qr_blanks` ADD COLUMN `groupId` int(11) DEFAULT NULL AFTER `projectId`");
            $pdo->exec("ALTER TABLE `qr_blanks` ADD KEY `idx_qr_group` (`groupId`)");
            // Backfill groupId dari projects untuk QR yang sudah ada
            $pdo->exec("UPDATE `qr_blanks` q JOIN `projects` p ON p.projectId = q.projectId SET q.groupId = p.groupId WHERE q.groupId IS NULL AND p.groupId IS NOT NULL");
        }
        // Pastikan kolom locationName ada di qr_blanks
        $stLCol = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'qr_blanks' AND COLUMN_NAME = 'locationName'");
        $stLCol->execute();
        if ((int) $stLCol->fetchColumn() === 0) {
            $pdo->exec("ALTER TABLE `qr_blanks` ADD COLUMN `locationName` varchar(150) NOT NULL DEFAULT '' AFTER `groupId`");
        }
        // Pastikan projectId memiliki DEFAULT 0 agar QR Blanko bisa dibuat global per Group Project tanpa wajib punya projectId dulu
        try {
            $pdo->exec("ALTER TABLE `qr_blanks` MODIFY COLUMN `projectId` int(11) NOT NULL DEFAULT 0");
        } catch (Exception $e) {}
        $done = true;
        return;
    } catch (Exception $e) {
        // tabel belum ada -> buat di bawah
    }

    $pdo->exec("CREATE TABLE IF NOT EXISTS `qr_blanks` (
        `id` int(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
        `projectId` int(11) NOT NULL DEFAULT 0,
        `groupId` int(11) DEFAULT NULL,
        `locationName` varchar(150) NOT NULL DEFAULT '',
        `status` varchar(10) NOT NULL DEFAULT 'unused',
        `geotagId` int(11) DEFAULT NULL,
        `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
        `used_at` datetime DEFAULT NULL,
        `used_by` varchar(255) DEFAULT NULL,
        KEY `idx_qr_project` (`projectId`),
        KEY `idx_qr_group` (`groupId`),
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
function qr_resolve(PDO $pdo, $qrId, $projectId, $token, $groupId = 0)
{
    qr_ensure_schema($pdo);
    $qrId = (int) $qrId;
    $projectId = (int) $projectId;
    $reqGroupId = (int) $groupId;
    if ($qrId <= 0) {
        return qr_fail('QR_INVALID', 'Data QR tidak lengkap.', 400);
    }

    // Cari groupId dari projectId aktif petugas (jika ada)
    if ($reqGroupId <= 0 && $projectId > 0) {
        $pSt = $pdo->prepare("SELECT groupId FROM projects WHERE projectId = ?");
        $pSt->execute([$projectId]);
        $reqGroupId = (int) $pSt->fetchColumn();
    }

    // --- QR legacy: serverId = geotags.id, tanpa token ---
    if ($qrId <= qr_legacy_cutoff($pdo)) {
        $st = $pdo->prepare("SELECT g.id, g.projectId, g.itemType, p.groupId, COALESCE(pg.name, '') AS groupName, COALESCE(NULLIF(g.locationName, ''), p.locationName, '') AS locationName FROM geotags g LEFT JOIN projects p ON p.projectId = g.projectId LEFT JOIN project_groups pg ON pg.id = p.groupId WHERE g.id = ?");
        $st->execute([$qrId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return qr_fail('QR_NOT_FOUND', 'QR tidak dikenali oleh server.', 404);
        }
        $legacyGid = isset($row['groupId']) ? (int) $row['groupId'] : 0;
        if ($legacyGid > 0 && $reqGroupId > 0 && $legacyGid !== $reqGroupId) {
            return qr_fail('QR_GROUP_MISMATCH', "QR ini milik Group Project '" . ($row['groupName'] ?: "#$legacyGid") . "' dan tidak bisa dipakai pada grup lain.");
        }
        return [
            'ok' => true, 'legacy' => true, 'projectId' => $projectId > 0 ? $projectId : (int) $row['projectId'], 'geotagId' => $qrId,
            'groupId' => $legacyGid,
            'groupName' => (string) ($row['groupName'] ?? ''),
            'locationName' => (string) ($row['locationName'] ?? ''),
            'state' => ($row['itemType'] === 'BLANKO') ? 'unused' : 'used',
        ];
    }

    // --- QR baru: qr_blanks + token HMAC (Global di dalam Group Project, bebas lokasi & bebas project dalam grup yang sama) ---
    $st = $pdo->prepare("SELECT q.*, COALESCE(NULLIF(q.groupId, 0), p.groupId, 0) AS resolvedGroupId, COALESCE(pg.name, '') AS resolvedGroupName, COALESCE(NULLIF(g.locationName, ''), NULLIF(q.locationName, ''), p.locationName, '') AS resolvedLocation FROM qr_blanks q LEFT JOIN geotags g ON g.id = q.geotagId LEFT JOIN projects p ON p.projectId = q.projectId LEFT JOIN project_groups pg ON pg.id = COALESCE(NULLIF(q.groupId, 0), p.groupId) WHERE q.id = ?");
    $st->execute([$qrId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return qr_fail('QR_NOT_FOUND', 'QR tidak dikenali oleh server.', 404);
    }

    $qrPid = (int) $row['projectId'];
    $qrGid = (int) ($row['resolvedGroupId'] ?? 0);

    // Validasi penguncian Group Project:
    // Selama berada di Group Project yang sama, QR bebas dipakai di lokasi mana pun & project mana pun.
    if ($qrGid > 0 && $reqGroupId > 0 && $qrGid !== $reqGroupId) {
        $gLabel = !empty($row['resolvedGroupName']) ? "Group Project '" . $row['resolvedGroupName'] . "'" : "Group Project #$qrGid";
        return qr_fail('QR_GROUP_MISMATCH', "QR ini terikat pada $gLabel dan tidak bisa dipakai di Group Project lain.");
    }

    if (
        !qr_verify_token($qrId, $qrPid, $token, $qrGid) &&
        !qr_verify_token($qrId, $projectId, $token, $qrGid)
    ) {
        return qr_fail('QR_BAD_TOKEN', 'QR tidak valid (tanda tangan salah). Cetak ulang QR dari dashboard.', 403);
    }
    return [
        'ok' => true, 'legacy' => false,
        'projectId' => $projectId > 0 ? $projectId : $qrPid,
        'groupId' => $qrGid,
        'groupName' => (string) ($row['resolvedGroupName'] ?? ''),
        'locationName' => (string) ($row['resolvedLocation'] ?? ''),
        'geotagId' => $row['geotagId'] !== null ? (int) $row['geotagId'] : null,
        'state' => ($row['status'] === 'unused') ? 'unused' : 'used',
    ];
}

/**
 * Pastikan setiap geotag punya QR (untuk mencetak QR bibit yang sudah ada / dipantau khusus).
 * Mengembalikan daftar [id => qrId, projectId, groupId, groupName, locationName, legacy].
 */
function qr_ensure_for_geotags(PDO $pdo, array $geotagIds)
{
    qr_ensure_schema($pdo);
    $cutoff = qr_legacy_cutoff($pdo);
    $out = [];
    $geotagIds = array_values(array_unique(array_map('intval', $geotagIds)));
    foreach (array_chunk($geotagIds, 1000) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        $st = $pdo->prepare("SELECT g.id, g.projectId, p.groupId, COALESCE(pg.name, '') AS groupName, COALESCE(p.activityName, '') AS activityName, COALESCE(NULLIF(g.locationName, ''), p.locationName, '') AS locationName, g.itemType FROM geotags g LEFT JOIN projects p ON p.projectId = g.projectId LEFT JOIN project_groups pg ON pg.id = p.groupId WHERE g.id IN ($ph)");
        $st->execute($chunk);
        $geos = $st->fetchAll(PDO::FETCH_ASSOC);

        $st = $pdo->prepare("SELECT id, geotagId, groupId FROM qr_blanks WHERE geotagId IN ($ph)");
        $st->execute($chunk);
        $existing = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $q) {
            $existing[(int) $q['geotagId']] = [
                'id' => (int) $q['id'],
                'groupId' => (int) ($q['groupId'] ?? 0),
            ];
        }

        $insert = $pdo->prepare("INSERT INTO qr_blanks (projectId, groupId, locationName, status, geotagId, used_at) VALUES (?, ?, ?, 'used', ?, NOW())");
        foreach ($geos as $g) {
            $gid = (int) $g['id'];
            $pid = (int) $g['projectId'];
            $grpId = !empty($g['groupId']) ? (int) $g['groupId'] : null;
            $grpName = (string) ($g['groupName'] ?? '');
            $actName = (string) ($g['activityName'] ?? '');
            $loc = (string) ($g['locationName'] ?? '');
            $itemType = (string) ($g['itemType'] ?? '');
            if ($gid <= $cutoff) {
                // Bibit lama: QR lama (serverId = geotags.id) tetap berlaku, tanpa token.
                $out[] = ['qrId' => $gid, 'projectId' => $pid, 'groupId' => (int) $grpId, 'groupName' => $grpName, 'activityName' => $actName, 'locationName' => $loc, 'itemType' => $itemType, 'legacy' => true];
            } elseif (isset($existing[$gid])) {
                $out[] = ['qrId' => $existing[$gid]['id'], 'projectId' => $pid, 'groupId' => (int) ($existing[$gid]['groupId'] ?: $grpId), 'groupName' => $grpName, 'activityName' => $actName, 'locationName' => $loc, 'itemType' => $itemType, 'legacy' => false];
            } else {
                $insert->execute([$pid, $grpId, $loc, $gid]);
                $out[] = ['qrId' => (int) $pdo->lastInsertId(), 'projectId' => $pid, 'groupId' => (int) $grpId, 'groupName' => $grpName, 'activityName' => $actName, 'locationName' => $loc, 'itemType' => $itemType, 'legacy' => false];
            }
        }
    }
    return $out;
}

/**
 * Menambahkan kolom ukuran (tinggi, diameter) & nama petugas ke geotags dan monitoring_logs.
 * Aman dipanggil berulang (cek information_schema dulu).
 */
function qr_ensure_measure_columns(PDO $pdo)
{
    static $done = false;
    if ($done) {
        return;
    }
    qr_ensure_schema($pdo);
    $cols = [
        'heightCm'    => 'double DEFAULT NULL',
        'diameterCm'  => 'double DEFAULT NULL',
        'officerName' => "varchar(100) NOT NULL DEFAULT ''",
    ];
    foreach (['geotags', 'monitoring_logs'] as $table) {
        foreach ($cols as $col => $def) {
            $st = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
            $st->execute([$table, $col]);
            if ((int) $st->fetchColumn() === 0) {
                $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$col` $def");
            }
        }
    }
    $done = true;
}

