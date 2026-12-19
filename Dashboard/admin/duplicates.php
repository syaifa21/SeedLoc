<?php
// duplicates.php - Pusat Duplikat: temukan & bersihkan data/file duplikat dengan cepat DAN aman.
//
// Cepat : satu query GROUP BY per jenis duplikat + rekomendasi "yang dipertahankan" otomatis
//         per grup. Admin cukup koreksi pengecualian lalu klik satu tombol.
// Aman  : (1) server memastikan penyimpan (keeper) tiap grup masih ada sebelum menghapus,
//         (2) data kunci (terhubung QR / punya monitoring / file masih dipakai) tidak pernah dihapus,
//         (3) semua yang dihapus masuk "tempat sampah" 30 hari dan bisa diurungkan 1 klik.
require_once 'config.php';
require_once 'functions.php';
require_auth();

if (!function_exists('qr_ensure_measure_columns')) {
    die("File api/qr_helper.php tidak ditemukan / belum versi terbaru. Upload ulang folder api.");
}
qr_ensure_schema($pdo);
qr_ensure_measure_columns($pdo);
set_time_limit(180);

function dup_json($data, $code = 200)
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data);
    exit;
}

$uploadDir = (isset($photo_dir) && $photo_dir) ? $photo_dir : '';
const DUP_TRASH_DAYS = 30;

// ----------------------------------------------------------------- tempat sampah
$pdo->exec("CREATE TABLE IF NOT EXISTS dup_trash (
    id INT AUTO_INCREMENT PRIMARY KEY,
    batch VARCHAR(32) NOT NULL,
    kind CHAR(1) NOT NULL,
    orig_id VARCHAR(255) NOT NULL,
    row_json LONGTEXT NULL,
    deleted_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    restored TINYINT(1) NOT NULL DEFAULT 0,
    KEY idx_trash_batch (batch)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

function dup_trash_dir($uploadDir, $batch)
{
    return $uploadDir . '_trash' . DIRECTORY_SEPARATOR . $batch . DIRECTORY_SEPARATOR;
}

function dup_purge_trash(PDO $pdo, $uploadDir)
{
    $st = $pdo->prepare("SELECT DISTINCT batch FROM dup_trash WHERE deleted_at < DATE_SUB(NOW(), INTERVAL " . DUP_TRASH_DAYS . " DAY)");
    $st->execute();
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $batch) {
        $dir = dup_trash_dir($uploadDir, $batch);
        if ($uploadDir !== '' && is_dir($dir)) {
            foreach (glob($dir . '*') ?: [] as $f) @unlink($f);
            @rmdir($dir);
        }
        $pdo->prepare("DELETE FROM dup_trash WHERE batch = ?")->execute([$batch]);
    }
}

/** Basename dari photoPath (bisa URL penuh atau path relatif). */
function dup_base($path)
{
    return basename(parse_url((string) $path, PHP_URL_PATH) ?: (string) $path);
}

function dup_referenced_set(PDO $pdo)
{
    $set = [];
    foreach (['geotags', 'monitoring_logs'] as $t) {
        $st = $pdo->query("SELECT photoPath FROM `$t` WHERE photoPath IS NOT NULL AND photoPath <> ''");
        while ($p = $st->fetchColumn()) {
            $set[dup_base($p)] = true;
        }
    }
    return $set;
}

function dup_is_referenced(PDO $pdo, $basename)
{
    foreach (['geotags', 'monitoring_logs'] as $t) {
        $st = $pdo->prepare("SELECT COUNT(*) FROM `$t` WHERE photoPath LIKE ?");
        $st->execute(['%' . str_replace(['%', '_'], ['\\%', '\\_'], $basename)]);
        if ((int) $st->fetchColumn() > 0) {
            return true;
        }
    }
    return false;
}

function dup_chunk_fetch(PDO $pdo, $sqlTpl, array $ids)
{
    $out = [];
    foreach (array_chunk(array_values(array_unique(array_map('intval', $ids))), 500) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        $st = $pdo->prepare(str_replace('{IN}', $ph, $sqlTpl));
        $st->execute($chunk);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int) $r['id']] = $r;
        }
    }
    return $out;
}

function dup_geotag_items(PDO $pdo, array $ids, $photoBase)
{
    $rows = dup_chunk_fetch($pdo, "SELECT g.id, g.projectId, g.itemType, g.locationName, g.timestamp, g.`condition`, g.deviceId, g.photoPath,
            (SELECT qb.id FROM qr_blanks qb WHERE qb.geotagId = g.id LIMIT 1) AS qrId,
            (SELECT COUNT(*) FROM monitoring_logs m WHERE m.geotagId = g.id) AS monCount
        FROM geotags g WHERE g.id IN ({IN})", $ids);
    $items = [];
    foreach ($ids as $id) {
        $r = $rows[(int) $id] ?? null;
        if (!$r) {
            continue;
        }
        $locked = '';
        if ($r['qrId'] !== null) {
            $locked = 'Terhubung ke QR #' . $r['qrId'];
        } elseif ((int) $r['monCount'] > 0) {
            $locked = 'Punya ' . $r['monCount'] . ' riwayat monitoring';
        }
        $items[] = [
            'kind' => 'g', 'id' => (string) $r['id'],
            'title' => '#' . $r['id'] . ' ' . ($r['itemType'] ?: '-'),
            'sub' => 'Project #' . $r['projectId'] . ' | ' . ($r['locationName'] ?: '-') . ' | ' . $r['condition'] . ' | ' . $r['timestamp'] . ' | ' . ($r['deviceId'] ?: '-'),
            'photo' => $r['photoPath'] ? get_photo_url($r['photoPath'], $photoBase) : '',
            'locked' => $locked,
            'score' => ($locked ? 1000 : 0) + ($r['photoPath'] ? 100 : 0),
        ];
    }
    return $items;
}

function dup_log_items(PDO $pdo, array $ids, $photoBase)
{
    $rows = dup_chunk_fetch($pdo, "SELECT id, qrId, projectId, timestamp, `condition`, heightCm, diameterCm, officerName, deviceId, photoPath
        FROM monitoring_logs WHERE id IN ({IN})", $ids);
    $items = [];
    foreach ($ids as $id) {
        $r = $rows[(int) $id] ?? null;
        if (!$r) {
            continue;
        }
        $size = [];
        if ($r['heightCm'] !== null) $size[] = 'T ' . (float) $r['heightCm'] . ' cm';
        if ($r['diameterCm'] !== null) $size[] = 'D ' . (float) $r['diameterCm'] . ' cm';
        $items[] = [
            'kind' => 'm', 'id' => (string) $r['id'],
            'title' => 'Monitoring M-' . $r['id'] . ' (QR #' . $r['qrId'] . ')',
            'sub' => $r['timestamp'] . ' | ' . $r['condition'] . ($size ? ' | ' . implode(', ', $size) : '') . ' | ' . ($r['officerName'] ?: ($r['deviceId'] ?: '-')),
            'photo' => $r['photoPath'] ? get_photo_url($r['photoPath'], $photoBase) : '',
            'locked' => '',
            'score' => ($r['photoPath'] ? 100 : 0) + ($size ? 20 : 0) + ($r['officerName'] ? 10 : 0),
        ];
    }
    return $items;
}

/** Rekomendasi penyimpan: skor terlengkap, seri -> yang pertama (tertua). Menandai item 'keep'. */
function dup_finalize_groups(array $groups)
{
    $out = [];
    foreach ($groups as $g) {
        if (count($g['items']) < 2) {
            continue;
        }
        $best = 0;
        foreach ($g['items'] as $i => $it) {
            if ($it['score'] > $g['items'][$best]['score']) {
                $best = $i;
            }
        }
        foreach ($g['items'] as $i => &$it) {
            $it['keep'] = ($i === $best);
            unset($it['score']);
        }
        unset($it);
        $out[] = $g;
    }
    return $out;
}

// ---------------------------------------------------------------- SCAN (AJAX)
if (isset($_GET['scan'])) {
    dup_purge_trash($pdo, $uploadDir);
    $scan = $_GET['scan'];
    $pid = isset($_GET['projectId']) && $_GET['projectId'] !== '' ? (int) $_GET['projectId'] : null;
    $limit = 200;
    $groups = [];
    $pdo->exec("SET SESSION group_concat_max_len = 1000000");

    if ($scan === 'coords') {
        // Grid 5 desimal (~1,1 m): titik di sel yang sama dianggap duplikat.
        $sql = "SELECT projectId, ROUND(latitude,5) la, ROUND(longitude,5) lo, COUNT(*) c, GROUP_CONCAT(id ORDER BY id) ids
                FROM geotags WHERE itemType <> 'BLANKO'" . ($pid ? " AND projectId = ?" : "") . "
                GROUP BY projectId, la, lo HAVING c > 1 ORDER BY c DESC LIMIT $limit";
        $st = $pdo->prepare($sql);
        $st->execute($pid ? [$pid] : []);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $groups[] = ['label' => 'Koordinat ' . $r['la'] . ', ' . $r['lo'] . ' (Project #' . $r['projectId'] . ')', 'items' => dup_geotag_items($pdo, explode(',', $r['ids']), $photo_base_url)];
        }
    } elseif ($scan === 'resend') {
        $sql = "SELECT projectId, deviceId, timestamp, COUNT(*) c, GROUP_CONCAT(id ORDER BY id) ids
                FROM geotags WHERE deviceId <> '' AND itemType <> 'BLANKO'" . ($pid ? " AND projectId = ?" : "") . "
                GROUP BY projectId, deviceId, timestamp HAVING c > 1 ORDER BY c DESC LIMIT $limit";
        $st = $pdo->prepare($sql);
        $st->execute($pid ? [$pid] : []);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $groups[] = ['label' => 'Kiriman ganda: perangkat ' . $r['deviceId'] . ' @ ' . $r['timestamp'], 'items' => dup_geotag_items($pdo, explode(',', $r['ids']), $photo_base_url)];
        }
    } elseif ($scan === 'logs') {
        $sql = "SELECT qrId, SUBSTR(timestamp,1,10) d, `condition` cond, COALESCE(heightCm,-1) h, COALESCE(diameterCm,-1) dm, COUNT(*) c, GROUP_CONCAT(id ORDER BY id) ids
                FROM monitoring_logs" . ($pid ? " WHERE projectId = ?" : "") . "
                GROUP BY qrId, d, cond, h, dm HAVING c > 1 ORDER BY c DESC LIMIT $limit";
        $st = $pdo->prepare($sql);
        $st->execute($pid ? [$pid] : []);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $groups[] = ['label' => 'QR #' . $r['qrId'] . ' pada ' . $r['d'] . ': kondisi & ukuran sama', 'items' => dup_log_items($pdo, explode(',', $r['ids']), $photo_base_url)];
        }
    } elseif ($scan === 'photo') {
        $sql = "SELECT photoPath, COUNT(*) c, GROUP_CONCAT(CONCAT(src, ':', id) ORDER BY src, id) refs FROM (
                    SELECT photoPath, 'g' src, id FROM geotags WHERE photoPath IS NOT NULL AND photoPath <> ''" . ($pid ? " AND projectId = $pid" : "") . "
                    UNION ALL
                    SELECT photoPath, 'm' src, id FROM monitoring_logs WHERE photoPath IS NOT NULL AND photoPath <> ''" . ($pid ? " AND projectId = $pid" : "") . "
                ) t GROUP BY photoPath HAVING c > 1 ORDER BY c DESC LIMIT $limit";
        foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $g = $m = [];
            foreach (explode(',', $r['refs']) as $ref) {
                list($src, $id) = explode(':', $ref);
                if ($src === 'g') $g[] = (int) $id; else $m[] = (int) $id;
            }
            $items = array_merge(dup_geotag_items($pdo, $g, $photo_base_url), dup_log_items($pdo, $m, $photo_base_url));
            $groups[] = ['label' => 'Foto yang sama: ' . dup_base($r['photoPath']), 'items' => $items];
        }
    } elseif ($scan === 'files') {
        if ($uploadDir === '' || !is_dir($uploadDir)) {
            dup_json(['success' => false, 'message' => 'Folder uploads tidak ditemukan.'], 500);
        }
        $referenced = dup_referenced_set($pdo);
        $bySize = [];
        $count = 0;
        foreach (new DirectoryIterator($uploadDir) as $f) {
            if ($f->isDot() || !$f->isFile()) continue;
            if (!in_array(strtolower($f->getExtension()), ['jpg', 'jpeg', 'png', 'webp'], true)) continue;
            if (++$count > 50000) break;
            $bySize[$f->getSize()][] = $f->getFilename();
        }
        $byHash = [];
        foreach ($bySize as $size => $names) {
            if (count($names) < 2) continue; // ukuran unik -> pasti bukan kembar, tidak perlu di-hash
            foreach ($names as $n) {
                $h = @md5_file($uploadDir . $n);
                if ($h) $byHash[$h . ':' . $size][] = $n;
            }
        }
        foreach ($byHash as $names) {
            if (count($names) < 2) continue;
            sort($names);
            $items = [];
            foreach ($names as $n) {
                $isRef = isset($referenced[$n]);
                $items[] = [
                    'kind' => 'f', 'id' => $n,
                    'title' => $n,
                    'sub' => number_format(filesize($uploadDir . $n) / 1024, 1) . ' KB | ' . date('Y-m-d H:i', filemtime($uploadDir . $n)),
                    'photo' => get_photo_url($n, $photo_base_url . 'uploads/'),
                    'locked' => $isRef ? 'Masih dipakai data' : '',
                    'score' => $isRef ? 1000 : 0,
                ];
            }
            $groups[] = ['label' => 'Isi file identik (' . count($names) . ' salinan)', 'items' => $items];
            if (count($groups) >= $limit) break;
        }
    } else {
        dup_json(['success' => false, 'message' => 'Jenis pemindaian tidak dikenal'], 400);
    }

    $groups = dup_finalize_groups($groups);
    $extra = 0;
    foreach ($groups as $g) $extra += count($g['items']) - 1;

    $last = $pdo->query("SELECT batch, COUNT(*) n, MAX(deleted_at) at FROM dup_trash WHERE restored = 0 GROUP BY batch ORDER BY MAX(id) DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    dup_json([
        'success' => true, 'groups' => $groups, 'extra' => $extra, 'capped' => count($groups) >= $limit,
        'lastBatch' => $last ?: null,
        // Jenis yang pasti identik langsung dicentang; koordinat dekat harus ditinjau/disetujui dulu.
        'autoApprove' => in_array($scan, ['resend', 'logs', 'photo', 'files'], true),
    ]);
}

// ---------------------------------------------------------------- DELETE / RESTORE (AJAX, CSRF)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['delete', 'restore'], true)) {
    if (!hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf'] ?? '')) {
        dup_json(['success' => false, 'message' => 'Token keamanan tidak valid. Muat ulang halaman.'], 403);
    }

    // ---- URUNGKAN: kembalikan seluruh batch ----
    if ($_POST['action'] === 'restore') {
        $batch = preg_replace('/[^a-f0-9]/', '', (string) ($_POST['batch'] ?? ''));
        $st = $pdo->prepare("SELECT * FROM dup_trash WHERE batch = ? AND restored = 0 ORDER BY id");
        $st->execute([$batch]);
        $restored = 0;
        $failed = [];
        $tdir = dup_trash_dir($uploadDir, $batch);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $t) {
            try {
                if ($t['kind'] === 'f') {
                    $src = $tdir . $t['orig_id'];
                    if (is_file($src) && !is_file($uploadDir . $t['orig_id'])) @rename($src, $uploadDir . $t['orig_id']);
                } else {
                    $row = json_decode($t['row_json'], true);
                    if (!is_array($row)) { $failed[] = $t['orig_id']; continue; }
                    $table = $t['kind'] === 'g' ? 'geotags' : 'monitoring_logs';
                    $cols = array_keys($row);
                    $ph = implode(',', array_fill(0, count($cols), '?'));
                    $sql = "INSERT IGNORE INTO `$table` (`" . implode('`,`', $cols) . "`) VALUES ($ph)";
                    $pdo->prepare($sql)->execute(array_values($row));
                    if (!empty($row['photoPath'])) {
                        $b = dup_base($row['photoPath']);
                        if ($b !== '' && is_file($tdir . $b) && !is_file($uploadDir . $b)) @rename($tdir . $b, $uploadDir . $b);
                    }
                }
                $pdo->prepare("UPDATE dup_trash SET restored = 1 WHERE id = ?")->execute([$t['id']]);
                $restored++;
            } catch (Throwable $e) {
                $failed[] = $t['orig_id'];
            }
        }
        if ($uploadDir !== '' && is_dir($tdir)) @rmdir($tdir); // hanya terhapus bila sudah kosong
        dup_json(['success' => true, 'restored' => $restored, 'failed' => $failed]);
    }

    // ---- HAPUS: payload = [{keep:{kind,id}, del:[{kind,id},...]}] ----
    $payload = json_decode((string) ($_POST['payload'] ?? ''), true);
    if (!is_array($payload)) {
        dup_json(['success' => false, 'message' => 'Data permintaan tidak valid'], 400);
    }
    $batch = bin2hex(random_bytes(8));
    $deleted = 0;
    $skipped = [];

    $exists = function ($kind, $id) use ($pdo, $uploadDir) {
        if ($kind === 'g') { $s = $pdo->prepare("SELECT 1 FROM geotags WHERE id = ?"); $s->execute([(int) $id]); return (bool) $s->fetchColumn(); }
        if ($kind === 'm') { $s = $pdo->prepare("SELECT 1 FROM monitoring_logs WHERE id = ?"); $s->execute([(int) $id]); return (bool) $s->fetchColumn(); }
        if ($kind === 'f') { return $uploadDir !== '' && is_file($uploadDir . basename((string) $id)); }
        return false;
    };
    $log = $pdo->prepare("INSERT INTO dup_trash (batch, kind, orig_id, row_json) VALUES (?,?,?,?)");

    $trashFileIfOrphan = function ($photoPath) use ($pdo, $uploadDir, $batch) {
        // Pindahkan file ke sampah hanya bila tidak ada baris lain yang memakainya
        if (!$photoPath || $uploadDir === '') return;
        $b = dup_base($photoPath);
        if ($b === '' || !is_file($uploadDir . $b) || dup_is_referenced($pdo, $b)) return;
        $dir = dup_trash_dir($uploadDir, $batch);
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        @rename($uploadDir . $b, $dir . $b);
    };

    foreach ($payload as $grp) {
        $keep = $grp['keep'] ?? null;
        $dels = is_array($grp['del'] ?? null) ? $grp['del'] : [];
        // Pengaman 1: penyimpan harus ada, kalau tidak grup dilewati agar tidak hilang total
        if (!is_array($keep) || !$exists($keep['kind'] ?? '', $keep['id'] ?? '')) {
            $skipped[] = 'Grup dilewati: data yang dipertahankan tidak ditemukan';
            continue;
        }
        foreach ($dels as $d) {
            $kind = $d['kind'] ?? '';
            $id = (string) ($d['id'] ?? '');
            if ($kind === ($keep['kind'] ?? '') && $id === (string) $keep['id']) continue; // jangan hapus penyimpan
            try {
                if ($kind === 'g') {
                    $st = $pdo->prepare("SELECT *, (SELECT COUNT(*) FROM qr_blanks WHERE geotagId = ?) AS _q, (SELECT COUNT(*) FROM monitoring_logs WHERE geotagId = ?) AS _m FROM geotags WHERE id = ?");
                    $st->execute([(int) $id, (int) $id, (int) $id]);
                    $r = $st->fetch(PDO::FETCH_ASSOC);
                    if (!$r) continue;
                    // Pengaman 2: data terkunci tidak pernah dihapus
                    if ((int) $r['_q'] > 0 || (int) $r['_m'] > 0) { $skipped[] = "#$id (terhubung QR/monitoring)"; continue; }
                    unset($r['_q'], $r['_m']);
                    $log->execute([$batch, 'g', $id, json_encode($r)]);
                    $pdo->prepare("DELETE FROM geotags WHERE id = ?")->execute([(int) $id]);
                    $trashFileIfOrphan($r['photoPath'] ?? '');
                    $deleted++;
                } elseif ($kind === 'm') {
                    $st = $pdo->prepare("SELECT * FROM monitoring_logs WHERE id = ?");
                    $st->execute([(int) $id]);
                    $r = $st->fetch(PDO::FETCH_ASSOC);
                    if (!$r) continue;
                    $log->execute([$batch, 'm', $id, json_encode($r)]);
                    $pdo->prepare("DELETE FROM monitoring_logs WHERE id = ?")->execute([(int) $id]);
                    $trashFileIfOrphan($r['photoPath'] ?? '');
                    $deleted++;
                } elseif ($kind === 'f') {
                    $b = basename($id);
                    if ($uploadDir === '' || $b === '' || !is_file($uploadDir . $b)) continue;
                    if (dup_is_referenced($pdo, $b)) { $skipped[] = "$b (masih dipakai data)"; continue; }
                    $dir = dup_trash_dir($uploadDir, $batch);
                    if (!is_dir($dir)) @mkdir($dir, 0755, true);
                    if (@rename($uploadDir . $b, $dir . $b)) {
                        $log->execute([$batch, 'f', $b, null]);
                        $deleted++;
                    }
                }
            } catch (Throwable $e) {
                $skipped[] = "$kind:$id (gagal: " . $e->getMessage() . ")";
            }
        }
    }
    dup_json(['success' => true, 'deleted' => $deleted, 'skipped' => $skipped, 'batch' => $deleted > 0 ? $batch : null]);
}

$projects = $pdo->query("SELECT projectId, locationName, activityName FROM projects ORDER BY projectId DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
$csrf = $_SESSION['csrf_token'];
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pusat Duplikat - SeedLoc</title>
    <link rel="icon" href="https://seedloc.my.id/logo.png" type="image/png">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root { --primary:#2E7D32; --primary-dark:#1B5E20; --bg:#F4F6F9; --card:#fff; --border:#E2E8F0; --text:#1E293B; --muted:#64748B; --warn:#EF6C00; --danger:#C62828; }
        * { box-sizing: border-box; }
        body { font-family:'Inter',system-ui,sans-serif; background:var(--bg); color:var(--text); margin:0; line-height:1.5; }
        header { background:#fff; border-bottom:1px solid var(--border); position:sticky; top:0; z-index:50; }
        .bar { max-width:1100px; margin:0 auto; padding:12px 20px; display:flex; align-items:center; justify-content:space-between; gap:12px; flex-wrap:wrap; }
        h1 { font-size:18px; margin:0; display:flex; align-items:center; gap:10px; }
        h1 i { color:var(--primary); }
        .sub { font-size:12px; color:var(--muted); margin:0; }
        .wrap { max-width:1100px; margin:20px auto 100px; padding:0 20px; }
        .btn { display:inline-flex; align-items:center; gap:7px; padding:8px 14px; border-radius:8px; border:1px solid var(--border); background:#fff; color:var(--text); font:600 13px 'Inter',sans-serif; cursor:pointer; text-decoration:none; transition:.15s; }
        .btn:hover { background:#F8FAFC; }
        .btn-primary { background:var(--primary); color:#fff; border-color:var(--primary); }
        .btn-primary:hover { background:var(--primary-dark); }
        .btn-danger { background:var(--danger); color:#fff; border-color:var(--danger); }
        .btn:disabled { opacity:.45; cursor:not-allowed; }
        select { padding:8px 12px; border-radius:8px; border:1px solid var(--border); font:13px 'Inter',sans-serif; }
        .tabs { display:flex; gap:8px; flex-wrap:wrap; margin-bottom:16px; }
        .tab { padding:10px 14px; border-radius:10px; border:1px solid var(--border); background:#fff; cursor:pointer; font:600 13px 'Inter',sans-serif; display:flex; align-items:center; gap:8px; transition:.15s; }
        .tab:hover { border-color:#CBD5E1; }
        .tab.active { background:var(--primary); color:#fff; border-color:var(--primary); }
        .count { min-width:22px; padding:1px 7px; border-radius:20px; background:#E2E8F0; color:#334155; font-size:11px; text-align:center; }
        .tab.active .count { background:rgba(255,255,255,.25); color:#fff; }
        .count.hit { background:#FFF3E0; color:var(--warn); }
        .hint { background:#fff; border:1px solid var(--border); border-radius:12px; padding:12px 16px; font-size:13px; color:var(--muted); margin-bottom:14px; }
        .hint b { color:var(--text); }
        .banner { border-radius:12px; padding:12px 16px; font-size:13px; margin-bottom:14px; display:none; align-items:center; justify-content:space-between; gap:12px; flex-wrap:wrap; }
        .banner.show { display:flex; }
        .banner.undo { background:#E8F5E9; border:1px solid #A5D6A7; color:#1B5E20; }
        .banner.review { background:#FFF8E1; border:1px solid #FFE082; color:#8D6E00; }
        .toolbar { display:flex; gap:8px; align-items:center; margin-bottom:12px; flex-wrap:wrap; }
        .group { background:var(--card); border:2px solid var(--border); border-radius:12px; margin-bottom:12px; overflow:hidden; transition:.15s; }
        .group.on { border-color:#A5D6A7; }
        .group-head { padding:10px 14px; background:#F8FAFC; border-bottom:1px solid var(--border); font-size:13px; font-weight:600; display:flex; justify-content:space-between; align-items:center; gap:10px; }
        .group-head label { display:flex; align-items:center; gap:8px; cursor:pointer; font-weight:600; }
        .row { display:flex; align-items:center; gap:12px; padding:10px 14px; border-bottom:1px solid #F1F5F9; cursor:pointer; }
        .row:last-child { border-bottom:none; }
        .row.keep { background:#F1F8F2; }
        .row.del { background:#FFF5F5; }
        .row.del .t { text-decoration:line-through; color:#9B2C2C; }
        .row.off .t { text-decoration:none; color:inherit; }
        .row .meta { flex:1; min-width:0; }
        .row .t { font-weight:600; font-size:13px; }
        .row .s { font-size:12px; color:var(--muted); word-break:break-word; }
        .thumb { width:52px; height:52px; border-radius:8px; object-fit:cover; border:1px solid var(--border); background:#F1F5F9; flex:none; cursor:zoom-in; }
        .badge { font-size:11px; font-weight:600; padding:2px 8px; border-radius:20px; white-space:nowrap; }
        .b-lock { background:#FFF3E0; color:var(--warn); }
        .b-keep { background:#E8F5E9; color:var(--primary); }
        .b-del { background:#FFEBEE; color:var(--danger); }
        .b-rec { background:#E3F2FD; color:#1565C0; }
        .empty, .loading { text-align:center; padding:50px 20px; color:var(--muted); background:#fff; border:1px dashed #CBD5E1; border-radius:12px; }
        .action-bar { position:fixed; left:0; right:0; bottom:0; background:#fff; border-top:1px solid var(--border); box-shadow:0 -4px 12px rgba(0,0,0,.05); padding:12px 20px; display:none; z-index:60; }
        .action-bar.show { display:block; }
        .action-inner { max-width:1100px; margin:0 auto; display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap; }
        #lightbox { position:fixed; inset:0; background:rgba(15,23,42,.85); display:none; align-items:center; justify-content:center; z-index:100; cursor:zoom-out; }
        #lightbox.show { display:flex; }
        #lightbox img { max-width:92vw; max-height:92vh; border-radius:10px; }
    </style>
</head>
<body>
<header>
    <div class="bar">
        <div>
            <h1><i class="fas fa-clone"></i> Pusat Duplikat</h1>
            <p class="sub">Rekomendasi otomatis, koreksi seperlunya, dan semua penghapusan bisa diurungkan</p>
        </div>
        <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;">
            <select id="projectFilter" title="Batasi pemindaian ke satu project">
                <option value="">Semua Project</option>
                <?php foreach ($projects as $p): ?>
                    <option value="<?= (int) $p['projectId'] ?>">#<?= (int) $p['projectId'] ?> - <?= htmlspecialchars($p['locationName'] ?? 'Lokasi') ?></option>
                <?php endforeach; ?>
            </select>
            <button class="btn btn-primary" id="btnScanAll"><i class="fas fa-magnifying-glass"></i> Pindai Semua</button>
            <a href="index.php" class="btn"><i class="fas fa-arrow-left"></i> Dashboard</a>
        </div>
    </div>
</header>

<div class="wrap">
    <div class="banner undo" id="undoBanner">
        <span id="undoText"></span>
        <button class="btn" id="btnUndo"><i class="fas fa-rotate-left"></i> Urungkan</button>
    </div>

    <div class="tabs" id="tabs">
        <button class="tab active" data-scan="coords"><i class="fas fa-location-dot"></i> Koordinat Sama <span class="count" id="c-coords">-</span></button>
        <button class="tab" data-scan="resend"><i class="fas fa-paper-plane"></i> Kiriman Ganda <span class="count" id="c-resend">-</span></button>
        <button class="tab" data-scan="logs"><i class="fas fa-chart-line"></i> Pengukuran Ganda <span class="count" id="c-logs">-</span></button>
        <button class="tab" data-scan="photo"><i class="fas fa-image"></i> Foto Sama (Data) <span class="count" id="c-photo">-</span></button>
        <button class="tab" data-scan="files"><i class="fas fa-file-image"></i> File Foto Kembar <span class="count" id="c-files">-</span></button>
    </div>

    <div class="hint" id="hint"></div>
    <div class="banner review" id="reviewBanner">
        <span><i class="fas fa-eye"></i> Jenis ini <b>mirip, bukan identik</b>, jadi tidak ada grup yang dicentang otomatis. Periksa foto lalu centang grup yang benar-benar duplikat, atau klik "Centang semua grup" bila sudah yakin.</span>
    </div>

    <div class="toolbar" id="toolbar" style="display:none;">
        <button class="btn" id="btnAll"><i class="fas fa-square-check"></i> Centang semua grup</button>
        <button class="btn" id="btnNone"><i class="fas fa-square"></i> Kosongkan</button>
        <span class="sub" id="summary"></span>
    </div>

    <div id="result"></div>
</div>

<div class="action-bar" id="actionBar">
    <div class="action-inner">
        <span id="selInfo" style="font-size:13px;font-weight:600;"></span>
        <button class="btn btn-danger" id="btnDelete"><i class="fas fa-trash"></i> Bersihkan Duplikat</button>
    </div>
</div>
<div id="lightbox"><img id="lightboxImg" alt=""></div>

<script>
const CSRF = <?= json_encode($csrf) ?>;
const HINTS = {
    coords: 'Titik di project yang sama dengan koordinat sangat berdekatan (sel kisi ~1 m). Biasanya satu pohon yang tercatat dua kali.',
    resend: 'Perangkat dan waktu yang sama persis, hampir pasti sinkronisasi ganda.',
    logs: 'Pengukuran pada QR yang sama, hari yang sama, kondisi dan ukuran identik, kemungkinan scan ganda.',
    photo: 'Beberapa baris data menunjuk ke file foto yang sama. File fisik hanya dipindah ke sampah bila tidak ada baris lain yang memakainya.',
    files: 'File foto di server dengan isi identik. Hanya file yang tidak dirujuk data yang akan dihapus.'
};
HINTS.coords += ' <b>Cara cepat:</b> kartu hijau = yang dipertahankan (paling lengkap, otomatis). Klik baris lain jika ingin mempertahankan yang itu.';
let current = 'coords';
let state = [];          // state per grup: {on: bool, keep: index}
let data = null;
const cache = {};

const $ = s => document.querySelector(s);
const esc = s => { const d = document.createElement('div'); d.textContent = s == null ? '' : s; return d.innerHTML; };

async function runScan(scan, force) {
    const pid = $('#projectFilter').value;
    const key = scan + '|' + pid;
    if (!force && cache[key]) return cache[key];
    const res = await (await fetch('duplicates.php?scan=' + scan + (pid ? '&projectId=' + pid : ''))).json();
    if (!res.success) throw new Error(res.message || 'Gagal memindai');
    cache[key] = res;
    const c = $('#c-' + scan);
    c.textContent = res.extra + (res.capped ? '+' : '');
    c.classList.toggle('hit', res.extra > 0);
    return res;
}

function setUndo(lastBatch, text) {
    window.__batch = lastBatch ? lastBatch.batch : null;
    $('#undoBanner').classList.toggle('show', !!lastBatch);
    if (lastBatch) $('#undoText').innerHTML = text || ('<i class="fas fa-clock-rotate-left"></i> Penghapusan terakhir: <b>' + lastBatch.n + ' entri</b> (' + esc(lastBatch.at) + '). Tersimpan di sampah 30 hari.');
}

async function show(scan, force) {
    current = scan;
    document.querySelectorAll('.tab').forEach(t => t.classList.toggle('active', t.dataset.scan === scan));
    $('#hint').innerHTML = HINTS[scan];
    $('#toolbar').style.display = 'none';
    $('#reviewBanner').classList.remove('show');
    $('#result').innerHTML = '<div class="loading"><i class="fas fa-spinner fa-spin" style="font-size:26px;"></i><p>Memindai...</p></div>';
    state = [];
    updateSel();
    try {
        data = await runScan(scan, force);
        setUndo(data.lastBatch);
        render();
    } catch (e) {
        $('#result').innerHTML = '<div class="empty" style="color:#C62828;">' + esc(e.message) + '</div>';
    }
}

function render() {
    const res = data;
    if (!res.groups.length) {
        $('#result').innerHTML = '<div class="empty"><i class="fas fa-circle-check" style="font-size:30px;color:#2E7D32;"></i><p>Tidak ada duplikat ditemukan.</p></div>';
        return;
    }
    // Inisialisasi: keep = rekomendasi server; grup dicentang otomatis hanya untuk jenis identik
    if (!state.length) {
        state = res.groups.map(g => ({ on: res.autoApprove, keep: Math.max(0, g.items.findIndex(i => i.keep)) }));
    }
    $('#toolbar').style.display = 'flex';
    $('#reviewBanner').classList.toggle('show', !res.autoApprove);
    $('#summary').textContent = res.groups.length + ' grup' + (res.capped ? ' (dibatasi 200 teratas)' : '') + ' | ' + res.extra + ' salinan berlebih';

    let html = '';
    res.groups.forEach((g, gi) => {
        const st = state[gi];
        html += '<div class="group' + (st.on ? ' on' : '') + '" data-g="' + gi + '"><div class="group-head">' +
            '<label><input type="checkbox" class="gcb" data-g="' + gi + '"' + (st.on ? ' checked' : '') + '> ' + esc(g.label) + '</label>' +
            '<span class="sub">' + g.items.length + ' entri</span></div>';
        g.items.forEach((it, ii) => {
            const isKeep = ii === st.keep;
            const willDel = st.on && !isKeep && !it.locked;
            const cls = (isKeep ? 'keep' : (willDel ? 'del' : 'off')) + (it.locked ? ' locked' : '');
            let badge;
            if (it.locked && !isKeep) badge = '<span class="badge b-lock" title="Data terkunci, tidak akan dihapus"><i class="fas fa-lock"></i> Tetap: ' + esc(it.locked) + '</span>';
            else if (isKeep) badge = '<span class="badge b-keep"><i class="fas fa-check"></i> Dipertahankan</span>' + (it.keep ? ' <span class="badge b-rec">Rekomendasi</span>' : '');
            else if (willDel) badge = '<span class="badge b-del"><i class="fas fa-trash"></i> Dihapus</span>';
            else badge = '';
            html += '<div class="row ' + cls + '" data-g="' + gi + '" data-i="' + ii + '">' +
                (it.photo ? '<img class="thumb" loading="lazy" data-full="' + esc(it.photo) + '" src="' + esc(it.photo) + '" onerror="this.style.visibility=\'hidden\'">' : '<div class="thumb"></div>') +
                '<div class="meta"><div class="t">' + esc(it.title) + '</div><div class="s">' + esc(it.sub) + '</div></div>' + badge + '</div>';
        });
        html += '</div>';
    });
    $('#result').innerHTML = html;

    document.querySelectorAll('.gcb').forEach(cb => cb.addEventListener('change', e => { state[+cb.dataset.g].on = cb.checked; render(); }));
    document.querySelectorAll('.row').forEach(r => r.addEventListener('click', e => {
        if (e.target.classList.contains('thumb')) { openLightbox(e.target.dataset.full); return; }
        const gi = +r.dataset.g;
        state[gi].keep = +r.dataset.i;     // klik baris = pilih sebagai yang dipertahankan
        render();
    }));
    updateSel();
}

function openLightbox(url) { if (!url) return; $('#lightboxImg').src = url; $('#lightbox').classList.add('show'); }
$('#lightbox').addEventListener('click', () => $('#lightbox').classList.remove('show'));

function collectPayload() {
    const payload = [];
    let total = 0;
    (data ? data.groups : []).forEach((g, gi) => {
        const st = state[gi];
        if (!st || !st.on) return;
        const keepItem = g.items[st.keep];
        const del = g.items.filter((it, ii) => ii !== st.keep && !it.locked).map(it => ({ kind: it.kind, id: it.id }));
        if (!del.length) return;
        payload.push({ keep: { kind: keepItem.kind, id: keepItem.id }, del });
        total += del.length;
    });
    return { payload, total };
}

function updateSel() {
    const { payload, total } = collectPayload();
    $('#actionBar').classList.toggle('show', total > 0);
    $('#selInfo').textContent = total + ' entri akan dihapus dari ' + payload.length + ' grup';
}

async function deleteSelected() {
    const { payload, total } = collectPayload();
    if (!total) return;
    if (!confirm('Bersihkan ' + total + ' duplikat dari ' + payload.length + ' grup?\n\nData yang dipertahankan sudah ditandai hijau. Hasil penghapusan disimpan di sampah 30 hari dan bisa diurungkan dengan satu klik.')) return;
    const btn = $('#btnDelete');
    btn.disabled = true;
    try {
        const fd = new FormData();
        fd.append('action', 'delete');
        fd.append('csrf', CSRF);
        fd.append('payload', JSON.stringify(payload));
        const res = await (await fetch('duplicates.php', { method: 'POST', body: fd })).json();
        if (!res.success) throw new Error(res.message);
        let msg = res.deleted + ' entri dibersihkan.';
        if (res.skipped && res.skipped.length) msg += ' ' + res.skipped.length + ' dilewati (terkunci/tidak ditemukan).';
        Object.keys(cache).forEach(k => delete cache[k]);
        await show(current, true);
        if (res.batch) setUndo({ batch: res.batch, n: res.deleted, at: '' }, '<i class="fas fa-circle-check"></i> ' + esc(msg) + ' Salah hapus? Klik Urungkan.');
        else alert(msg);
    } catch (e) {
        alert('Gagal: ' + e.message);
    } finally {
        btn.disabled = false;
    }
}

async function undoLast() {
    if (!window.__batch) return;
    if (!confirm('Kembalikan semua data & foto dari penghapusan terakhir?')) return;
    const fd = new FormData();
    fd.append('action', 'restore');
    fd.append('csrf', CSRF);
    fd.append('batch', window.__batch);
    try {
        const res = await (await fetch('duplicates.php', { method: 'POST', body: fd })).json();
        if (!res.success) throw new Error(res.message);
        alert(res.restored + ' entri dikembalikan.' + (res.failed && res.failed.length ? '\nGagal: ' + res.failed.join(', ') : ''));
        Object.keys(cache).forEach(k => delete cache[k]);
        show(current, true);
    } catch (e) {
        alert('Gagal mengurungkan: ' + e.message);
    }
}

document.querySelectorAll('.tab').forEach(t => t.addEventListener('click', () => show(t.dataset.scan, false)));
$('#projectFilter').addEventListener('change', () => { Object.keys(cache).forEach(k => delete cache[k]); ['coords','resend','logs','photo','files'].forEach(s => $('#c-' + s).textContent = '-'); show(current, true); });
$('#btnAll').addEventListener('click', () => { state.forEach(s => s.on = true); render(); });
$('#btnNone').addEventListener('click', () => { state.forEach(s => s.on = false); render(); });
$('#btnDelete').addEventListener('click', deleteSelected);
$('#btnUndo').addEventListener('click', undoLast);
$('#btnScanAll').addEventListener('click', async () => {
    const b = $('#btnScanAll');
    b.disabled = true;
    b.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Memindai...';
    for (const s of ['coords', 'resend', 'logs', 'photo', 'files']) {
        try { await runScan(s, true); } catch (e) { $('#c-' + s).textContent = '!'; }
    }
    b.disabled = false;
    b.innerHTML = '<i class="fas fa-magnifying-glass"></i> Pindai Semua';
    show(current, false);
});

show('coords', false);
</script>
</body>
</html>
