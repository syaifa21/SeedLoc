<?php
// qr_status.php - Status QR Blanko & riwayat pemantauan bibit
require_once 'config.php';
require_once 'functions.php';
require_auth();

if (!function_exists('qr_ensure_schema')) {
    die("File api/qr_helper.php tidak ditemukan. Pastikan folder api ikut ter-upload.");
}
qr_ensure_schema($pdo);

// --- JSON: riwayat pemantauan satu QR ---
if (isset($_GET['history'])) {
    header('Content-Type: application/json');
    $qrId = (int)$_GET['history'];
    $st = $pdo->prepare("SELECT timestamp, `condition`, details, photoPath, deviceId, latitude, longitude
                         FROM monitoring_logs WHERE qrId = ? ORDER BY id DESC LIMIT 200");
    $st->execute([$qrId]);
    $rows = $st->fetchAll();
    foreach ($rows as &$r) { $r['photoUrl'] = get_photo_url($r['photoPath'], $photo_base_url); }
    echo json_encode(['success' => true, 'data' => $rows]);
    exit;
}

$projectFilter = isset($_GET['projectId']) && $_GET['projectId'] !== '' ? (int)$_GET['projectId'] : null;
$statusFilter  = in_array($_GET['status'] ?? '', ['unused', 'used'], true) ? $_GET['status'] : '';

$where = []; $params = [];
if ($projectFilter !== null) { $where[] = "q.projectId = ?"; $params[] = $projectFilter; }
if ($statusFilter !== '')    { $where[] = "q.status = ?";    $params[] = $statusFilter; }
$w_sql = $where ? "WHERE " . implode(' AND ', $where) : "";

// Ringkasan (mengikuti filter project saja)
$sumSql = "SELECT status, COUNT(*) FROM qr_blanks q " . ($projectFilter !== null ? "WHERE q.projectId = ?" : "") . " GROUP BY status";
$st = $pdo->prepare($sumSql);
$st->execute($projectFilter !== null ? [$projectFilter] : []);
$summary = $st->fetchAll(PDO::FETCH_KEY_PAIR);
$cntUnused = (int)($summary['unused'] ?? 0);
$cntUsed   = (int)($summary['used'] ?? 0);

$st = $pdo->prepare("SELECT q.*, g.itemType, g.locationName, g.`condition` AS cond,
        (SELECT COUNT(*) FROM monitoring_logs m WHERE m.qrId = q.id) AS mon_count,
        (SELECT MAX(m.timestamp) FROM monitoring_logs m WHERE m.qrId = q.id) AS last_mon
    FROM qr_blanks q LEFT JOIN geotags g ON g.id = q.geotagId
    $w_sql ORDER BY q.id DESC LIMIT 300");
$st->execute($params);
$rows = $st->fetchAll();

$projects = $pdo->query("SELECT projectId, locationName FROM projects ORDER BY projectId DESC LIMIT 200")->fetchAll();
$cutoff = qr_legacy_cutoff($pdo);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>QR & Pemantauan - SeedLoc</title>
    <style>
        body { font-family: 'Segoe UI', Arial, sans-serif; background: #f4f6f8; margin: 0; padding: 20px; color: #263238; }
        .wrap { max-width: 1100px; margin: 0 auto; }
        h1 { font-size: 22px; margin: 0 0 4px; }
        .sub { color: #607d8b; font-size: 13px; margin-bottom: 18px; }
        .cards { display: flex; gap: 12px; flex-wrap: wrap; margin-bottom: 16px; }
        .card { background: #fff; border-radius: 10px; padding: 14px 18px; box-shadow: 0 1px 4px rgba(0,0,0,.08); min-width: 150px; }
        .card b { display: block; font-size: 26px; }
        .card.green b { color: #2E7D32; } .card.orange b { color: #ef6c00; }
        .bar { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; margin-bottom: 12px; }
        select, button, a.btn { padding: 8px 12px; border-radius: 6px; border: 1px solid #cfd8dc; background: #fff; font-size: 13px; cursor: pointer; text-decoration: none; color: #263238; }
        button.primary { background: #2E7D32; border-color: #2E7D32; color: #fff; }
        table { width: 100%; border-collapse: collapse; background: #fff; border-radius: 10px; overflow: hidden; box-shadow: 0 1px 4px rgba(0,0,0,.08); }
        th, td { padding: 9px 10px; font-size: 13px; text-align: left; border-bottom: 1px solid #eceff1; }
        th { background: #eef3ee; }
        .pill { padding: 2px 9px; border-radius: 10px; font-size: 11px; font-weight: 600; }
        .pill.unused { background: #fff3e0; color: #ef6c00; } .pill.used { background: #e8f5e9; color: #2E7D32; }
        .note { font-size: 12px; color: #78909c; margin-top: 10px; }
        dialog { border: none; border-radius: 12px; max-width: 760px; width: 92%; box-shadow: 0 10px 40px rgba(0,0,0,.3); }
        dialog::backdrop { background: rgba(0,0,0,.45); }
        .hist-photo { width: 56px; height: 56px; object-fit: cover; border-radius: 6px; }
    </style>
</head>
<body>
<div class="wrap">
    <h1>QR & Pemantauan Bibit</h1>
    <div class="sub"><a href="index.php">&larr; Kembali ke Dashboard</a></div>

    <div class="cards">
        <div class="card orange"><b><?= $cntUnused ?></b>QR belum dipakai</div>
        <div class="card green"><b><?= $cntUsed ?></b>QR sudah terisi</div>
        <div class="card"><b><?= $cntUnused + $cntUsed ?></b>Total QR</div>
    </div>

    <form method="GET" class="bar">
        <select name="projectId" onchange="this.form.submit()">
            <option value="">Semua Project</option>
            <?php foreach ($projects as $p): ?>
                <option value="<?= $p['projectId'] ?>" <?= $projectFilter === (int)$p['projectId'] ? 'selected' : '' ?>>
                    #<?= $p['projectId'] ?> - <?= htmlspecialchars($p['locationName']) ?>
                </option>
            <?php endforeach; ?>
        </select>
        <select name="status" onchange="this.form.submit()">
            <option value="">Semua Status</option>
            <option value="unused" <?= $statusFilter === 'unused' ? 'selected' : '' ?>>Belum dipakai</option>
            <option value="used" <?= $statusFilter === 'used' ? 'selected' : '' ?>>Sudah terisi</option>
        </select>
    </form>

    <form method="POST" action="print_qr.php" target="_blank" id="printForm">
        <div class="bar">
            <button type="button" onclick="toggleAll(true)">Pilih semua</button>
            <button type="button" onclick="toggleAll(false)">Kosongkan</button>
            <button type="submit" class="primary">Cetak QR Terpilih</button>
        </div>
        <table>
            <thead><tr>
                <th></th><th>ID QR</th><th>Project</th><th>Status</th><th>Bibit / Lokasi</th>
                <th>Kondisi Terakhir</th><th>Pemantauan</th>
            </tr></thead>
            <tbody>
            <?php if (!$rows): ?>
                <tr><td colspan="7" style="text-align:center;color:#90a4ae;padding:24px;">Belum ada QR. Buat dari menu Data Geotags &rarr; Generate QR Blanko.</td></tr>
            <?php endif; ?>
            <?php foreach ($rows as $r): ?>
                <tr>
                    <td><input type="checkbox" name="qr_blank_ids[]" value="<?= $r['id'] ?>"></td>
                    <td>#<?= $r['id'] ?></td>
                    <td>#<?= $r['projectId'] ?></td>
                    <td><span class="pill <?= $r['status'] ?>"><?= $r['status'] === 'used' ? 'Terisi' : 'Kosong' ?></span></td>
                    <td><?= $r['geotagId'] ? htmlspecialchars(($r['itemType'] ?? '-') . ' / ' . ($r['locationName'] ?? '-')) . ' (geotag #' . $r['geotagId'] . ')' : '<span style="color:#b0bec5">-</span>' ?></td>
                    <td><?= htmlspecialchars($r['cond'] ?? '-') ?></td>
                    <td>
                        <?php if ($r['status'] === 'used'): ?>
                            <a href="#" onclick="showHistory(<?= $r['id'] ?>); return false;"><?= (int)$r['mon_count'] ?>x catatan</a>
                            <?php if ($r['last_mon']): ?><div style="font-size:11px;color:#78909c;">terakhir: <?= htmlspecialchars($r['last_mon']) ?></div><?php endif; ?>
                        <?php else: ?>-<?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </form>
    <div class="note">Menampilkan maksimal 300 QR terbaru sesuai filter. QR lama (ID &le; <?= (int)$cutoff ?>) tetap berlaku dan dikelola dari daftar Data Geotags.</div>
</div>

<dialog id="histDialog">
    <div style="padding:18px;">
        <h3 id="histTitle" style="margin-top:0;">Riwayat Pemantauan</h3>
        <div id="histBody" style="max-height:60vh;overflow:auto;"></div>
        <div style="text-align:right;margin-top:12px;"><button onclick="document.getElementById('histDialog').close()">Tutup</button></div>
    </div>
</dialog>

<script>
function toggleAll(state) {
    document.querySelectorAll('input[name="qr_blank_ids[]"]').forEach(c => c.checked = state);
}
function esc(s) { const d = document.createElement('div'); d.textContent = s == null ? '' : s; return d.innerHTML; }
async function showHistory(id) {
    document.getElementById('histTitle').textContent = 'Riwayat Pemantauan - QR #' + id;
    const body = document.getElementById('histBody');
    body.textContent = 'Memuat...';
    document.getElementById('histDialog').showModal();
    try {
        const res = await (await fetch('qr_status.php?history=' + id)).json();
        if (!res.data.length) { body.textContent = 'Belum ada catatan pemantauan (hanya pengisian awal).'; return; }
        body.innerHTML = '<table><thead><tr><th>Waktu</th><th>Kondisi</th><th>Detail</th><th>Foto</th><th>Perangkat</th></tr></thead><tbody>' +
            res.data.map(r => '<tr><td>' + esc(r.timestamp) + '</td><td>' + esc(r.condition) + '</td><td>' + esc(r.details) + '</td><td>' +
                (r.photoUrl ? '<a href="' + esc(r.photoUrl) + '" target="_blank"><img class="hist-photo" src="' + esc(r.photoUrl) + '"></a>' : '-') +
                '</td><td style="font-size:11px;">' + esc(r.deviceId) + '</td></tr>').join('') + '</tbody></table>';
    } catch (e) { body.textContent = 'Gagal memuat riwayat.'; }
}
</script>
</body>
</html>
