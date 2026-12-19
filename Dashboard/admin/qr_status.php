<?php
// qr_status.php - Status QR Blanko & Riwayat Pemantauan Plot Ukur Permanen (PUP)
require_once 'config.php';
require_once 'functions.php';
require_auth();

if (!function_exists('qr_ensure_schema')) {
    die("File api/qr_helper.php tidak ditemukan. Pastikan folder api ikut ter-upload.");
}
qr_ensure_schema($pdo);
qr_ensure_measure_columns($pdo);

// Self-healing migrasi kolom qr_blanks & project_groups (mencegah HTTP 500 jika api/qr_helper.php di server belum ter-update)
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS `project_groups` (
        `id` int(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
        `name` varchar(255) NOT NULL,
        `description` text DEFAULT NULL,
        `created_at` timestamp DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    if ($pdo->query("SHOW COLUMNS FROM `projects` LIKE 'groupId'")->rowCount() === 0) {
        $pdo->exec("ALTER TABLE `projects` ADD COLUMN `groupId` int(11) DEFAULT NULL");
    }
    if ($pdo->query("SHOW COLUMNS FROM `qr_blanks` LIKE 'groupId'")->rowCount() === 0) {
        $pdo->exec("ALTER TABLE `qr_blanks` ADD COLUMN `groupId` int(11) DEFAULT NULL AFTER `projectId`");
        $pdo->exec("UPDATE `qr_blanks` q JOIN `projects` p ON p.projectId = q.projectId SET q.groupId = p.groupId WHERE q.groupId IS NULL AND p.groupId IS NOT NULL");
    }
    if ($pdo->query("SHOW COLUMNS FROM `qr_blanks` LIKE 'locationName'")->rowCount() === 0) {
        $pdo->exec("ALTER TABLE `qr_blanks` ADD COLUMN `locationName` varchar(150) NOT NULL DEFAULT '' AFTER `groupId`");
    }
    $pdo->exec("ALTER TABLE `qr_blanks` MODIFY COLUMN `projectId` int(11) NOT NULL DEFAULT 0");
} catch (Throwable $e) {}

if (!function_exists('qr_group_code')) {
    function qr_group_code($groupName, $groupId = 0, $projectId = 0) {
        $grp = trim((string)$groupName);
        if ($grp === '' || $grp === '-' || strcasecmp($grp, 'Unassigned') === 0 || strcasecmp($grp, 'Tanpa Grup') === 0) {
            if ((int)$groupId > 0) return 'GRP' . (int)$groupId;
            return 'PRJ' . ((int)$projectId > 0 ? (int)$projectId : '');
        }
        $clean = strtoupper(preg_replace('/[^A-Za-z0-9\s]/', ' ', $grp));
        $words = array_values(array_filter(preg_split('/\s+/', $clean)));
        if (count($words) >= 3) return substr($words[0], 0, 1) . substr($words[1], 0, 1) . substr($words[2], 0, 1);
        if (count($words) === 2) {
            $w1 = $words[0]; $w2 = $words[1];
            if (strlen($w2) <= 2 && ctype_alnum($w2)) return substr($w1, 0, 2) . $w2;
            return substr($w1, 0, 1) . substr($w2, 0, 2);
        }
        $single = $words[0] ?? 'GRP';
        $consonants = preg_replace('/[AEIOU]/', '', substr($single, 1));
        $code = substr($single, 0, 1) . $consonants;
        if (strlen($code) < 3) $code = substr($single, 0, 3);
        return strtoupper(substr($code, 0, 4));
    }
}
if (!function_exists('qr_tracking_code')) {
    function qr_tracking_code($qrId, $groupName, $projectId = 0, $groupId = 0) {
        return qr_group_code($groupName, $groupId, $projectId) . '-' . str_pad((string)((int)$qrId), 5, '0', STR_PAD_LEFT);
    }
}

// --- 1A. POST: Generate / Mass Create QR Blanko Baru (Single Group & Multi-Group Batch) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'generate_blanko') {
    try {
        $createMode = $_POST['create_mode'] ?? 'single';
        $autoPrint  = !empty($_POST['auto_print']);
        $defaultLoc = trim((string)($_POST['default_location'] ?? ''));

        // Mode Mass Create Multi-Group (Sekaligus banyak Group Project dalam 1 klik)
        if ($createMode === 'multi' && isset($_POST['multi_counts']) && is_array($_POST['multi_counts'])) {
            $checkedGroups = isset($_POST['multi_groups']) && is_array($_POST['multi_groups'])
                ? array_map('intval', $_POST['multi_groups'])
                : array_map('intval', array_keys($_POST['multi_counts']));
            $stmt = $pdo->prepare("INSERT INTO qr_blanks (projectId, groupId, locationName, status) VALUES (0, ?, ?, 'unused')");
            $pdo->beginTransaction();
            $generatedIds = [];
            $groupSummary = [];
            $lastGroupId  = 0;

            foreach ($_POST['multi_counts'] as $gidKey => $cntVal) {
                $gid = (int)$gidKey;
                $cnt = (int)$cntVal;
                if (!in_array($gid, $checkedGroups, true)) continue;
                if ($gid <= 0 || $cnt <= 0) continue;
                if ($cnt > 25000) $cnt = 25000;
                for ($i = 0; $i < $cnt; $i++) {
                    $stmt->execute([$gid, $defaultLoc]);
                    $generatedIds[] = (int)$pdo->lastInsertId();
                }
                $lastGroupId = $gid;
                $groupSummary[] = "Grup #$gid ($cnt QR)";
            }
            $pdo->commit();

            $totalCreated = count($generatedIds);
            if ($totalCreated > 0) {
                $_SESSION['swal_success'] = "Mass Create berhasil! Total $totalCreated QR Blanko 4×4 cm dibuat (" . implode(', ', $groupSummary) . ").";
                if ($autoPrint) {
                    echo "<!DOCTYPE html><html><head><meta charset='UTF-8'><title>Menyiapkan Cetak Massal QR 4x4 cm...</title></head><body style='font-family:sans-serif;text-align:center;padding-top:80px;'>";
                    echo "<h3>Menyiapkan $totalCreated Label QR 4&times;4 cm (" . htmlspecialchars(implode(', ', $groupSummary)) . ")...</h3>";
                    echo "<form id='autoPrintForm' method='POST' action='print_qr.php'>";
                    echo "<input type='hidden' name='qr_ids_json' value='" . htmlspecialchars(json_encode($generatedIds)) . "'>";
                    echo "<input type='hidden' name='qr_projectId' value='0'>";
                    if (count($groupSummary) === 1 && $lastGroupId > 0) {
                        echo "<input type='hidden' name='qr_groupId' value='$lastGroupId'>";
                    }
                    echo "</form><script>document.getElementById('autoPrintForm').submit();</script></body></html>";
                    exit;
                }
                header("Location: qr_status.php");
                exit;
            } else {
                $_SESSION['swal_error'] = "Masukkan jumlah QR minimal pada salah satu Group Project.";
            }
        } else {
            // Mode Single Group Project
            $groupId = isset($_POST['groupId']) && $_POST['groupId'] !== '' ? (int)$_POST['groupId'] : null;
            $projectId = (int)($_POST['projectId'] ?? 0);
            $count = (int)($_POST['blanko_count'] ?? 0);

            if ($projectId > 0 && ($groupId === null || $groupId <= 0)) {
                $gSt = $pdo->prepare("SELECT groupId FROM projects WHERE projectId = ?");
                $gSt->execute([$projectId]);
                $fetchedGid = $gSt->fetchColumn();
                if ($fetchedGid) $groupId = (int)$fetchedGid;
            }

            $storedProjectId = ($groupId !== null && $groupId > 0) ? 0 : $projectId;

            if ($count > 0 && (($groupId !== null && $groupId > 0) || $projectId > 0)) {
                if ($count > 25000) $count = 25000;
                $stmt = $pdo->prepare("INSERT INTO qr_blanks (projectId, groupId, locationName, status) VALUES (?, ?, ?, 'unused')");
                $pdo->beginTransaction();
                $generatedIds = [];
                for ($i = 0; $i < $count; $i++) {
                    $stmt->execute([$storedProjectId, $groupId, $defaultLoc]);
                    $generatedIds[] = (int)$pdo->lastInsertId();
                }
                $pdo->commit();

                $grpName = '';
                if ($groupId) {
                    $gnSt = $pdo->prepare("SELECT name FROM project_groups WHERE id = ?");
                    $gnSt->execute([$groupId]);
                    $grpName = trim((string)$gnSt->fetchColumn());
                }
                $grpLabel = $grpName !== '' ? "Group Project '$grpName' (Global Semua Lokasi)" : ($groupId ? "Group Project #$groupId" : "Project #$projectId");
                $_SESSION['swal_success'] = "Berhasil membuat $count QR Blanko 4×4 cm untuk $grpLabel!";
                if ($autoPrint && !empty($generatedIds)) {
                    echo "<!DOCTYPE html><html><head><meta charset='UTF-8'><title>Menyiapkan Cetak QR 4x4 cm...</title></head><body style='font-family:sans-serif;text-align:center;padding-top:80px;'>";
                    echo "<h3>Menyiapkan $count Label QR 4&times;4 cm untuk " . htmlspecialchars($grpLabel) . "...</h3>";
                    echo "<form id='autoPrintForm' method='POST' action='print_qr.php'>";
                    echo "<input type='hidden' name='qr_ids_json' value='" . htmlspecialchars(json_encode($generatedIds)) . "'>";
                    echo "<input type='hidden' name='qr_projectId' value='$storedProjectId'>";
                    if ($groupId) echo "<input type='hidden' name='qr_groupId' value='$groupId'>";
                    echo "</form><script>document.getElementById('autoPrintForm').submit();</script></body></html>";
                    exit;
                }
                $redir = "qr_status.php?" . ($groupId ? "groupId=" . $groupId : ($projectId > 0 ? "projectId=" . $projectId : ""));
                header("Location: " . $redir);
                exit;
            } else {
                $_SESSION['swal_error'] = "Pilih Group Project terlebih dahulu dan masukkan jumlah blanko (1 - 5000).";
            }
        }
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $_SESSION['swal_error'] = "Gagal membuat blanko: " . $e->getMessage();
    }
}

// --- 1B. POST: Mass Edit QR (Ubah Massal Group Project, Project ID, Lokasi, Jenis Pohon, Kondisi, atau Status Blanko) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'mass_edit_qr') {
    try {
        $rawIds = [];
        if (!empty($_POST['qr_ids_json'])) {
            $rawIds = json_decode($_POST['qr_ids_json'], true);
        } elseif (!empty($_POST['edit_qr_ids_json'])) {
            $rawIds = json_decode($_POST['edit_qr_ids_json'], true);
        } elseif (!empty($_POST['qr_ids']) && is_array($_POST['qr_ids'])) {
            $rawIds = $_POST['qr_ids'];
        } elseif (!empty($_POST['qr_blank_ids']) && is_array($_POST['qr_blank_ids'])) {
            $rawIds = $_POST['qr_blank_ids'];
        }
        $ids = is_array($rawIds) ? array_values(array_unique(array_filter(array_map('intval', $rawIds), function($v) { return $v > 0; }))) : [];

        if (empty($ids)) {
            $_SESSION['swal_error'] = "Pilih minimal 1 QR terlebih dahulu untuk di-edit.";
        } else {
            $newGroupId   = $_POST['edit_group_id'] ?? ($_POST['new_groupId'] ?? '__KEEP__');
            $newProjectId = $_POST['edit_project_id'] ?? ($_POST['new_projectId'] ?? '__KEEP__');

            // Resolusi mode lokasi dari form (edit_location_mode + edit_location) atau new_locationName
            $locMode = $_POST['edit_location_mode'] ?? null;
            if ($locMode !== null) {
                if ($locMode === 'set') {
                    $newLocation = trim((string)($_POST['edit_location'] ?? ''));
                } elseif ($locMode === 'clear') {
                    $newLocation = '__CLEAR__';
                } else {
                    $newLocation = '__KEEP__';
                }
            } else {
                $newLocation = $_POST['new_locationName'] ?? '__KEEP__';
                $customLoc   = trim((string)($_POST['custom_locationName'] ?? ''));
                if ($newLocation === '__CUSTOM__') {
                    $newLocation = $customLoc;
                }
            }

            $rawItemType  = $_POST['edit_item_type'] ?? ($_POST['new_itemType'] ?? '__KEEP__');
            $newItemType  = (trim((string)$rawItemType) === '') ? '__KEEP__' : trim((string)$rawItemType);
            $newCondition = $_POST['edit_condition'] ?? ($_POST['new_condition'] ?? '__KEEP__');
            $newStatus    = $_POST['edit_status'] ?? ($_POST['new_status'] ?? '__KEEP__');
            $deleteGeoOnReset = !empty($_POST['delete_geotag_on_reset']);

            $pdo->beginTransaction();

            // Ambil geotagId yang tertaut pada QR terpilih (chunked per 2000 agar aman untuk 13.000+ QR)
            $linkedGeoIds = [];
            foreach (array_chunk($ids, 2000) as $idChunk) {
                $phChunk = implode(',', array_fill(0, count($idChunk), '?'));
                $stGeo = $pdo->prepare("SELECT geotagId FROM qr_blanks WHERE id IN ($phChunk) AND geotagId IS NOT NULL AND geotagId > 0");
                $stGeo->execute($idChunk);
                foreach ($stGeo->fetchAll(PDO::FETCH_COLUMN) as $gidCol) {
                    $linkedGeoIds[] = (int)$gidCol;
                }
            }
            $linkedGeoIds = array_values(array_unique(array_filter($linkedGeoIds)));

            $qrSet = [];
            $qrParams = [];
            $geoSet = [];
            $geoParams = [];
            $changesDesc = [];

            if ($newGroupId !== '__KEEP__' && $newGroupId !== '') {
                $gidVal = (int)$newGroupId;
                $qrSet[] = "groupId = ?";
                $qrParams[] = $gidVal > 0 ? $gidVal : null;
                $changesDesc[] = "Group Project -> #" . $gidVal;
            }
            if ($newProjectId !== '__KEEP__' && $newProjectId !== '') {
                $pidVal = (int)$newProjectId;
                $qrSet[] = "projectId = ?";
                $qrParams[] = $pidVal;
                if ($pidVal > 0) {
                    $geoSet[] = "projectId = ?";
                    $geoParams[] = $pidVal;
                    $changesDesc[] = "Project -> #" . $pidVal;
                } else {
                    $changesDesc[] = "Project -> Global Grup (0)";
                }
            }
            if ($newLocation !== '__KEEP__') {
                $locVal = ($newLocation === '__CLEAR__') ? '' : trim((string)$newLocation);
                $qrSet[] = "locationName = ?";
                $qrParams[] = $locVal;
                if ($locVal !== '') {
                    $geoSet[] = "locationName = ?";
                    $geoParams[] = $locVal;
                }
                $changesDesc[] = "Lokasi -> " . ($locVal !== '' ? $locVal : 'Global (Kosong)');
            }
            if ($newItemType !== '__KEEP__' && trim($newItemType) !== '') {
                $geoSet[] = "itemType = ?";
                $geoParams[] = trim($newItemType);
                $changesDesc[] = "Jenis Pohon -> " . trim($newItemType);
            }
            if ($newCondition !== '__KEEP__' && in_array($newCondition, ['Hidup', 'Merana', 'Mati'], true)) {
                $geoSet[] = "`condition` = ?";
                $geoParams[] = $newCondition;
                $changesDesc[] = "Kondisi -> " . $newCondition;
            }
            if ($newStatus === 'reset_unused') {
                $qrSet[] = "status = 'unused'";
                $qrSet[] = "geotagId = NULL";
                $qrSet[] = "used_at = NULL";
                $qrSet[] = "used_by = NULL";
                $changesDesc[] = "Reset Status -> Blanko Kosong";

                // Hapus monitoring_logs terkait QR yang direset (chunked)
                foreach (array_chunk($ids, 2000) as $idChunk) {
                    $phChunk = implode(',', array_fill(0, count($idChunk), '?'));
                    $pdo->prepare("DELETE FROM monitoring_logs WHERE qrId IN ($phChunk)")->execute($idChunk);
                }

                if ($deleteGeoOnReset && !empty($linkedGeoIds)) {
                    foreach (array_chunk($linkedGeoIds, 2000) as $geoChunk) {
                        $phGeo = implode(',', array_fill(0, count($geoChunk), '?'));
                        $pdo->prepare("DELETE FROM geotags WHERE id IN ($phGeo)")->execute($geoChunk);
                    }
                    $linkedGeoIds = []; // Sudah dihapus
                    $changesDesc[] = "Data Pohon Terkait Dihapus";
                }
            }

            if (empty($qrSet) && empty($geoSet)) {
                $pdo->rollBack();
                $_SESSION['swal_error'] = "Tidak ada kolom perubahan yang dipilih pada Mass Edit.";
            } else {
                if (!empty($qrSet)) {
                    foreach (array_chunk($ids, 2000) as $idChunk) {
                        $phChunk = implode(',', array_fill(0, count($idChunk), '?'));
                        $sqlUpQr = "UPDATE qr_blanks SET " . implode(', ', $qrSet) . " WHERE id IN ($phChunk)";
                        $pdo->prepare($sqlUpQr)->execute(array_merge($qrParams, $idChunk));
                    }
                }
                if (!empty($geoSet) && !empty($linkedGeoIds)) {
                    foreach (array_chunk($linkedGeoIds, 2000) as $geoChunk) {
                        $phGeo = implode(',', array_fill(0, count($geoChunk), '?'));
                        $sqlUpGeo = "UPDATE geotags SET " . implode(', ', $geoSet) . " WHERE id IN ($phGeo)";
                        $pdo->prepare($sqlUpGeo)->execute(array_merge($geoParams, $geoChunk));
                    }
                }
                $pdo->commit();
                $_SESSION['swal_success'] = "Mass Edit berhasil memperbarui " . number_format(count($ids)) . " QR (" . implode(', ', $changesDesc) . ")!";
            }
        }
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $_SESSION['swal_error'] = "Gagal melakukan Mass Edit QR: " . $e->getMessage();
    }
    $qs = $_SERVER['QUERY_STRING'] ? ('?' . $_SERVER['QUERY_STRING']) : '';
    header("Location: qr_status.php" . $qs);
    exit;
}

// --- 1C. POST: Mass Delete QR (Hapus Massal QR Terpilih beserta Opsi Hapus Data Pohon & Monitoring) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'mass_delete_qr') {
    try {
        $rawIds = [];
        if (!empty($_POST['qr_ids_json'])) {
            $rawIds = json_decode($_POST['qr_ids_json'], true);
        } elseif (!empty($_POST['delete_qr_ids_json'])) {
            $rawIds = json_decode($_POST['delete_qr_ids_json'], true);
        } elseif (!empty($_POST['qr_ids']) && is_array($_POST['qr_ids'])) {
            $rawIds = $_POST['qr_ids'];
        } elseif (!empty($_POST['qr_blank_ids']) && is_array($_POST['qr_blank_ids'])) {
            $rawIds = $_POST['qr_blank_ids'];
        }
        $ids = is_array($rawIds) ? array_values(array_unique(array_filter(array_map('intval', $rawIds), function($v) { return $v > 0; }))) : [];
        $deleteLinkedGeotags = !empty($_POST['delete_linked_geotags']);

        if (empty($ids)) {
            $_SESSION['swal_error'] = "Pilih minimal 1 QR yang akan dihapus.";
        } else {
            $pdo->beginTransaction();

            // Ambil geotagId yang tertaut jika admin memilih hapus beserta data pohon (chunked per 2000 agar aman untuk 13.000+ QR)
            $deletedGeoCount = 0;
            if ($deleteLinkedGeotags) {
                $linkedGeoIds = [];
                foreach (array_chunk($ids, 2000) as $idChunk) {
                    $phChunk = implode(',', array_fill(0, count($idChunk), '?'));
                    $stGeo = $pdo->prepare("SELECT geotagId FROM qr_blanks WHERE id IN ($phChunk) AND geotagId IS NOT NULL AND geotagId > 0");
                    $stGeo->execute($idChunk);
                    foreach ($stGeo->fetchAll(PDO::FETCH_COLUMN) as $gidCol) {
                        $linkedGeoIds[] = (int)$gidCol;
                    }
                }
                $linkedGeoIds = array_values(array_unique(array_filter($linkedGeoIds)));

                if (!empty($linkedGeoIds)) {
                    foreach (array_chunk($linkedGeoIds, 2000) as $geoChunk) {
                        $phGeo = implode(',', array_fill(0, count($geoChunk), '?'));
                        // Hapus file foto fisik pohon jika ada
                        if (!empty($photo_dir) && is_dir($photo_dir)) {
                            $stPh = $pdo->prepare("SELECT photoPath FROM geotags WHERE id IN ($phGeo) AND photoPath IS NOT NULL AND photoPath != ''");
                            $stPh->execute($geoChunk);
                            while ($pRow = $stPh->fetch(PDO::FETCH_ASSOC)) {
                                $fp = $photo_dir . basename($pRow['photoPath']);
                                if (is_file($fp)) @unlink($fp);
                            }
                        }
                        $delGeo = $pdo->prepare("DELETE FROM geotags WHERE id IN ($phGeo)");
                        $delGeo->execute($geoChunk);
                        $deletedGeoCount += $delGeo->rowCount();
                    }
                }
            }

            // Hapus catatan monitoring_logs & qr_blanks secara bertahap (chunked per 2000)
            $deletedQrCount = 0;
            foreach (array_chunk($ids, 2000) as $idChunk) {
                $phChunk = implode(',', array_fill(0, count($idChunk), '?'));
                $pdo->prepare("DELETE FROM monitoring_logs WHERE qrId IN ($phChunk)")->execute($idChunk);
                $delQr = $pdo->prepare("DELETE FROM qr_blanks WHERE id IN ($phChunk)");
                $delQr->execute($idChunk);
                $deletedQrCount += $delQr->rowCount();
            }

            $pdo->commit();
            $extraMsg = $deletedGeoCount > 0 ? " beserta " . number_format($deletedGeoCount) . " data pohon & riwayat pemantauannya" : "";
            $_SESSION['swal_success'] = "Mass Delete berhasil! " . number_format($deletedQrCount) . " QR telah dihapus$extraMsg.";
        }
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $_SESSION['swal_error'] = "Gagal menghapus QR: " . $e->getMessage();
    }
    $qs = $_SERVER['QUERY_STRING'] ? ('?' . $_SERVER['QUERY_STRING']) : '';
    header("Location: qr_status.php" . $qs);
    exit;
}

// --- 2. JSON API: Riwayat Pemantauan (Timeseries PUP — Pengisian Pertama QR Kosong Dihitung Pemantauan #1) ---
if (isset($_GET['history'])) {
    header('Content-Type: application/json');
    $qrId = (int)$_GET['history'];

    // Ambil data induk pohon
    $treeSt = $pdo->prepare("SELECT q.id AS qrId, q.projectId, COALESCE(NULLIF(q.groupId, 0), p.groupId, 0) AS groupId,
                                    COALESCE(pg.name, '') AS groupName, q.status, q.created_at AS qr_created,
                                    g.id AS geotagId, g.itemType,
                                    COALESCE(NULLIF(g.locationName, ''), NULLIF(q.locationName, ''), p.locationName, '') AS locationName,
                                    g.latitude, g.longitude,
                                    g.timestamp AS planted_at, g.`condition` AS current_condition,
                                    g.photoPath AS initial_photo, g.details AS initial_details,
                                    g.heightCm AS initial_height, g.diameterCm AS initial_diameter, g.officerName AS initial_officer,
                                    g.deviceId AS initial_device,
                                    p.activityName
                             FROM qr_blanks q
                             LEFT JOIN geotags g ON g.id = q.geotagId
                             LEFT JOIN projects p ON p.projectId = q.projectId
                             LEFT JOIN project_groups pg ON pg.id = COALESCE(NULLIF(q.groupId, 0), p.groupId)
                             WHERE q.id = ?");
    $treeSt->execute([$qrId]);
    $tree = $treeSt->fetch(PDO::FETCH_ASSOC);
    if ($tree && !empty($tree['initial_photo'])) {
        $tree['initialPhotoUrl'] = get_photo_url($tree['initial_photo'], $photo_base_url);
    }

    // Ambil riwayat pemantauan berkala lanjutan (Sesi #2, #3, dst.)
    $st = $pdo->prepare("SELECT id, timestamp, `condition`, details, photoPath, deviceId, latitude, longitude, created_at, heightCm, diameterCm, officerName
                         FROM monitoring_logs WHERE qrId = ? ORDER BY id DESC LIMIT 200");
    $st->execute([$qrId]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $r['photoUrl'] = !empty($r['photoPath']) ? get_photo_url($r['photoPath'], $photo_base_url) : '';
        $r['isInitial'] = false;
    }
    unset($r);

    // Saat QR kosong pertama kali diisi (memiliki data geotag), otomatis terhitung sebagai Pemantauan Pertama (Sesi #1)
    if ($tree && !empty($tree['geotagId'])) {
        $rows[] = [
            'id'          => 'init_' . $tree['geotagId'],
            'timestamp'   => $tree['planted_at'] ?: ($tree['qr_created'] ?: date('Y-m-d\TH:i:s')),
            'condition'   => $tree['current_condition'] ?: 'Hidup',
            'details'     => $tree['initial_details'] ?: 'Pengisian pertama QR di lapangan (Pemantauan Pertama / Tanam Awal)',
            'photoPath'   => $tree['initial_photo'] ?? '',
            'photoUrl'    => $tree['initialPhotoUrl'] ?? '',
            'deviceId'    => $tree['initial_device'] ?? '',
            'latitude'    => $tree['latitude'],
            'longitude'   => $tree['longitude'],
            'created_at'  => $tree['planted_at'] ?? '',
            'heightCm'    => $tree['initial_height'],
            'diameterCm'  => $tree['initial_diameter'],
            'officerName' => $tree['initial_officer'] ?? '',
            'isInitial'   => true,
        ];
    }

    echo json_encode([
        'success' => true,
        'tree' => $tree,
        'token' => ($tree ? qr_token($tree['qrId'], $tree['projectId'], $tree['groupId'] ?? 0) : ''),
        'data' => $rows
    ]);
    exit;
}

// --- 3. FILTERING & QUERIES ---
$groupFilter   = isset($_GET['groupId']) && $_GET['groupId'] !== '' && $_GET['groupId'] !== 'all' && (int)$_GET['groupId'] > 0 ? (int)$_GET['groupId'] : null;
$projectFilter = isset($_GET['projectId']) && $_GET['projectId'] !== '' && $_GET['projectId'] !== 'all' && (int)$_GET['projectId'] > 0 ? (int)$_GET['projectId'] : null;
$statusFilter  = in_array($_GET['status'] ?? '', ['unused', 'used'], true) ? $_GET['status'] : '';
$searchFilter  = isset($_GET['q']) ? trim($_GET['q']) : '';

$where = [];
$params = [];
if ($groupFilter !== null) {
    $where[] = "COALESCE(NULLIF(q.groupId, 0), p.groupId, 0) = ?";
    $params[] = $groupFilter;
}
if ($projectFilter !== null) {
    $where[] = "(q.projectId = ? OR (q.projectId = 0 AND COALESCE(NULLIF(q.groupId, 0), 0) = (SELECT COALESCE(groupId, 0) FROM projects WHERE projectId = ? LIMIT 1)))";
    $params[] = $projectFilter;
    $params[] = $projectFilter;
}
if ($statusFilter !== '') {
    $where[] = "q.status = ?";
    $params[] = $statusFilter;
}
if ($searchFilter !== '') {
    $where[] = "(q.id = ? OR q.projectId = ? OR g.id = ? OR g.itemType LIKE ? OR pg.name LIKE ? OR COALESCE(NULLIF(g.locationName, ''), NULLIF(q.locationName, ''), p.locationName, '') LIKE ?)";
    $numVal = is_numeric($searchFilter) ? (int)$searchFilter : (preg_match('/-(\d+)$/', $searchFilter, $m) ? (int)$m[1] : 0);
    $params[] = $numVal;
    $params[] = $numVal;
    $params[] = $numVal;
    $params[] = "%$searchFilter%";
    $params[] = "%$searchFilter%";
    $params[] = "%$searchFilter%";
}
$w_sql = $where ? "WHERE " . implode(' AND ', $where) : "";

// Ringkasan Metrics
$metricWhere = [];
$metricParams = [];
if ($groupFilter !== null) {
    $metricWhere[] = "COALESCE(NULLIF(q.groupId, 0), p.groupId, 0) = ?";
    $metricParams[] = $groupFilter;
}
if ($projectFilter !== null) {
    $metricWhere[] = "(q.projectId = ? OR (q.projectId = 0 AND COALESCE(NULLIF(q.groupId, 0), 0) = (SELECT COALESCE(groupId, 0) FROM projects WHERE projectId = ? LIMIT 1)))";
    $metricParams[] = $projectFilter;
    $metricParams[] = $projectFilter;
}
$m_sql = $metricWhere ? "WHERE " . implode(' AND ', $metricWhere) : "";

$sumSql = "SELECT q.status, COUNT(*) FROM qr_blanks q LEFT JOIN projects p ON p.projectId = q.projectId $m_sql GROUP BY q.status";
$st = $pdo->prepare($sumSql);
$st->execute($metricParams);
$summary = $st->fetchAll(PDO::FETCH_KEY_PAIR);
$cntUnused = (int)($summary['unused'] ?? 0);
$cntUsed   = (int)($summary['used'] ?? 0);
$cntTotal  = $cntUnused + $cntUsed;

// Total log pemantauan (Pengisian awal QR Blanko terhitung Pemantauan Pertama / Sesi #1 + sesi monitoring lanjutan)
$monWhere = [];
$monParams = [];
if ($groupFilter !== null) {
    $monWhere[] = "COALESCE(NULLIF(q.groupId, 0), p.groupId, 0) = ?";
    $monParams[] = $groupFilter;
}
if ($projectFilter !== null) {
    $monWhere[] = "m.projectId = ?";
    $monParams[] = $projectFilter;
}
$monSql = "SELECT COUNT(*) FROM monitoring_logs m LEFT JOIN qr_blanks q ON q.id = m.qrId LEFT JOIN projects p ON p.projectId = m.projectId " . ($monWhere ? "WHERE " . implode(' AND ', $monWhere) : "");
$stMon = $pdo->prepare($monSql);
$stMon->execute($monParams);
$cntMonitoring = $cntUsed + (int)$stMon->fetchColumn();

// Ambil SELURUH ID QR yang cocok dengan filter di database (agar fitur Pilih Semua / Range ID / Cetak / Export bisa mencakup 13.000+ QR, bukan cuma 400 baris di layar)
$stAllIds = $pdo->prepare("SELECT q.id, q.status
                           FROM qr_blanks q
                           LEFT JOIN geotags g ON g.id = q.geotagId
                           LEFT JOIN projects p ON p.projectId = q.projectId
                           LEFT JOIN project_groups pg ON pg.id = COALESCE(NULLIF(q.groupId, 0), p.groupId)
                           $w_sql ORDER BY q.id ASC");
$stAllIds->execute($params);
$allFilteredIds = [];
$allFilteredUnusedIds = [];
$allFilteredUsedIds = [];
while ($idRow = $stAllIds->fetch(PDO::FETCH_ASSOC)) {
    $qidInt = (int)$idRow['id'];
    $allFilteredIds[] = $qidInt;
    if (($idRow['status'] ?? '') === 'used') {
        $allFilteredUsedIds[] = $qidInt;
    } else {
        $allFilteredUnusedIds[] = $qidInt;
    }
}
$totalFilteredCount  = count($allFilteredIds);
$totalFilteredUnused = count($allFilteredUnusedIds);
$totalFilteredUsed   = count($allFilteredUsedIds);

// Pengaturan Pagination & Jumlah Tampilan Baris di Tabel
$rawPerPage = $_GET['per_page'] ?? '400';
if ($rawPerPage === 'all') {
    $perPage = max(1, $totalFilteredCount);
} else {
    $perPage = (int)$rawPerPage;
    if (!in_array($perPage, [100, 200, 400, 1000, 2500, 5000], true)) {
        $perPage = 400;
    }
}
$totalPages = max(1, (int)ceil($totalFilteredCount / max(1, $perPage)));
$currentPage = isset($_GET['page']) ? max(1, min($totalPages, (int)$_GET['page'])) : 1;
$offsetRows = ($currentPage - 1) * $perPage;
$limitSql = ($rawPerPage === 'all') ? "LIMIT 25000" : "LIMIT " . (int)$perPage . " OFFSET " . (int)$offsetRows;

// Ambil daftar QR lengkap dengan Group Project (pengisian pertama QR terhitung mon_count = 1)
$st = $pdo->prepare("SELECT q.*, g.id AS geotagId, g.itemType,
                            COALESCE(NULLIF(q.groupId, 0), p.groupId, 0) AS resolvedGroupId,
                            COALESCE(NULLIF(pg.name, ''), NULLIF(p.activityName, ''), CASE WHEN COALESCE(NULLIF(q.groupId, 0), p.groupId, 0) > 0 THEN CONCAT('Group #', COALESCE(NULLIF(q.groupId, 0), p.groupId, 0)) ELSE CONCAT('Project #', q.projectId) END) AS groupName,
                            COALESCE(NULLIF(g.locationName, ''), NULLIF(q.locationName, ''), p.locationName, '') AS locationName,
                            COALESCE(q.locationName, '') AS blankLocation,
                            g.`condition` AS cond, g.latitude, g.longitude,
                            g.photoPath AS geotagPhoto, g.timestamp AS planted_at, p.activityName,
                            (CASE WHEN q.status = 'used' AND g.id IS NOT NULL THEN 1 ELSE 0 END + (SELECT COUNT(*) FROM monitoring_logs m WHERE m.qrId = q.id)) AS mon_count,
                            COALESCE((SELECT MAX(m.timestamp) FROM monitoring_logs m WHERE m.qrId = q.id), g.timestamp) AS last_mon
                     FROM qr_blanks q
                     LEFT JOIN geotags g ON g.id = q.geotagId
                     LEFT JOIN projects p ON p.projectId = q.projectId
                     LEFT JOIN project_groups pg ON pg.id = COALESCE(NULLIF(q.groupId, 0), p.groupId)
                     $w_sql ORDER BY q.id DESC $limitSql");
$st->execute($params);
$rows = $st->fetchAll(PDO::FETCH_ASSOC);

$projectGroups = [];
try {
    $projectGroups = $pdo->query("SELECT id, name, description FROM project_groups ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {}

$projects = $pdo->query("SELECT p.projectId, p.locationName, p.activityName, p.groupId, COALESCE(pg.name, '') AS groupName FROM projects p LEFT JOIN project_groups pg ON pg.id = p.groupId ORDER BY p.projectId DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);

$allLocations = [];
try {
    $locRows = $pdo->query("SELECT DISTINCT TRIM(locationName) AS loc FROM projects WHERE locationName IS NOT NULL AND TRIM(locationName) <> '' UNION SELECT DISTINCT TRIM(locationName) AS loc FROM geotags WHERE locationName IS NOT NULL AND TRIM(locationName) <> '' ORDER BY loc ASC")->fetchAll(PDO::FETCH_COLUMN);
    $allLocations = array_values(array_filter(array_unique($locRows)));
} catch (Exception $e) {}

$allTreeTypes = [];
try {
    $treeRows = $pdo->query("SELECT DISTINCT TRIM(name) AS t FROM tree_types WHERE name IS NOT NULL AND TRIM(name) <> '' UNION SELECT DISTINCT TRIM(itemType) AS t FROM geotags WHERE itemType IS NOT NULL AND TRIM(itemType) <> '' ORDER BY t ASC")->fetchAll(PDO::FETCH_COLUMN);
    $allTreeTypes = array_values(array_filter(array_unique($treeRows)));
} catch (Exception $e) {}

$cutoff = qr_legacy_cutoff($pdo);

// Flash messages
$swalSuccess = $_SESSION['swal_success'] ?? null;
$swalError   = $_SESSION['swal_error'] ?? null;
unset($_SESSION['swal_success'], $_SESSION['swal_error']);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manajemen QR & Pemantauan PUP - SeedLoc</title>
    <link rel="icon" href="https://seedloc.my.id/logo.png" type="image/png">
    
    <!-- Google Fonts & FontAwesome -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    
    <!-- QRCode.js & SweetAlert2 -->
    <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

    <style>
        :root {
            --primary: #2E7D32;
            --primary-dark: #1B5E20;
            --primary-light: #E8F5E9;
            --accent-orange: #EF6C00;
            --accent-orange-light: #FFF3E0;
            --accent-blue: #1976D2;
            --accent-blue-light: #E3F2FD;
            --accent-teal: #00796B;
            --accent-teal-light: #E0F2F1;
            --bg-body: #F4F6F9;
            --card-bg: #FFFFFF;
            --border-color: #E2E8F0;
            --text-dark: #1E293B;
            --text-muted: #64748B;
            --radius-md: 10px;
            --radius-lg: 14px;
            --shadow-sm: 0 1px 3px rgba(0,0,0,0.06), 0 1px 2px rgba(0,0,0,0.04);
            --shadow-md: 0 4px 6px -1px rgba(0,0,0,0.07), 0 2px 4px -1px rgba(0,0,0,0.04);
            --shadow-lg: 0 10px 15px -3px rgba(0,0,0,0.08), 0 4px 6px -2px rgba(0,0,0,0.04);
        }

        * { box-sizing: border-box; }
        body {
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
            background: var(--bg-body);
            color: var(--text-dark);
            margin: 0;
            padding: 0;
            line-height: 1.5;
        }

        /* Top Navigation Header */
        .header-bar {
            background: #FFFFFF;
            border-bottom: 1px solid var(--border-color);
            position: sticky;
            top: 0;
            z-index: 100;
            box-shadow: 0 2px 6px rgba(0,0,0,0.03);
        }
        .header-container {
            max-width: 1320px;
            margin: 0 auto;
            padding: 12px 20px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 15px;
            flex-wrap: wrap;
        }
        .brand-area {
            display: flex;
            align-items: center;
            gap: 12px;
        }
        .brand-logo {
            width: 38px;
            height: 38px;
            border-radius: 9px;
            background: var(--primary);
            color: #fff;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 20px;
            box-shadow: 0 3px 8px rgba(46, 125, 50, 0.3);
        }
        .brand-title {
            font-size: 18px;
            font-weight: 700;
            color: var(--text-dark);
            margin: 0;
            line-height: 1.2;
        }
        .brand-sub {
            font-size: 12px;
            color: var(--text-muted);
            margin: 0;
        }

        .header-actions {
            display: flex;
            align-items: center;
            gap: 10px;
        }

        /* Buttons */
        .btn {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 8px 16px;
            border-radius: 8px;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            text-decoration: none;
            transition: all 0.2s ease;
            border: 1px solid transparent;
        }
        .btn-sm {
            padding: 5px 10px;
            font-size: 12px;
            border-radius: 6px;
        }
        .btn-outline {
            background: #FFFFFF;
            border-color: var(--border-color);
            color: var(--text-dark);
        }
        .btn-outline:hover {
            background: #F8FAFC;
            border-color: #CBD5E1;
        }
        .btn-primary {
            background: var(--primary);
            color: #FFFFFF;
        }
        .btn-primary:hover {
            background: var(--primary-dark);
            box-shadow: 0 4px 10px rgba(46, 125, 50, 0.25);
        }
        .btn-success {
            background: #10B981;
            color: #FFFFFF;
        }
        .btn-success:hover {
            background: #059669;
        }
        .btn-orange {
            background: var(--accent-orange);
            color: #FFFFFF;
        }
        .btn-orange:hover {
            background: #D84315;
        }

        /* Main Container */
        .main-wrapper {
            max-width: 1320px;
            margin: 22px auto 40px;
            padding: 0 20px;
        }

        /* Metrics Row */
        .metrics-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(230px, 1fr));
            gap: 16px;
            margin-bottom: 22px;
        }
        .metric-card {
            background: var(--card-bg);
            border-radius: var(--radius-lg);
            padding: 18px 20px;
            border: 1px solid var(--border-color);
            box-shadow: var(--shadow-sm);
            display: flex;
            align-items: center;
            justify-content: space-between;
            transition: transform 0.2s, box-shadow 0.2s;
        }
        .metric-card:hover {
            transform: translateY(-2px);
            box-shadow: var(--shadow-md);
        }
        .metric-info h4 {
            margin: 0;
            font-size: 12px;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: var(--text-muted);
            font-weight: 600;
        }
        .metric-info .metric-num {
            font-size: 28px;
            font-weight: 700;
            line-height: 1.2;
            margin: 6px 0 2px;
        }
        .metric-info .metric-sub {
            font-size: 11px;
            color: var(--text-muted);
        }
        .metric-icon-box {
            width: 48px;
            height: 48px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 22px;
        }
        .icon-orange { background: var(--accent-orange-light); color: var(--accent-orange); }
        .icon-green  { background: var(--primary-light); color: var(--primary); }
        .icon-blue   { background: var(--accent-blue-light); color: var(--accent-blue); }
        .icon-teal   { background: var(--accent-teal-light); color: var(--accent-teal); }

        /* Control Card */
        .control-card {
            background: var(--card-bg);
            border-radius: var(--radius-lg);
            border: 1px solid var(--border-color);
            box-shadow: var(--shadow-sm);
            padding: 16px 20px;
            margin-bottom: 18px;
        }
        .control-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 15px;
            flex-wrap: wrap;
        }
        .filter-group {
            display: flex;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
            flex: 1;
        }
        .form-select, .form-input {
            padding: 9px 14px;
            border-radius: 8px;
            border: 1px solid var(--border-color);
            background: #FFFFFF;
            font-size: 13px;
            color: var(--text-dark);
            outline: none;
            transition: border-color 0.2s, box-shadow 0.2s;
        }
        .form-select:focus, .form-input:focus {
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(46, 125, 50, 0.12);
        }
        .search-box {
            position: relative;
            min-width: 260px;
        }
        .search-box i {
            position: absolute;
            left: 12px;
            top: 50%;
            transform: translateY(-50%);
            color: #94A3B8;
            font-size: 13px;
        }
        .search-box input {
            padding-left: 36px;
            width: 100%;
        }

        /* Batch Action Bar */
        .batch-toolbar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            background: #F8FAFC;
            border: 1px solid var(--border-color);
            border-radius: 8px;
            padding: 8px 14px;
            margin-top: 14px;
            font-size: 13px;
            flex-wrap: wrap;
            gap: 10px;
        }
        .batch-left {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }
        .chip-btn {
            background: #FFFFFF;
            border: 1px solid #CBD5E1;
            padding: 4px 10px;
            border-radius: 6px;
            font-size: 12px;
            color: var(--text-dark);
            cursor: pointer;
            transition: all 0.15s;
        }
        .chip-btn:hover {
            background: #EEF2F6;
            border-color: #94A3B8;
        }

        /* Table Card */
        .table-card {
            background: var(--card-bg);
            border-radius: var(--radius-lg);
            border: 1px solid var(--border-color);
            box-shadow: var(--shadow-sm);
            overflow: hidden;
        }
        .table-responsive {
            width: 100%;
            overflow-x: auto;
        }
        table.qr-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 13px;
            text-align: left;
        }
        table.qr-table th {
            background: #F8FAFC;
            color: #475569;
            font-weight: 600;
            padding: 12px 14px;
            border-bottom: 1px solid var(--border-color);
            white-space: nowrap;
        }
        table.qr-table td {
            padding: 12px 14px;
            border-bottom: 1px solid #F1F5F9;
            color: var(--text-dark);
            vertical-align: middle;
        }
        table.qr-table tbody tr:hover {
            background: #F8FAFC;
        }

        /* Badges & Pills */
        .badge {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 3px 9px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 600;
            white-space: nowrap;
        }
        .badge-unused {
            background: var(--accent-orange-light);
            color: var(--accent-orange);
            border: 1px solid #FFE0B2;
        }
        .badge-used {
            background: var(--primary-light);
            color: var(--primary);
            border: 1px solid #C8E6C9;
        }
        .badge-hidup {
            background: #E8F5E9;
            color: #2E7D32;
        }
        .badge-merana {
            background: #FFF8E1;
            color: #F57F17;
        }
        .badge-mati {
            background: #FFEBEE;
            color: #C62828;
        }

        .badge-id {
            background: #F1F5F9;
            color: #334155;
            padding: 3px 8px;
            border-radius: 6px;
            font-family: monospace;
            font-size: 12px;
            font-weight: 700;
            border: 1px solid #E2E8F0;
        }

        /* Modal Styles */
        .modal-overlay {
            position: fixed;
            top: 0; left: 0; right: 0; bottom: 0;
            background: rgba(15, 23, 42, 0.6);
            backdrop-filter: blur(4px);
            display: none;
            align-items: center;
            justify-content: center;
            z-index: 1000;
            padding: 16px;
            animation: fadeIn 0.2s ease-out;
        }
        .modal-overlay.active { display: flex; }
        .modal-window {
            background: #FFFFFF;
            border-radius: 16px;
            width: 100%;
            max-width: 760px;
            max-height: 90vh;
            display: flex;
            flex-direction: column;
            box-shadow: 0 20px 25px -5px rgba(0,0,0,0.2), 0 10px 10px -5px rgba(0,0,0,0.1);
            overflow: hidden;
            animation: slideUp 0.25s ease-out;
        }
        .modal-header {
            padding: 18px 24px;
            border-bottom: 1px solid var(--border-color);
            display: flex;
            align-items: center;
            justify-content: space-between;
            background: #F8FAFC;
        }
        .modal-header h3 {
            margin: 0;
            font-size: 17px;
            color: var(--text-dark);
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .modal-close {
            background: none;
            border: none;
            font-size: 20px;
            cursor: pointer;
            color: #94A3B8;
            padding: 4px;
            border-radius: 6px;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .modal-close:hover {
            color: #334155;
            background: #E2E8F0;
        }
        .modal-body {
            padding: 24px;
            overflow-y: auto;
            flex: 1;
        }
        .modal-footer {
            padding: 14px 24px;
            border-top: 1px solid var(--border-color);
            background: #F8FAFC;
            display: flex;
            justify-content: flex-end;
            gap: 10px;
        }

        /* Timeline in PUP Modal */
        .timeline {
            position: relative;
            padding-left: 28px;
            margin-top: 16px;
        }
        .timeline::before {
            content: '';
            position: absolute;
            left: 9px;
            top: 5px;
            bottom: 5px;
            width: 2px;
            background: #CBD5E1;
        }
        .timeline-item {
            position: relative;
            margin-bottom: 22px;
        }
        .timeline-item:last-child { margin-bottom: 0; }
        .timeline-dot {
            position: absolute;
            left: -28px;
            top: 3px;
            width: 20px;
            height: 20px;
            border-radius: 50%;
            background: #FFFFFF;
            border: 3px solid var(--primary);
            box-shadow: 0 0 0 3px rgba(46, 125, 50, 0.15);
        }
        .timeline-card {
            background: #F8FAFC;
            border: 1px solid var(--border-color);
            border-radius: 10px;
            padding: 14px 16px;
        }
        .timeline-top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 8px;
            flex-wrap: wrap;
            gap: 8px;
        }
        .timeline-date {
            font-size: 13px;
            font-weight: 600;
            color: var(--text-dark);
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .timeline-details {
            font-size: 13px;
            color: #334155;
            margin: 6px 0;
            background: #FFFFFF;
            padding: 8px 12px;
            border-radius: 6px;
            border: 1px dashed #CBD5E1;
        }
        .timeline-footer {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-top: 10px;
            font-size: 11px;
            color: var(--text-muted);
            flex-wrap: wrap;
            gap: 10px;
        }
        .timeline-img {
            width: 68px;
            height: 68px;
            border-radius: 8px;
            object-fit: cover;
            border: 1px solid var(--border-color);
            cursor: pointer;
            transition: transform 0.2s;
        }
        .timeline-img:hover {
            transform: scale(1.08);
            box-shadow: 0 4px 12px rgba(0,0,0,0.15);
        }

        /* Tree Summary Header in Dialog */
        .tree-header-card {
            background: linear-gradient(135deg, #E8F5E9 0%, #C8E6C9 100%);
            border: 1px solid #A5D6A7;
            border-radius: 12px;
            padding: 16px 20px;
            margin-bottom: 20px;
            color: #1B5E20;
        }

        @keyframes fadeIn {
            from { opacity: 0; }
            to { opacity: 1; }
        }
        @keyframes slideUp {
            from { transform: translateY(20px); opacity: 0; }
            to { transform: translateY(0); opacity: 1; }
        }

        /* Responsive */
        @media (max-width: 768px) {
            .header-container { flex-direction: column; align-items: stretch; }
            .header-actions { justify-content: space-between; }
            .control-row { flex-direction: column; align-items: stretch; }
            .search-box { width: 100%; min-width: 0; }
        }
    </style>
</head>
<body>

    <!-- Header Navigation -->
    <header class="header-bar">
        <div class="header-container">
            <div class="brand-area">
                <div class="brand-logo">
                    <i class="fas fa-qrcode"></i>
                </div>
                <div>
                    <h1 class="brand-title">QR &amp; Pemantauan Plot Ukur Permanen</h1>
                    <p class="brand-sub">Sistem Manajemen Blanko QR &amp; Rekam Jejak Pertumbuhan (Timeseries)</p>
                </div>
            </div>
            <div class="header-actions">
                <a href="index.php" class="btn btn-outline">
                    <i class="fas fa-arrow-left"></i> Dashboard Utama
                </a>
                <a href="duplicates.php" class="btn btn-outline">
                    <i class="fas fa-clone"></i> Cek Duplikat
                </a>
                <button type="button" class="btn btn-primary" onclick="openGenerateModal()">
                    <i class="fas fa-plus-circle"></i> Generate QR Blanko
                </button>
            </div>
        </div>
    </header>

    <div class="main-wrapper">

        <!-- Metrics Row -->
        <div class="metrics-grid">
            <div class="metric-card">
                <div class="metric-info">
                    <h4>QR Belum Terpakai</h4>
                    <div class="metric-num" style="color: var(--accent-orange);"><?= number_format($cntUnused) ?></div>
                    <div class="metric-sub">Blanko siap cetak &amp; dipasang</div>
                </div>
                <div class="metric-icon-box icon-orange">
                    <i class="fas fa-tag"></i>
                </div>
            </div>

            <div class="metric-card">
                <div class="metric-info">
                    <h4>QR Sudah Terisi</h4>
                    <div class="metric-num" style="color: var(--primary);"><?= number_format($cntUsed) ?></div>
                    <div class="metric-sub">Bibit / Plot aktif terdata</div>
                </div>
                <div class="metric-icon-box icon-green">
                    <i class="fas fa-tree"></i>
                </div>
            </div>

            <div class="metric-card">
                <div class="metric-info">
                    <h4>Sesi Pemantauan PUP</h4>
                    <div class="metric-num" style="color: var(--accent-teal);"><?= number_format($cntMonitoring) ?></div>
                    <div class="metric-sub">Rekam jejak pertumbuhan berkala</div>
                </div>
                <div class="metric-icon-box icon-teal">
                    <i class="fas fa-chart-line"></i>
                </div>
            </div>

            <div class="metric-card">
                <div class="metric-info">
                    <h4>Total QR Terdaftar</h4>
                    <div class="metric-num" style="color: var(--accent-blue);"><?= number_format($cntTotal) ?></div>
                    <div class="metric-sub"><?= $groupFilter ? "Group #$groupFilter" : ($projectFilter ? "Project #$projectFilter" : "Semua Group Project") ?></div>
                </div>
                <div class="metric-icon-box icon-blue">
                    <i class="fas fa-layer-group"></i>
                </div>
            </div>
        </div>

        <!-- Controls & Filters -->
        <div class="control-card">
            <form method="GET" id="filterForm">
                <div class="control-row">
                    <div class="filter-group">
                        <select name="groupId" class="form-select" onchange="this.form.submit()">
                            <option value="all">🗂️ Semua Group Project (<?= count($projectGroups) ?>)</option>
                            <?php foreach ($projectGroups as $pg): ?>
                                <option value="<?= $pg['id'] ?>" <?= $groupFilter === (int)$pg['id'] ? 'selected' : '' ?>>
                                    [<?= htmlspecialchars(qr_group_code($pg['name'], $pg['id'], 0)) ?>] <?= htmlspecialchars($pg['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>

                        <select name="projectId" class="form-select" onchange="this.form.submit()">
                            <option value="">📂 Semua Project (<?= count($projects) ?>)</option>
                            <?php foreach ($projects as $p): 
                                if ($groupFilter !== null && (int)($p['groupId'] ?? 0) !== $groupFilter) continue;
                            ?>
                                <option value="<?= $p['projectId'] ?>" <?= $projectFilter === (int)$p['projectId'] ? 'selected' : '' ?>>
                                    #<?= $p['projectId'] ?> - <?= htmlspecialchars($p['locationName'] ?? 'Lokasi') ?>
                                    <?= !empty($p['groupName']) ? ' [' . htmlspecialchars($p['groupName']) . ']' : (!empty($p['activityName']) ? ' (' . htmlspecialchars($p['activityName']) . ')' : '') ?>
                                </option>
                            <?php endforeach; ?>
                        </select>

                        <select name="status" class="form-select" onchange="this.form.submit()">
                            <option value="">🏷️ Semua Status</option>
                            <option value="unused" <?= $statusFilter === 'unused' ? 'selected' : '' ?>>🟠 Belum Dipakai (Blanko)</option>
                            <option value="used" <?= $statusFilter === 'used' ? 'selected' : '' ?>>🟢 Sudah Terisi (Plot Aktif)</option>
                        </select>

                        <select name="per_page" class="form-select" onchange="this.form.submit()" title="Jumlah baris QR yang ditampilkan di tabel per halaman">
                            <option value="200" <?= $rawPerPage == '200' ? 'selected' : '' ?>>📄 Tampil 200 / hal</option>
                            <option value="400" <?= $rawPerPage == '400' ? 'selected' : '' ?>>📄 Tampil 400 / hal</option>
                            <option value="1000" <?= $rawPerPage == '1000' ? 'selected' : '' ?>>📄 Tampil 1.000 / hal</option>
                            <option value="2500" <?= $rawPerPage == '2500' ? 'selected' : '' ?>>📄 Tampil 2.500 / hal</option>
                            <option value="5000" <?= $rawPerPage == '5000' ? 'selected' : '' ?>>📄 Tampil 5.000 / hal</option>
                            <option value="all" <?= $rawPerPage === 'all' ? 'selected' : '' ?>>📄 Tampil Semua (<?= number_format($totalFilteredCount) ?>)</option>
                        </select>

                        <?php if ($groupFilter || $projectFilter || $statusFilter || $searchFilter): ?>
                            <a href="qr_status.php?groupId=all" class="btn btn-outline btn-sm" title="Hapus Filter">
                                <i class="fas fa-times"></i> Reset Filter
                            </a>
                        <?php endif; ?>
                    </div>

                    <div class="search-box">
                        <i class="fas fa-search"></i>
                        <input type="text" id="liveSearchInput" class="form-input" placeholder="Cari Kode Grup (PJB-00123), ID, grup..." onkeyup="filterTableLive()">
                    </div>
                </div>
            </form>

            <!-- Batch Action Bar -->
            <form method="POST" action="print_qr.php" target="_blank" id="batchForm" onsubmit="return prepareBatchPrintSubmit(event)">
                <input type="hidden" name="qr_ids_json" id="batchPrintIdsJson" value="">
                <input type="hidden" name="qr_blank_ids_mode" value="1">
                <div class="batch-toolbar" style="flex-wrap: wrap; gap: 10px;">
                    <div class="batch-left" style="display:flex; align-items:center; flex-wrap:wrap; gap:6px;">
                        <span style="font-weight: 600; color: #475569;">Pilihan:</span>
                        <button type="button" class="chip-btn" onclick="toggleSelection('all')" style="background:#EFF6FF; border-color:#93C5FD; color:#1D4ED8; font-weight:700;" title="Pilih SEMUA <?= number_format($totalFilteredCount) ?> QR di database yang sesuai filter (termasuk halaman lain)">
                            <i class="fas fa-check-double"></i> Semua Database (<?= number_format($totalFilteredCount) ?>)
                        </button>
                        <?php if ($totalFilteredCount > count($rows)): ?>
                            <button type="button" class="chip-btn" onclick="toggleSelection('page')" title="Pilih hanya <?= count($rows) ?> QR yang tampil di halaman tabel ini">
                                Halaman Ini (<?= count($rows) ?>)
                            </button>
                        <?php endif; ?>
                        <button type="button" class="chip-btn" onclick="toggleSelection('unused')" title="Pilih semua <?= number_format($totalFilteredUnused) ?> QR Blanko di database sesuai filter">
                            Blanko Saja (<?= number_format($totalFilteredUnused) ?>)
                        </button>
                        <button type="button" class="chip-btn" onclick="toggleSelection('used')" title="Pilih semua <?= number_format($totalFilteredUsed) ?> QR Terisi di database sesuai filter">
                            Terisi Saja (<?= number_format($totalFilteredUsed) ?>)
                        </button>
                        <button type="button" class="chip-btn" onclick="toggleSelection('none')">Kosongkan</button>

                        <span style="margin-left: 4px; color: #CBD5E1;">|</span>
                        <span style="font-size: 12px; color: #475569; font-weight: 600;">Range ID:</span>
                        <input type="number" id="rangeIdStart" class="form-input" placeholder="#Dari" style="width: 78px; padding: 4px 8px; font-size: 12px;">
                        <span style="color:#64748B;">-</span>
                        <input type="number" id="rangeIdEnd" class="form-input" placeholder="#Sampai" style="width: 78px; padding: 4px 8px; font-size: 12px;">
                        <button type="button" class="chip-btn" onclick="selectByIdRange()" title="Pilih QR berdasarkan rentang ID di seluruh database"><i class="fas fa-sliders-h"></i> Pilih ID</button>

                        <span style="margin-left: 4px; color: #CBD5E1;">|</span>
                        <span style="font-size: 12px; color: #475569; font-weight: 600;">Urut Ke:</span>
                        <input type="number" id="rangeSeqStart" class="form-input" placeholder="1" min="1" max="<?= max(1, $totalFilteredCount) ?>" style="width: 68px; padding: 4px 8px; font-size: 12px;">
                        <span style="color:#64748B;">-</span>
                        <input type="number" id="rangeSeqEnd" class="form-input" placeholder="<?= $totalFilteredCount ?>" min="1" max="<?= max(1, $totalFilteredCount) ?>" style="width: 76px; padding: 4px 8px; font-size: 12px;">
                        <button type="button" class="chip-btn" onclick="selectBySeqRange()" title="Pilih QR berdasarkan nomor urut ke-X sampai ke-Y dari total <?= number_format($totalFilteredCount) ?> QR"><i class="fas fa-list-ol"></i> Pilih Urutan</button>

                        <span id="selectedCountBadge" style="margin-left: 6px; font-weight: 700; color: var(--primary); background: #E8F5E9; padding: 3px 10px; border-radius: 99px; font-size: 12px;">0 terpilih</span>
                    </div>

                    <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                        <button type="button" class="btn btn-outline btn-sm" id="btnMassEditSelected" onclick="openMassEditModal()" disabled style="border-color: #0284C7; color: #0284C7;">
                            <i class="fas fa-edit"></i> Mass Edit QR
                        </button>
                        <button type="button" class="btn btn-outline btn-sm" id="btnMassDeleteSelected" onclick="openMassDeleteModal()" disabled style="border-color: #DC2626; color: #DC2626;">
                            <i class="fas fa-trash-alt"></i> Mass Delete QR
                        </button>
                        <button type="submit" class="btn btn-primary btn-sm" id="btnPrintSelected" disabled>
                            <i class="fas fa-print"></i> Cetak Label 4&times;4 cm Terpilih
                        </button>
                    </div>
                </div>

                <!-- Data Table -->
                <div class="table-card" style="margin-top: 14px;">
                    <div class="table-responsive">
                        <table class="qr-table" id="qrMainTable">
                            <thead>
                                <tr>
                                    <th style="width: 40px; text-align: center;">
                                        <input type="checkbox" id="checkMaster" onchange="toggleMaster(this.checked)">
                                    </th>
                                    <th>Kode Tracking &amp; ID</th>
                                    <th>Group Project &amp; Project</th>
                                    <th>Status</th>
                                    <th>Bibit &amp; Lokasi Tanam</th>
                                    <th>Kondisi Terakhir</th>
                                    <th>Pemantauan (PUP)</th>
                                    <th style="text-align: right;">Aksi</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($rows)): ?>
                                    <tr>
                                        <td colspan="8" style="text-align: center; padding: 40px 20px; color: var(--text-muted);">
                                            <i class="fas fa-qrcode" style="font-size: 38px; color: #CBD5E1; margin-bottom: 10px; display: block;"></i>
                                            Tidak ada data QR yang sesuai filter.<br>
                                            <button type="button" class="btn btn-primary btn-sm" style="margin-top: 12px;" onclick="openGenerateModal()">
                                                <i class="fas fa-plus"></i> Generate QR Blanko Sekarang
                                            </button>
                                        </td>
                                    </tr>
                                <?php endif; ?>

                                <?php foreach ($rows as $r): 
                                    $isUsed = ($r['status'] === 'used');
                                    $hasGeo = !empty($r['geotagId']);
                                    $cond = $r['cond'] ?? '';
                                    $condClass = ($cond === 'Hidup') ? 'badge-hidup' : (($cond === 'Merana') ? 'badge-merana' : (($cond === 'Mati') ? 'badge-mati' : ''));
                                    $grpId = (int)($r['resolvedGroupId'] ?? 0);
                                    $grpName = trim((string)($r['groupName'] ?? ''));
                                    if ($grpName === '') $grpName = 'Project #' . $r['projectId'];
                                    $grpCode = qr_group_code($grpName, $grpId, $r['projectId']);
                                    $trackCode = qr_tracking_code($r['id'], $grpName, $r['projectId'], $grpId);
                                    $locDisplay = trim((string)($r['locationName'] ?? ''));
                                    $blankLoc = trim((string)($r['blankLocation'] ?? ''));
                                ?>
                                    <tr data-status="<?= $r['status'] ?>"
                                        data-qr-id="<?= (int)$r['id'] ?>"
                                        data-group-id="<?= $grpId ?>"
                                        data-project-id="<?= (int)$r['projectId'] ?>"
                                        data-group="<?= htmlspecialchars($grpName) ?>"
                                        data-location="<?= htmlspecialchars($locDisplay) ?>"
                                        data-item-type="<?= htmlspecialchars($r['itemType'] ?? '') ?>"
                                        data-cond="<?= htmlspecialchars($cond) ?>"
                                        class="qr-row">
                                        <td style="text-align: center;">
                                            <input type="checkbox" name="qr_blank_ids[]" value="<?= $r['id'] ?>" class="row-checkbox" onchange="updateSelectedCount()">
                                        </td>
                                        <td>
                                            <div style="display:flex; align-items:center; gap:6px;">
                                                <span class="badge-id" style="background:#0F172A; color:#FFFFFF; border-color:#0F172A;" title="Kode Tracking Per Group Project"><?= htmlspecialchars($trackCode) ?></span>
                                                <button type="button" class="btn btn-outline btn-sm" style="padding: 2px 6px; font-size: 10px;" onclick="previewQrCode(<?= (int)$r['id'] ?>, <?= (int)$r['projectId'] ?>, <?= $grpId ?>, '<?= qr_token($r['id'], $r['projectId'], $grpId) ?>', '<?= htmlspecialchars(addslashes($grpName)) ?>', '<?= htmlspecialchars(addslashes($grpCode)) ?>', '<?= htmlspecialchars(addslashes($trackCode)) ?>')" title="Preview Kartu QR 4x4 cm">
                                                    <i class="fas fa-qrcode"></i>
                                                </button>
                                            </div>
                                            <div style="font-size: 11px; color: var(--text-muted); margin-top: 2px;">ID Blanko: #<?= $r['id'] ?></div>
                                        </td>
                                        <td>
                                            <div style="display:flex; align-items:center; gap:6px; flex-wrap:wrap;">
                                                <span class="badge" style="background:#E8F5E9; color:#1B5E20; border:1px solid #A5D6A7; font-size:11px;">
                                                    <i class="fas fa-layer-group"></i> <?= htmlspecialchars($grpName) ?>
                                                </span>
                                                <span style="font-size:11px; font-weight:700; color:#475569; font-family:monospace;">[<?= htmlspecialchars($grpCode) ?>]</span>
                                            </div>
                                            <div style="font-size: 11px; color: var(--text-muted); margin-top: 3px;">
                                                <?php if ((int)$r['projectId'] > 0): ?>
                                                    Project <strong>#<?= $r['projectId'] ?></strong>
                                                    <?= !empty($r['activityName']) ? ' &bull; ' . htmlspecialchars($r['activityName']) : '' ?>
                                                <?php else: ?>
                                                    <span style="color:#1B5E20;font-weight:600;">Global Grup (Bebas Lokasi &amp; Project)</span>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                        <td>
                                            <?php if ($isUsed): ?>
                                                <span class="badge badge-used"><i class="fas fa-seedling"></i> Terisi (PUP)</span>
                                            <?php else: ?>
                                                <span class="badge badge-unused"><i class="fas fa-tag"></i> Blanko Grup</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ($hasGeo): ?>
                                                <div style="font-weight: 600; color: #1E293B;">
                                                    <i class="fas fa-tree" style="color: var(--primary); font-size: 12px;"></i>
                                                    <?= htmlspecialchars($r['itemType'] ?? 'Bibit') ?>
                                                </div>
                                                <div style="font-size: 11px; color: var(--text-muted);">
                                                    <i class="fas fa-map-marker-alt" style="font-size: 10px;"></i>
                                                    <?= htmlspecialchars($locDisplay ?: '-') ?>
                                                    <span style="color: #94A3B8;">(Geotag #<?= $r['geotagId'] ?>)</span>
                                                </div>
                                            <?php else: ?>
                                                <div style="color: #64748B; font-size: 12px;">
                                                    <i class="fas fa-check-circle" style="color:var(--primary);"></i> Siap pakai di <strong><?= htmlspecialchars($grpName) ?></strong>
                                                </div>
                                                <?php if ($blankLoc !== ''): ?>
                                                    <div style="font-size: 11px; color: #0284C7; font-weight: 600; margin-top: 2px;">
                                                        <i class="fas fa-map-pin"></i> Lokasi Default: <?= htmlspecialchars($blankLoc) ?>
                                                    </div>
                                                <?php else: ?>
                                                    <div style="font-size: 11px; color: var(--text-muted);">(Lokasi bebas)</div>
                                                <?php endif; ?>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if (!empty($cond)): ?>
                                                <span class="badge <?= $condClass ?>"><?= htmlspecialchars($cond) ?></span>
                                            <?php else: ?>
                                                <span style="color: #CBD5E1;">-</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ($isUsed): ?>
                                                <button type="button" class="btn btn-outline btn-sm" onclick="showHistory(<?= $r['id'] ?>)" style="background: #F1F5F9; border-color: #E2E8F0;" title="Pengisian awal QR dihitung sebagai Pemantauan #1">
                                                    <i class="fas fa-history" style="color: var(--accent-teal);"></i>
                                                    <strong><?= max(1, (int)$r['mon_count']) ?>x</strong> Diukur
                                                </button>
                                                <?php if (!empty($r['last_mon'])): ?>
                                                    <div style="font-size: 10px; color: var(--text-muted); margin-top: 3px;">
                                                        <?= (int)$r['mon_count'] <= 1 ? 'Pemantauan #1: ' : 'Terakhir: ' ?><?= htmlspecialchars(explode('T', $r['last_mon'])[0]) ?>
                                                    </div>
                                                <?php endif; ?>
                                            <?php else: ?>
                                                <span style="color: #CBD5E1;">-</span>
                                            <?php endif; ?>
                                        </td>
                                        <td style="text-align: right; white-space: nowrap;">
                                            <button type="button" class="btn btn-outline btn-sm" onclick="printSingleBlank(<?= $r['id'] ?>)" title="Cetak Kartu QR 4x4 cm #<?= $r['id'] ?>">
                                                <i class="fas fa-print" style="color: var(--primary);"></i>
                                            </button>
                                            <button type="button" class="btn btn-outline btn-sm" onclick="openSingleEditModal(<?= (int)$r['id'] ?>)" title="Edit QR #<?= $r['id'] ?>">
                                                <i class="fas fa-edit" style="color: #0284C7;"></i>
                                            </button>
                                            <?php if ($isUsed): ?>
                                                <button type="button" class="btn btn-outline btn-sm" onclick="showHistory(<?= $r['id'] ?>)" title="Lihat Time-Series PUP">
                                                    <i class="fas fa-eye" style="color: var(--accent-blue);"></i> Detail
                                                </button>
                                            <?php endif; ?>
                                            <button type="button" class="btn btn-outline btn-sm" onclick="openSingleDeleteModal(<?= (int)$r['id'] ?>, '<?= htmlspecialchars(addslashes($trackCode)) ?>', '<?= $r['status'] ?>')" title="Hapus QR #<?= $r['id'] ?>">
                                                <i class="fas fa-trash-alt" style="color: #DC2626;"></i>
                                            </button>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </form>

            <?php if ($totalPages > 1): 
                $baseQueryParams = $_GET;
            ?>
                <div style="display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:10px; margin-top:14px; padding:10px 14px; background:#F8FAFC; border:1px solid var(--border-color); border-radius:10px;">
                    <div style="font-size:12.5px; color:#334155; font-weight:600;">
                        Halaman <strong><?= $currentPage ?></strong> dari <strong><?= number_format($totalPages) ?></strong>
                        &bull; Menampilkan <strong><?= number_format(count($rows)) ?></strong> baris dari total <strong><?= number_format($totalFilteredCount) ?></strong> QR sesuai filter.
                    </div>
                    <div style="display:flex; align-items:center; gap:6px; flex-wrap:wrap;">
                        <?php if ($currentPage > 1): 
                            $baseQueryParams['page'] = 1;
                            $firstUrl = 'qr_status.php?' . http_build_query($baseQueryParams);
                            $baseQueryParams['page'] = $currentPage - 1;
                            $prevUrl = 'qr_status.php?' . http_build_query($baseQueryParams);
                        ?>
                            <a href="<?= htmlspecialchars($firstUrl) ?>" class="btn btn-outline btn-sm">&laquo; Awal</a>
                            <a href="<?= htmlspecialchars($prevUrl) ?>" class="btn btn-outline btn-sm">&lsaquo; Prev</a>
                        <?php endif; ?>

                        <?php
                        $startP = max(1, $currentPage - 2);
                        $endP = min($totalPages, $currentPage + 2);
                        for ($pNo = $startP; $pNo <= $endP; $pNo++):
                            $baseQueryParams['page'] = $pNo;
                            $pUrl = 'qr_status.php?' . http_build_query($baseQueryParams);
                        ?>
                            <a href="<?= htmlspecialchars($pUrl) ?>" class="btn <?= $pNo === $currentPage ? 'btn-primary' : 'btn-outline' ?> btn-sm"><?= $pNo ?></a>
                        <?php endfor; ?>

                        <?php if ($currentPage < $totalPages): 
                            $baseQueryParams['page'] = $currentPage + 1;
                            $nextUrl = 'qr_status.php?' . http_build_query($baseQueryParams);
                            $baseQueryParams['page'] = $totalPages;
                            $lastUrl = 'qr_status.php?' . http_build_query($baseQueryParams);
                        ?>
                            <a href="<?= htmlspecialchars($nextUrl) ?>" class="btn btn-outline btn-sm">Next &rsaquo;</a>
                            <a href="<?= htmlspecialchars($lastUrl) ?>" class="btn btn-outline btn-sm">Akhir &raquo;</a>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>

            <div style="font-size: 12px; color: var(--text-muted); margin-top: 12px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px;">
                <span>Menampilkan <?= number_format(count($rows)) ?> dari total <strong><?= number_format($totalFilteredCount) ?> QR</strong> sesuai filter. Tombol <strong>"Semua Database (<?= number_format($totalFilteredCount) ?>)"</strong> dapat memilih seluruh QR sekaligus untuk Cetak/Export/Edit/Delete.</span>
                <span>SeedLoc Smart Geotagging &copy; <?= date('Y') ?></span>
            </div>
        </div>

    </div>

    <!-- MODAL 1: Mass Create / Generate QR Blanko Baru (Single & Multi-Group) -->
    <div class="modal-overlay" id="generateModal">
        <div class="modal-window" style="max-width: 580px;">
            <div class="modal-header">
                <h3><i class="fas fa-layer-group" style="color: var(--primary);"></i> Mass Create QR Blanko 4&times;4 cm</h3>
                <button type="button" class="modal-close" onclick="closeModal('generateModal')">&times;</button>
            </div>
            <form method="POST" action="qr_status.php">
                <input type="hidden" name="action" value="generate_blanko">
                <input type="hidden" name="create_mode" id="createModeInput" value="single">
                <div class="modal-body">
                    <!-- Tab Switcher: Single Group vs Multi-Group Mass Create -->
                    <div style="display: flex; gap: 8px; margin-bottom: 14px; background: #F1F5F9; padding: 4px; border-radius: 10px;">
                        <button type="button" id="tabBtnSingle" onclick="switchCreateMode('single')" style="flex: 1; padding: 8px 10px; border: none; border-radius: 8px; font-weight: 700; font-size: 12px; cursor: pointer; background: var(--primary); color: #fff;">
                            <i class="fas fa-cube"></i> 1 Group Project
                        </button>
                        <button type="button" id="tabBtnMulti" onclick="switchCreateMode('multi')" style="flex: 1; padding: 8px 10px; border: none; border-radius: 8px; font-weight: 700; font-size: 12px; cursor: pointer; background: transparent; color: #475569;">
                            <i class="fas fa-cubes"></i> Mass Create Multi-Grup Sekaligus
                        </button>
                    </div>

                    <!-- Mode 1: Single Group -->
                    <div id="createSinglePane">
                        <div style="margin-bottom: 14px;">
                            <label style="display: block; font-size: 13px; font-weight: 600; margin-bottom: 6px;">1. Pilih Group Project:</label>
                            <select name="groupId" id="genGroupIdSelect" class="form-select" style="width: 100%;">
                                <option value="">-- Pilih Group Project --</option>
                                <?php foreach ($projectGroups as $pg): ?>
                                    <option value="<?= $pg['id'] ?>" <?= $groupFilter === (int)$pg['id'] ? 'selected' : '' ?>>
                                        [<?= htmlspecialchars(qr_group_code($pg['name'], $pg['id'], 0)) ?>] <?= htmlspecialchars($pg['name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div style="margin-bottom: 14px;">
                            <label style="display: block; font-size: 13px; font-weight: 600; margin-bottom: 6px;">2. Jumlah Label QR (Ukuran 4&times;4 cm):</label>
                            <input type="number" name="blanko_count" id="singleBlankoCount" class="form-input" style="width: 100%;" value="50" min="1" max="25000">
                            <div style="display: flex; gap: 6px; margin-top: 6px; flex-wrap: wrap;">
                                <button type="button" class="chip-btn" onclick="document.getElementById('singleBlankoCount').value=20">20 (1 Hal A4)</button>
                                <button type="button" class="chip-btn" onclick="document.getElementById('singleBlankoCount').value=100">100</button>
                                <button type="button" class="chip-btn" onclick="document.getElementById('singleBlankoCount').value=500">500</button>
                                <button type="button" class="chip-btn" onclick="document.getElementById('singleBlankoCount').value=1000">1.000</button>
                                <button type="button" class="chip-btn" onclick="document.getElementById('singleBlankoCount').value=2500">2.500</button>
                                <button type="button" class="chip-btn" onclick="document.getElementById('singleBlankoCount').value=5000">5.000</button>
                                <button type="button" class="chip-btn" onclick="document.getElementById('singleBlankoCount').value=10000">10.000</button>
                                <button type="button" class="chip-btn" onclick="document.getElementById('singleBlankoCount').value=15000">15.000</button>
                            </div>
                        </div>
                    </div>

                    <!-- Mode 2: Multi-Group Mass Create -->
                    <div id="createMultiPane" style="display: none;">
                        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px; flex-wrap: wrap; gap: 6px;">
                            <label style="font-size: 13px; font-weight: 600;">Pilih Beberapa Group Project &amp; Jumlah QR Masing-Masing:</label>
                            <div style="display: flex; gap: 6px; align-items: center;">
                                <input type="number" id="multiFillAllCount" class="form-input" value="50" min="1" max="2000" style="width: 75px; padding: 3px 6px; font-size: 12px;">
                                <button type="button" class="chip-btn" onclick="toggleAllMultiGroups(true)">Centang Semua</button>
                                <button type="button" class="chip-btn" onclick="toggleAllMultiGroups(false)">Reset</button>
                            </div>
                        </div>
                        <div style="max-height: 220px; overflow-y: auto; border: 1px solid var(--border-color); border-radius: 8px; padding: 8px; background: #F8FAFC; margin-bottom: 14px;">
                            <?php foreach ($projectGroups as $pg): ?>
                                <div style="display: flex; align-items: center; justify-content: space-between; padding: 6px 8px; border-bottom: 1px solid #E2E8F0; gap: 10px;">
                                    <label style="display: flex; align-items: center; gap: 8px; font-size: 12px; font-weight: 600; cursor: pointer; flex: 1;">
                                        <input type="checkbox" name="multi_groups[]" value="<?= (int)$pg['id'] ?>" class="multi-group-cb">
                                        <span style="font-family: monospace; background: #E8F5E9; color: #1B5E20; padding: 1px 5px; border-radius: 4px;">
                                            <?= htmlspecialchars(qr_group_code($pg['name'], $pg['id'], 0)) ?>
                                        </span>
                                        <span><?= htmlspecialchars($pg['name']) ?></span>
                                    </label>
                                    <div style="display: flex; align-items: center; gap: 4px;">
                                        <input type="number" name="multi_counts[<?= (int)$pg['id'] ?>]" value="50" min="1" max="2000" class="form-input multi-group-count" style="width: 80px; padding: 4px 8px; font-size: 12px;">
                                        <span style="font-size: 11px; color: var(--text-muted);">QR</span>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <!-- Opsional: Lokasi Default -->
                    <div style="margin-bottom: 14px;">
                        <label style="display: block; font-size: 13px; font-weight: 600; margin-bottom: 4px;">Lokasi Default (Opsional):</label>
                        <input type="text" name="default_location" list="datalistLocations" class="form-input" style="width: 100%;" placeholder="Kosongkan agar Global (bebas lokasi di lapangan)">
                        <div style="font-size: 11px; color: var(--text-muted); margin-top: 3px;">
                            Jika dikosongkan, QR bersifat <strong>Global Grup</strong> dan otomatis mengikuti lokasi saat diinput di lapangan.
                        </div>
                    </div>

                    <label style="display: flex; align-items: center; gap: 8px; font-size: 13px; font-weight: 600; background: #F8FAFC; padding: 10px 12px; border-radius: 8px; border: 1px solid var(--border-color); cursor: pointer;">
                        <input type="checkbox" name="auto_print" value="1" checked>
                        <span>Langsung buka halaman Cetak 4&times;4 cm setelah dibuat</span>
                    </label>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline" onclick="closeModal('generateModal')">Batal</button>
                    <button type="submit" class="btn btn-primary"><i class="fas fa-bolt"></i> Buat QR Blanko Sekarang</button>
                </div>
            </form>
        </div>
    </div>

    <!-- MODAL MASS EDIT QR (Batch & Single Edit) -->
    <div class="modal-overlay" id="massEditModal">
        <div class="modal-window" style="max-width: 560px;">
            <div class="modal-header">
                <h3 id="massEditModalTitle"><i class="fas fa-edit" style="color: #0284C7;"></i> Mass Edit QR Terpilih</h3>
                <button type="button" class="modal-close" onclick="closeModal('massEditModal')">&times;</button>
            </div>
            <form method="POST" action="qr_status.php" id="massEditForm">
                <input type="hidden" name="action" value="mass_edit_qr">
                <div id="massEditHiddenIds"></div>
                <div class="modal-body">
                    <div style="background: #F0F9FF; border: 1px solid #BAE6FD; color: #0369A1; padding: 10px 12px; border-radius: 8px; font-size: 12px; margin-bottom: 14px;">
                        <i class="fas fa-info-circle"></i> Mengedit <strong id="massEditCountText">0</strong> QR sekaligus. Biarkan kolom pada pilihan <em>"-- Tidak Diubah --"</em> jika tidak ingin mengubah atribut tersebut.
                    </div>

                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin-bottom: 12px;">
                        <div>
                            <label style="display: block; font-size: 12px; font-weight: 600; margin-bottom: 4px;">Pindahkan Group Project:</label>
                            <select name="edit_group_id" id="editGroupId" class="form-select" style="width: 100%;">
                                <option value="__KEEP__">-- Tidak Diubah --</option>
                                <?php foreach ($projectGroups as $pg): ?>
                                    <option value="<?= (int)$pg['id'] ?>">[<?= htmlspecialchars(qr_group_code($pg['name'], $pg['id'], 0)) ?>] <?= htmlspecialchars($pg['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label style="display: block; font-size: 12px; font-weight: 600; margin-bottom: 4px;">Ikatan Project:</label>
                            <select name="edit_project_id" id="editProjectId" class="form-select" style="width: 100%;">
                                <option value="__KEEP__">-- Tidak Diubah --</option>
                                <option value="0">Global Grup (0 - Bebas Project)</option>
                                <?php foreach ($projects as $p): ?>
                                    <option value="<?= (int)$p['projectId'] ?>">#<?= (int)$p['projectId'] ?> - <?= htmlspecialchars($p['locationName']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <div style="margin-bottom: 12px;">
                        <label style="display: block; font-size: 12px; font-weight: 600; margin-bottom: 4px;">Lokasi Tanam / Lokasi Blanko:</label>
                        <div style="display: flex; gap: 8px;">
                            <select name="edit_location_mode" id="editLocationMode" class="form-select" style="width: 185px;" onchange="document.getElementById('editLocationInputWrap').style.display = (this.value === 'set') ? 'block' : 'none';">
                                <option value="__KEEP__">-- Tidak Diubah --</option>
                                <option value="set">Ubah ke Lokasi...</option>
                                <option value="clear">Kosongkan (Global)</option>
                            </select>
                            <div id="editLocationInputWrap" style="flex: 1; display: none;">
                                <input type="text" name="edit_location" id="editLocationInput" list="datalistLocations" class="form-input" style="width: 100%;" placeholder="Ketik / pilih nama lokasi...">
                            </div>
                        </div>
                    </div>

                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin-bottom: 12px;">
                        <div>
                            <label style="display: block; font-size: 12px; font-weight: 600; margin-bottom: 4px;">Jenis Pohon (QR Terisi):</label>
                            <input type="text" name="edit_item_type" id="editItemType" list="datalistTreeTypes" class="form-input" style="width: 100%;" placeholder="-- Kosong = Tidak Diubah --">
                        </div>
                        <div>
                            <label style="display: block; font-size: 12px; font-weight: 600; margin-bottom: 4px;">Kondisi Pohon (QR Terisi):</label>
                            <select name="edit_condition" id="editCondition" class="form-select" style="width: 100%;">
                                <option value="__KEEP__">-- Tidak Diubah --</option>
                                <option value="Hidup">Hidup</option>
                                <option value="Merana">Merana</option>
                                <option value="Mati">Mati</option>
                            </select>
                        </div>
                    </div>

                    <div style="margin-bottom: 6px; padding: 10px 12px; background: #FFFBEB; border: 1px solid #FDE68A; border-radius: 8px;">
                        <label style="display: block; font-size: 12px; font-weight: 700; color: #92400E; margin-bottom: 4px;">Status QR / Reset Blanko:</label>
                        <select name="edit_status" id="editStatusSelect" class="form-select" style="width: 100%;" onchange="document.getElementById('resetGeoOptionWrap').style.display = (this.value === 'reset_unused') ? 'block' : 'none';">
                            <option value="__KEEP__">-- Tidak Diubah --</option>
                            <option value="reset_unused">Reset kembali menjadi Blanko Kosong (Unused)</option>
                        </select>
                        <div id="resetGeoOptionWrap" style="display: none; margin-top: 8px;">
                            <label style="display: flex; align-items: center; gap: 8px; font-size: 12px; color: #B45309; cursor: pointer;">
                                <input type="checkbox" name="delete_geotag_on_reset" value="1">
                                <span>Hapus juga data pohon (geotag) &amp; riwayat pemantauan yang terhubung pada QR tersebut</span>
                            </label>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline" onclick="closeModal('massEditModal')">Batal</button>
                    <button type="submit" class="btn btn-primary" style="background: #0284C7;"><i class="fas fa-save"></i> Simpan Perubahan Massal</button>
                </div>
            </form>
        </div>
    </div>

    <!-- MODAL MASS DELETE QR (Batch & Single Delete) -->
    <div class="modal-overlay" id="massDeleteModal">
        <div class="modal-window" style="max-width: 480px;">
            <div class="modal-header">
                <h3 id="massDeleteModalTitle" style="color: #DC2626;"><i class="fas fa-trash-alt"></i> Konfirmasi Hapus QR</h3>
                <button type="button" class="modal-close" onclick="closeModal('massDeleteModal')">&times;</button>
            </div>
            <form method="POST" action="qr_status.php" id="massDeleteForm">
                <input type="hidden" name="action" value="mass_delete_qr">
                <div id="massDeleteHiddenIds"></div>
                <div class="modal-body">
                    <p style="font-size: 13px; color: #334155; margin-top: 0;">
                        Anda akan menghapus <strong id="massDeleteCountText" style="color: #DC2626;">0</strong> kode QR dari database.
                    </p>
                    <div id="massDeleteUsedWarning" style="background: #FEF2F2; border: 1px solid #FECACA; padding: 12px; border-radius: 8px; margin-bottom: 12px;">
                        <div style="font-size: 12px; font-weight: 700; color: #991B1B; margin-bottom: 6px;">
                            <i class="fas fa-exclamation-triangle"></i> Opsi Data Pohon &amp; Pemantauan Terkait:
                        </div>
                        <label style="display: flex; align-items: flex-start; gap: 8px; font-size: 12px; color: #7F1D1D; cursor: pointer;">
                            <input type="checkbox" name="delete_linked_geotags" value="1" style="margin-top: 2px;">
                            <span>Hapus juga data pohon (Geotag + file foto) yang tertaut pada QR ini. <br><em style="color:#64748B;">(Jika tidak dicentang, hanya QR &amp; log monitoringnya yang dihapus sedangkan data Geotag pohon tetap tersimpan).</em></span>
                        </label>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline" onclick="closeModal('massDeleteModal')">Batal</button>
                    <button type="submit" class="btn btn-primary" style="background: #DC2626;"><i class="fas fa-trash-alt"></i> Ya, Hapus Permanen</button>
                </div>
            </form>
        </div>
    </div>

    <datalist id="datalistLocations">
        <?php foreach ($allLocations as $locItem): ?>
            <option value="<?= htmlspecialchars($locItem) ?>">
        <?php endforeach; ?>
    </datalist>
    <datalist id="datalistTreeTypes">
        <?php foreach ($allTreeTypes as $treeItem): ?>
            <option value="<?= htmlspecialchars($treeItem) ?>">
        <?php endforeach; ?>
    </datalist>

    <!-- MODAL 2: Riwayat Pemantauan Timeseries PUP -->
    <div class="modal-overlay" id="historyModal">
        <div class="modal-window">
            <div class="modal-header">
                <h3 id="historyModalTitle"><i class="fas fa-history" style="color: var(--accent-teal);"></i> Riwayat Pemantauan PUP</h3>
                <button type="button" class="modal-close" onclick="closeModal('historyModal')">&times;</button>
            </div>
            <div class="modal-body" id="historyModalBody">
                <div style="text-align: center; padding: 40px; color: var(--text-muted);">
                    <i class="fas fa-spinner fa-spin" style="font-size: 28px;"></i>
                    <p style="margin-top: 10px;">Memuat data time-series...</p>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline" id="btnPrintModalQr" onclick="printFromModal()">
                    <i class="fas fa-print"></i> Cetak QR 4&times;4 cm
                </button>
                <button type="button" class="btn btn-primary" onclick="closeModal('historyModal')">Tutup</button>
            </div>
        </div>
    </div>

    <!-- MODAL 3: Preview Single QR Code 4x4 cm -->
    <div class="modal-overlay" id="previewQrModal">
        <div class="modal-window" style="max-width: 400px; text-align: center;">
            <div class="modal-header">
                <h3 id="previewQrTitle"><i class="fas fa-qrcode"></i> Preview Kartu QR 4&times;4 cm</h3>
                <button type="button" class="modal-close" onclick="closeModal('previewQrModal')">&times;</button>
            </div>
            <div class="modal-body" style="padding: 24px; text-align: center; background: #F1F5F9;">
                <!-- Simulasi Kartu 4x4 cm -->
                <div style="width: 190px; height: 190px; margin: 0 auto; background: #FFFFFF; border: 2px dashed #475569; display: flex; flex-direction: column; justify-content: space-between; box-shadow: 0 8px 20px rgba(0,0,0,0.12); overflow: hidden; text-align: left;">
                    <div id="previewCardBanner" style="height: 32px; background: #1B5E20; color: #FFFFFF; display: flex; align-items: center; justify-content: space-between; padding: 0 8px; border-bottom: 1.5px solid #000;">
                        <span id="previewCardGrp" style="font-size: 10px; font-weight: 800; text-transform: uppercase; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 130px;">GROUP PROJECT</span>
                        <span id="previewCardGrpCode" style="background: #fff; color: #000; font-family: monospace; font-size: 10px; font-weight: 800; padding: 1px 5px; border-radius: 3px;">GRP</span>
                    </div>
                    <div style="flex: 1; display: flex; align-items: center; justify-content: center; padding: 4px; background: #fff;">
                        <div id="qrcodeDisplay" style="padding: 4px; border: 1px solid #0F172A; border-radius: 4px;"></div>
                    </div>
                    <div style="height: 40px; background: #F8FAFC; border-top: 1.5px solid #0F172A; padding: 3px 8px; display: flex; flex-direction: column; justify-content: center;">
                        <div style="display: flex; justify-content: space-between; align-items: baseline;">
                            <span id="previewCardTrack" style="font-family: monospace; font-size: 13px; font-weight: 800; color: #000;">GRP-00001</span>
                            <span id="previewCardId" style="font-family: monospace; font-size: 10px; font-weight: 700; background: #E2E8F0; padding: 0 4px; border-radius: 3px;">#1</span>
                        </div>
                        <div id="previewCardSub" style="font-size: 8px; font-weight: 700; color: #475569; text-transform: uppercase;">PROJECT #1 &bull; UKURAN 4&times;4 CM</div>
                    </div>
                </div>
                <div id="previewQrMeta" style="margin-top: 14px; font-size: 12px; font-weight: 600; color: #334155;"></div>
                <div style="font-size: 11px; color: var(--text-muted); margin-top: 4px;">Terorganisir per Group Project &bull; Siap cetak ukuran 4&times;4 cm.</div>
            </div>
            <div class="modal-footer" style="justify-content: center;">
                <button type="button" class="btn btn-primary" id="btnConfirmPrintSingle">
                    <i class="fas fa-print"></i> Cetak Kartu 4&times;4 cm
                </button>
            </div>
        </div>
    </div>

    <!-- MODAL 4: Lightbox Gambar Zoom -->
    <div class="modal-overlay" id="lightboxModal" onclick="closeModal('lightboxModal')">
        <div style="max-width: 90vw; max-height: 90vh; position: relative;">
            <img id="lightboxImg" src="" style="max-width: 90vw; max-height: 85vh; border-radius: 10px; box-shadow: 0 20px 40px rgba(0,0,0,0.5);">
            <div id="lightboxCaption" style="color: #fff; text-align: center; margin-top: 8px; font-size: 13px;"></div>
        </div>
    </div>

    <!-- JavaScript Interactions -->
    <script>
        // Modal Handlers
        function openGenerateModal() {
            const gSel = document.getElementById('genGroupIdSelect');
            if (gSel && gSel.value) filterProjectsByGroup(gSel.value);
            document.getElementById('generateModal').classList.add('active');
        }
        function closeModal(id) {
            document.getElementById(id).classList.remove('active');
        }
        function switchCreateMode(mode) {
            document.getElementById('createModeInput').value = mode;
            const singlePane = document.getElementById('createSinglePane');
            const multiPane  = document.getElementById('createMultiPane');
            const btnSingle  = document.getElementById('tabBtnSingle');
            const btnMulti   = document.getElementById('tabBtnMulti');
            if (mode === 'multi') {
                singlePane.style.display = 'none';
                multiPane.style.display  = 'block';
                btnMulti.style.background = 'var(--primary)';
                btnMulti.style.color      = '#fff';
                btnSingle.style.background = 'transparent';
                btnSingle.style.color      = '#475569';
            } else {
                singlePane.style.display = 'block';
                multiPane.style.display  = 'none';
                btnSingle.style.background = 'var(--primary)';
                btnSingle.style.color      = '#fff';
                btnMulti.style.background  = 'transparent';
                btnMulti.style.color       = '#475569';
            }
        }
        function toggleAllMultiGroups(check) {
            const defVal = parseInt(document.getElementById('multiFillAllCount').value || '50', 10);
            document.querySelectorAll('.multi-group-cb').forEach(cb => { cb.checked = check; });
            if (check && defVal > 0) {
                document.querySelectorAll('.multi-group-count').forEach(inp => { inp.value = defVal; });
            }
        }
        function filterProjectsByGroup(groupId) {
            const pSel = document.getElementById('genProjectIdSelect');
            if (!pSel) return;
            let firstMatch = '';
            Array.from(pSel.options).forEach(opt => {
                if (!opt.value) return;
                const pGid = opt.getAttribute('data-group-id') || '0';
                const show = (!groupId || pGid === String(groupId));
                opt.style.display = show ? '' : 'none';
                if (show && !firstMatch) firstMatch = opt.value;
            });
            if (groupId && firstMatch) {
                pSel.value = firstMatch;
            }
        }

        // Close modal on ESC key
        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                document.querySelectorAll('.modal-overlay.active').forEach(m => m.classList.remove('active'));
            }
        });

        // Daftar seluruh ID QR di database yang sesuai filter aktif (mendukung 13.000+ QR lintas halaman)
        const allFilteredIds       = <?= json_encode($allFilteredIds) ?>;
        const allFilteredUnusedIds = <?= json_encode($allFilteredUnusedIds) ?>;
        const allFilteredUsedIds   = <?= json_encode($allFilteredUsedIds) ?>;
        const selectedQrIdsSet     = new Set();

        function syncCheckboxesFromSet() {
            const visibleCbs = [];
            document.querySelectorAll('.qr-row').forEach(r => {
                const cb = r.querySelector('.row-checkbox');
                if (!cb) return;
                const id = parseInt(cb.value, 10);
                cb.checked = selectedQrIdsSet.has(id);
                if (r.style.display !== 'none') visibleCbs.push(cb);
            });
            const master = document.getElementById('checkMaster');
            if (master) {
                master.checked = visibleCbs.length > 0 && visibleCbs.every(c => c.checked);
            }
        }

        function onRowCheckboxChanged(cb) {
            const id = parseInt(cb.value, 10);
            if (!id) return;
            if (cb.checked) selectedQrIdsSet.add(id);
            else selectedQrIdsSet.delete(id);
            updateSelectedCount();
        }

        // Toggle Selection
        function toggleMaster(checked) {
            const liveQuery = (document.getElementById('liveSearchInput') ? document.getElementById('liveSearchInput').value : '').trim();
            if (!liveQuery) {
                selectedQrIdsSet.clear();
                if (checked) {
                    allFilteredIds.forEach(id => selectedQrIdsSet.add(id));
                }
                syncCheckboxesFromSet();
                updateSelectedCount();
                return;
            }
            const visibleRows = Array.from(document.querySelectorAll('.qr-row')).filter(r => r.style.display !== 'none');
            visibleRows.forEach(row => {
                const cb = row.querySelector('.row-checkbox');
                if (cb) {
                    cb.checked = checked;
                    const id = parseInt(cb.value, 10);
                    if (checked) selectedQrIdsSet.add(id);
                    else selectedQrIdsSet.delete(id);
                }
            });
            updateSelectedCount();
        }

        function toggleSelection(type) {
            if (type === 'all') {
                selectedQrIdsSet.clear();
                allFilteredIds.forEach(id => selectedQrIdsSet.add(id));
            } else if (type === 'page') {
                selectedQrIdsSet.clear();
                document.querySelectorAll('.qr-row').forEach(r => {
                    if (r.style.display === 'none') return;
                    const cb = r.querySelector('.row-checkbox');
                    if (cb) selectedQrIdsSet.add(parseInt(cb.value, 10));
                });
            } else if (type === 'unused') {
                selectedQrIdsSet.clear();
                allFilteredUnusedIds.forEach(id => selectedQrIdsSet.add(id));
            } else if (type === 'used') {
                selectedQrIdsSet.clear();
                allFilteredUsedIds.forEach(id => selectedQrIdsSet.add(id));
            } else if (type === 'none') {
                selectedQrIdsSet.clear();
            }
            syncCheckboxesFromSet();
            updateSelectedCount();
        }

        function selectByIdRange() {
            const s = parseInt(document.getElementById('rangeIdStart').value || '0', 10);
            const e = parseInt(document.getElementById('rangeIdEnd').value || '0', 10);
            if (!s && !e) return;
            const minId = Math.min(s || e, e || s);
            const maxId = Math.max(s || e, e || s);
            selectedQrIdsSet.clear();
            allFilteredIds.forEach(qid => {
                if (qid >= minId && qid <= maxId) {
                    selectedQrIdsSet.add(qid);
                }
            });
            syncCheckboxesFromSet();
            updateSelectedCount();
        }

        function selectBySeqRange() {
            const s = parseInt(document.getElementById('rangeSeqStart').value || '0', 10);
            const e = parseInt(document.getElementById('rangeSeqEnd').value || '0', 10);
            if (!s && !e) return;
            const minSeq = Math.max(1, Math.min(s || e, e || s));
            const maxSeq = Math.min(allFilteredIds.length, Math.max(s || e, e || s));
            selectedQrIdsSet.clear();
            for (let i = minSeq - 1; i < maxSeq; i++) {
                if (allFilteredIds[i]) selectedQrIdsSet.add(allFilteredIds[i]);
            }
            syncCheckboxesFromSet();
            updateSelectedCount();
        }

        function getSelectedQrIds() {
            // Sinkronkan juga jika ada checkbox yang diklik manual
            document.querySelectorAll('.row-checkbox').forEach(cb => {
                const id = parseInt(cb.value, 10);
                if (cb.checked) selectedQrIdsSet.add(id);
            });
            return Array.from(selectedQrIdsSet).filter(n => n > 0);
        }

        function prepareBatchPrintSubmit(e) {
            const ids = getSelectedQrIds();
            if (!ids.length) {
                e.preventDefault();
                Swal.fire('Perhatian', 'Pilih minimal 1 QR terlebih dahulu.', 'warning');
                return false;
            }
            document.getElementById('batchPrintIdsJson').value = JSON.stringify(ids);
            // Nonaktifkan name pada ribuan checkbox baris agar tidak terpotong batas max_input_vars PHP
            document.querySelectorAll('.row-checkbox').forEach(cb => cb.removeAttribute('name'));
            return true;
        }

        function updateSelectedCount() {
            // Sinkronkan perubahan manual dari checkbox baris pada halaman aktif
            document.querySelectorAll('.row-checkbox').forEach(cb => {
                const id = parseInt(cb.value, 10);
                if (!id) return;
                if (cb.checked) selectedQrIdsSet.add(id);
                else selectedQrIdsSet.delete(id);
            });
            const checked = selectedQrIdsSet.size;
            const fmtChecked = checked.toLocaleString('id-ID');
            const badge = document.getElementById('selectedCountBadge');
            const btnPrint = document.getElementById('btnPrintSelected');
            const btnEdit  = document.getElementById('btnMassEditSelected');
            const btnDel   = document.getElementById('btnMassDeleteSelected');
            
            badge.textContent = fmtChecked + ' terpilih';
            if (checked > 0) {
                btnPrint.removeAttribute('disabled');
                btnPrint.innerHTML = '<i class="fas fa-print"></i> Cetak / Export (' + fmtChecked + ') QR';
                btnEdit.removeAttribute('disabled');
                btnEdit.innerHTML = '<i class="fas fa-edit"></i> Mass Edit (' + fmtChecked + ')';
                btnDel.removeAttribute('disabled');
                btnDel.innerHTML = '<i class="fas fa-trash-alt"></i> Mass Delete (' + fmtChecked + ')';
            } else {
                btnPrint.setAttribute('disabled', 'true');
                btnPrint.innerHTML = '<i class="fas fa-print"></i> Cetak Label 4&times;4 cm Terpilih';
                btnEdit.setAttribute('disabled', 'true');
                btnEdit.innerHTML = '<i class="fas fa-edit"></i> Mass Edit QR';
                btnDel.setAttribute('disabled', 'true');
                btnDel.innerHTML = '<i class="fas fa-trash-alt"></i> Mass Delete QR';
            }
        }

        function populateHiddenIds(containerId, ids) {
            const wrap = document.getElementById(containerId);
            wrap.innerHTML = '';
            const jsonInp = document.createElement('input');
            jsonInp.type = 'hidden';
            jsonInp.name = 'qr_ids_json';
            jsonInp.value = JSON.stringify(ids);
            wrap.appendChild(jsonInp);
        }

        function resetMassEditFields() {
            document.getElementById('editGroupId').value = '__KEEP__';
            document.getElementById('editProjectId').value = '__KEEP__';
            document.getElementById('editLocationMode').value = '__KEEP__';
            document.getElementById('editLocationInputWrap').style.display = 'none';
            document.getElementById('editLocationInput').value = '';
            document.getElementById('editItemType').value = '';
            document.getElementById('editCondition').value = '__KEEP__';
            document.getElementById('editStatusSelect').value = '__KEEP__';
            document.getElementById('resetGeoOptionWrap').style.display = 'none';
        }

        function openMassEditModal() {
            const ids = getSelectedQrIds();
            if (!ids.length) return;
            resetMassEditFields();
            populateHiddenIds('massEditHiddenIds', ids);
            document.getElementById('massEditModalTitle').innerHTML = '<i class="fas fa-edit" style="color: #0284C7;"></i> Mass Edit (' + ids.length + ' QR Terpilih)';
            document.getElementById('massEditCountText').textContent = ids.length;
            document.getElementById('massEditModal').classList.add('active');
        }

        function openSingleEditModal(qrId) {
            resetMassEditFields();
            populateHiddenIds('massEditHiddenIds', [qrId]);
            document.getElementById('massEditModalTitle').innerHTML = '<i class="fas fa-edit" style="color: #0284C7;"></i> Edit QR #' + qrId;
            document.getElementById('massEditCountText').textContent = '1 (QR #' + qrId + ')';
            const row = document.querySelector('.qr-row[data-qr-id="' + qrId + '"]');
            if (row) {
                const gid  = row.getAttribute('data-group-id') || '';
                const pid  = row.getAttribute('data-project-id') || '';
                const loc  = row.getAttribute('data-location') || '';
                const item = row.getAttribute('data-item-type') || '';
                const cond = row.getAttribute('data-cond') || '';
                if (gid && gid !== '0') document.getElementById('editGroupId').value = gid;
                if (pid !== '') document.getElementById('editProjectId').value = pid;
                if (loc !== '') {
                    document.getElementById('editLocationMode').value = 'set';
                    document.getElementById('editLocationInputWrap').style.display = 'block';
                    document.getElementById('editLocationInput').value = loc;
                }
                if (item !== '') document.getElementById('editItemType').value = item;
                if (cond !== '') document.getElementById('editCondition').value = cond;
            }
            document.getElementById('massEditModal').classList.add('active');
        }

        function openMassDeleteModal() {
            const ids = getSelectedQrIds();
            if (!ids.length) return;
            populateHiddenIds('massDeleteHiddenIds', ids);
            document.getElementById('massDeleteModalTitle').innerHTML = '<i class="fas fa-trash-alt"></i> Mass Delete (' + ids.length + ' QR Terpilih)';
            document.getElementById('massDeleteCountText').textContent = ids.length + ' QR Terpilih';
            document.getElementById('massDeleteModal').classList.add('active');
        }

        function openSingleDeleteModal(qrId, trackCode, status) {
            populateHiddenIds('massDeleteHiddenIds', [qrId]);
            document.getElementById('massDeleteModalTitle').innerHTML = '<i class="fas fa-trash-alt"></i> Hapus QR ' + esc(trackCode);
            document.getElementById('massDeleteCountText').textContent = '1 QR (' + trackCode + ' / ID #' + qrId + ')';
            document.getElementById('massDeleteModal').classList.add('active');
        }

        // Single Print Form Submit
        function printSingleBlank(qrId) {
            const form = document.createElement('form');
            form.method = 'POST';
            form.action = 'print_qr.php';
            form.target = '_blank';
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'qr_blank_ids[]';
            input.value = qrId;
            form.appendChild(input);
            document.body.appendChild(form);
            form.submit();
            document.body.removeChild(form);
        }

        let activeModalQrId = null;
        function printFromModal() {
            if (activeModalQrId) {
                printSingleBlank(activeModalQrId);
            }
        }

        // Live Search in Table
        function filterTableLive() {
            const query = document.getElementById('liveSearchInput').value.toLowerCase().trim();
            const rows = document.querySelectorAll('.qr-row');
            rows.forEach(row => {
                const text = row.innerText.toLowerCase();
                row.style.display = text.includes(query) ? '' : 'none';
            });
            updateSelectedCount();
        }

        // Preview QR Modal (Simulasi 4x4 cm Berbasis Group Project)
        let qrcodeObj = null;
        function previewQrCode(id, projectId, groupId, token, grpName, grpCode, trackCode) {
            grpName = grpName || ('Project #' + projectId);
            grpCode = grpCode || ('PRJ' + projectId);
            trackCode = trackCode || (grpCode + '-' + String(id).padStart(5, '0'));

            document.getElementById('previewQrTitle').innerHTML = '<i class="fas fa-qrcode"></i> Preview Label 4&times;4 cm (' + esc(trackCode) + ')';
            document.getElementById('previewCardGrp').textContent = grpName;
            document.getElementById('previewCardGrpCode').textContent = grpCode;
            document.getElementById('previewCardTrack').textContent = trackCode;
            document.getElementById('previewCardId').textContent = '#' + id;
            document.getElementById('previewCardSub').textContent = 'PROJECT #' + projectId + ' • GROUP PROJECT';
            document.getElementById('previewQrMeta').textContent = 'Group Project: ' + grpName + ' • Kode: ' + trackCode;
            
            const btn = document.getElementById('btnConfirmPrintSingle');
            btn.onclick = function() { printSingleBlank(id); };

            const qrContainer = document.getElementById('qrcodeDisplay');
            qrContainer.innerHTML = '';
            
            // Format QR mengikat serverId + projectId + groupId + token HMAC
            const payloadObj = {
                serverId: id,
                projectId: projectId
            };
            if (groupId > 0) payloadObj.groupId = groupId;
            if (token) payloadObj.t = token;

            qrcodeObj = new QRCode(qrContainer, {
                text: JSON.stringify(payloadObj),
                width: 96,
                height: 96,
                colorDark: "#000000",
                colorLight: "#FFFFFF",
                correctLevel: QRCode.CorrectLevel.M
            });

            document.getElementById('previewQrModal').classList.add('active');
        }

        // Lightbox
        function openLightbox(url, title) {
            document.getElementById('lightboxImg').src = url;
            document.getElementById('lightboxCaption').textContent = title || '';
            document.getElementById('lightboxModal').classList.add('active');
        }

        // Helper escape HTML
        function esc(s) {
            const d = document.createElement('div');
            d.textContent = s == null ? '' : s;
            return d.innerHTML;
        }

        // Grafik pertumbuhan (SVG): titik data kronologis, satu garis per ukuran
        function buildGrowthChart(points) {
            const W = 640, H = 220, L = 44, R = 16, T = 18, B = 34;
            const series = [
                { key: 'h', label: 'Tinggi (cm)', color: '#2E7D32' },
                { key: 'd', label: 'Diameter (cm)', color: '#1976D2' }
            ];
            const valid = points.filter(p => p.t && (p.h != null || p.d != null));
            if (valid.length < 2) {
                return '<div style="font-size:12px;color:var(--text-muted);margin-bottom:16px;">Grafik muncul setelah minimal 2 data ukuran tercatat.</div>';
            }
            const times = valid.map(p => new Date(p.t).getTime());
            const tMin = Math.min(...times), tMax = Math.max(...times);
            const tSpan = (tMax - tMin) || 1;
            const xs = t => L + ((new Date(t).getTime() - tMin) / tSpan) * (W - L - R);

            let svg = '<svg viewBox="0 0 ' + W + ' ' + H + '" style="width:100%;height:auto;background:#fff;border:1px solid var(--border-color);border-radius:10px;">';
            svg += '<line x1="' + L + '" y1="' + (H - B) + '" x2="' + (W - R) + '" y2="' + (H - B) + '" stroke="#CBD5E1"/>';
            svg += '<line x1="' + L + '" y1="' + T + '" x2="' + L + '" y2="' + (H - B) + '" stroke="#CBD5E1"/>';
            svg += '<text x="' + L + '" y="' + (H - 12) + '" font-size="10" fill="#64748B">' + esc(valid[0].t.split('T')[0]) + '</text>';
            svg += '<text x="' + (W - R) + '" y="' + (H - 12) + '" font-size="10" fill="#64748B" text-anchor="end">' + esc(valid[valid.length - 1].t.split('T')[0]) + '</text>';

            let legend = '';
            series.forEach((s, si) => {
                const pts = valid.filter(p => p[s.key] != null);
                if (!pts.length) return;
                const vMax = Math.max(...pts.map(p => p[s.key])) * 1.1 || 1;
                const ys = v => (H - B) - (v / vMax) * (H - B - T);
                if (si === 0) {
                    svg += '<text x="' + (L - 6) + '" y="' + (T + 4) + '" font-size="10" fill="#64748B" text-anchor="end">' + Math.round(vMax) + '</text>';
                    svg += '<text x="' + (L - 6) + '" y="' + (H - B) + '" font-size="10" fill="#64748B" text-anchor="end">0</text>';
                }
                const path = pts.map((p, i) => (i ? 'L' : 'M') + xs(p.t).toFixed(1) + ' ' + ys(p[s.key]).toFixed(1)).join(' ');
                svg += '<path d="' + path + '" fill="none" stroke="' + s.color + '" stroke-width="2"/>';
                pts.forEach(p => {
                    const cx = xs(p.t).toFixed(1), cy = ys(p[s.key]).toFixed(1);
                    svg += '<circle cx="' + cx + '" cy="' + cy + '" r="3.5" fill="' + s.color + '"><title>' + esc(s.label + ': ' + p[s.key] + ' \u2022 ' + p.t.split('T')[0]) + '</title></circle>';
                });
                legend += '<span style="display:inline-flex;align-items:center;gap:5px;margin-right:14px;"><i style="width:12px;height:3px;background:' + s.color + ';display:inline-block;"></i>' + s.label + (si === 0 ? '' : ' (skala sendiri)') + '</span>';
            });
            svg += '</svg>';
            return '<div style="margin-bottom:18px;">' + svg + '<div style="font-size:11px;color:var(--text-muted);margin-top:6px;">' + legend + '</div></div>';
        }

        function fmtNum(v) {
            if (v == null || v === '') return null;
            const n = parseFloat(v);
            return isNaN(n) ? null : (n % 1 === 0 ? n.toFixed(0) : n.toFixed(1));
        }

        // Show Timeseries History Modal
        async function showHistory(id) {
            activeModalQrId = id;
            const modal = document.getElementById('historyModal');
            const title = document.getElementById('historyModalTitle');
            const body = document.getElementById('historyModalBody');
            
            title.innerHTML = '<i class="fas fa-history" style="color: var(--accent-teal);"></i> Riwayat Pemantauan PUP - QR #' + id;
            body.innerHTML = '<div style="text-align:center;padding:40px;color:var(--text-muted);"><i class="fas fa-spinner fa-spin" style="font-size:28px;"></i><p style="margin-top:10px;">Mengambil data rekam jejak...</p></div>';
            modal.classList.add('active');

            try {
                const res = await (await fetch('qr_status.php?history=' + id)).json();
                if (!res.success) throw new Error("Gagal mengambil data");

                const tree = res.tree || {};
                const logs = res.data || [];

                let html = '';

                // Header Card Identitas Pohon
                html += '<div class="tree-header-card">' +
                    '<div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:10px;">' +
                        '<div>' +
                            '<div style="font-size:11px;text-transform:uppercase;letter-spacing:0.5px;opacity:0.8;">IDENTITAS POHON (PLOT UKUR PERMANEN)</div>' +
                            '<div style="font-size:18px;font-weight:700;margin:2px 0;">' + esc(tree.itemType || 'Bibit Belum Teridentifikasi') + '</div>' +
                            '<div style="font-size:12px;opacity:0.9;"><i class="fas fa-map-marker-alt"></i> ' + esc(tree.locationName || '-') + ' • Project #' + esc(tree.projectId) + ' ' + (tree.activityName ? '(' + esc(tree.activityName) + ')' : '') + '</div>' +
                        '</div>' +
                        '<div style="text-align:right;">' +
                            '<span class="badge" style="background:#fff;color:var(--primary);font-size:12px;"><i class="fas fa-check-circle"></i> ' + esc(tree.current_condition || 'Hidup') + '</span>' +
                            '<div style="font-size:11px;margin-top:4px;opacity:0.85;">Ditanam: ' + esc(tree.planted_at ? tree.planted_at.split('T')[0] : '-') + '</div>' +
                        '</div>' +
                    '</div>';

                if (tree.latitude && tree.longitude) {
                    html += '<div style="margin-top:10px;font-size:11px;background:rgba(255,255,255,0.7);padding:6px 10px;border-radius:6px;display:inline-block;">' +
                        '<i class="fas fa-compass"></i> Koordinat Tetap: <b>' + parseFloat(tree.latitude).toFixed(6) + ', ' + parseFloat(tree.longitude).toFixed(6) + '</b>' +
                    '</div>';
                }
                html += '</div>';

                // Riwayat Pemantauan Timeseries
                html += '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;">' +
                    '<h4 style="margin:0;font-size:15px;color:var(--text-dark);"><i class="fas fa-chart-line"></i> Rekam Jejak Pertumbuhan (' + logs.length + ' Sesi)</h4>' +
                    '<span style="font-size:12px;color:var(--text-muted);">Diperbarui berkala per 3 bulan</span>' +
                '</div>';

                if (!logs.length) {
                    html += '<div style="background:#F8FAFC;border:1px dashed #CBD5E1;border-radius:10px;padding:30px;text-align:center;color:var(--text-muted);">' +
                        '<i class="fas fa-info-circle" style="font-size:24px;color:#94A3B8;margin-bottom:8px;display:block;"></i>' +
                        'Belum ada catatan pemantauan berkala lanjutan.<br>' +
                        '<span style="font-size:12px;">Data di atas adalah rekaman pertama saat bibit didaftarkan di lapangan.</span>' +
                    '</div>';
                } else {
                    // Grafik pertumbuhan: logs sudah mencakup Sesi #1 (Tanam Awal) + sesi lanjutan, urut waktu
                    const chartPoints = [];
                    const hasInitialInLogs = logs.some(l => l.isInitial);
                    if (!hasInitialInLogs && tree.planted_at) {
                        chartPoints.push({ t: tree.planted_at, h: tree.initial_height != null ? parseFloat(tree.initial_height) : null, d: tree.initial_diameter != null ? parseFloat(tree.initial_diameter) : null });
                    }
                    logs.slice().reverse().forEach(l => chartPoints.push({ t: l.timestamp, h: l.heightCm != null ? parseFloat(l.heightCm) : null, d: l.diameterCm != null ? parseFloat(l.diameterCm) : null }));
                    html += buildGrowthChart(chartPoints);

                    html += '<div class="timeline">';
                    logs.forEach((log, idx) => {
                        const sessionNo = logs.length - idx;
                        const isFirst = Boolean(log.isInitial) || sessionNo === 1;
                        const sessionLabel = isFirst ? ('Sesi #' + sessionNo + ' • Pemantauan Pertama (Tanam Awal)') : ('Sesi #' + sessionNo);
                        const sessionBg = isFirst ? 'background:#DCFCE7;color:#166534;border:1px solid #86EFAC;' : 'background:#E2E8F0;color:#334155;';
                        const dateOnly = log.timestamp ? log.timestamp.split('T')[0] : '-';
                        const condClass = (log.condition === 'Hidup') ? 'badge-hidup' : ((log.condition === 'Merana') ? 'badge-merana' : 'badge-mati');
                        
                        html += '<div class="timeline-item">' +
                            '<div class="timeline-dot"></div>' +
                            '<div class="timeline-card">' +
                                '<div class="timeline-top">' +
                                    '<div class="timeline-date">' +
                                        '<span style="' + sessionBg + 'padding:2px 8px;border-radius:6px;font-size:11px;font-weight:700;">' + sessionLabel + '</span>' +
                                        '<span>' + esc(dateOnly) + '</span>' +
                                        '<span style="font-size:11px;color:#94A3B8;font-weight:normal;">' + esc(log.timestamp && log.timestamp.includes('T') ? log.timestamp.split('T')[1].split('.')[0] : '') + '</span>' +
                                    '</div>' +
                                    '<div><span class="badge ' + condClass + '">' + esc(log.condition || '-') + '</span></div>' +
                                '</div>';

                        const hTxt = fmtNum(log.heightCm), dTxt = fmtNum(log.diameterCm);
                        if (hTxt || dTxt) {
                            html += '<div style="font-size:13px;font-weight:600;color:var(--accent-teal);margin:4px 0;"><i class="fas fa-ruler-vertical"></i> ' +
                                [hTxt ? 'Tinggi ' + hTxt + ' cm' : '', dTxt ? 'Diameter ' + dTxt + ' cm' : ''].filter(Boolean).join(' &bull; ') + '</div>';
                        }

                        if (log.details && log.details.trim() !== '') {
                            html += '<div class="timeline-details">' +
                                '<strong>Catatan Pertumbuhan:</strong> ' + esc(log.details) +
                            '</div>';
                        } else {
                            html += '<div style="font-size:12px;color:#94A3B8;font-style:italic;margin:4px 0;">Tidak ada catatan tambahan</div>';
                        }

                        html += '<div class="timeline-footer">' +
                            '<div>' +
                                (log.officerName ? '<i class="fas fa-user"></i> ' + esc(log.officerName) + ' &nbsp;' : '') +
                                (log.deviceId ? '<i class="fas fa-mobile-alt"></i> Surveyor ID: ' + esc(log.deviceId) : '') +
                            '</div>';

                        if (log.photoUrl) {
                            html += '<div>' +
                                '<img src="' + esc(log.photoUrl) + '" class="timeline-img" onclick="openLightbox(\'' + esc(log.photoUrl) + '\', \'Foto Pemantauan #' + sessionNo + ' - ' + esc(dateOnly) + '\')" title="Klik untuk memperbesar">' +
                            '</div>';
                        }

                        html += '</div>' +
                            '</div>' +
                        '</div>';
                    });
                    html += '</div>';
                }

                body.innerHTML = html;
            } catch (err) {
                body.innerHTML = '<div style="padding:30px;text-align:center;color:#EF4444;"><i class="fas fa-exclamation-triangle" style="font-size:24px;"></i><p>Gagal memuat data riwayat pemantauan: ' + esc(err.message) + '</p></div>';
            }
        }
    </script>

    <!-- SweetAlert Flash Feedback -->
    <?php if ($swalSuccess): ?>
        <script>
            Swal.fire({
                icon: 'success',
                title: 'Berhasil!',
                text: '<?= addslashes($swalSuccess) ?>',
                confirmButtonColor: '#2E7D32',
                timer: 3500
            });
        </script>
    <?php endif; ?>
    <?php if ($swalError): ?>
        <script>
            Swal.fire({
                icon: 'error',
                title: 'Perhatian',
                text: '<?= addslashes($swalError) ?>',
                confirmButtonColor: '#2E7D32'
            });
        </script>
    <?php endif; ?>

</body>
</html>
