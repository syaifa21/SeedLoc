<?php
// app_update.php - Manajemen Rilis & Auto-Update Aplikasi Android (OTA) dengan Chunked Upload (Bebas Limit 10MB)
require_once 'config.php';
require_once 'functions.php';
require_once 'admin_shell.php';
require_auth();

@ini_set('max_execution_time', '600');
@ini_set('memory_limit', '256M');

// Pastikan tabel app_versions tersedia
$pdo->exec("CREATE TABLE IF NOT EXISTS app_versions (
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

// Lokasi folder penyimpanan file APK di dalam api/releases
// Utamakan ./api/releases (jika admin di root public_html) atau ../api/releases
$releaseCandidates = [
    __DIR__ . '/api/releases',
    dirname(__DIR__) . '/api/releases',
    dirname(dirname(__DIR__)) . '/api/releases',
    __DIR__ . '/releases',
];
$releasesDir = __DIR__ . '/releases';
foreach ($releaseCandidates as $cand) {
    $parentApi = dirname($cand);
    if (is_dir($parentApi) && is_file($parentApi . '/index.php')) {
        $releasesDir = $cand;
        break;
    }
}
if (!is_dir($releasesDir)) {
    @mkdir($releasesDir, 0755, true);
}

// Bangun URL dasar API
$proto = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' || (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443)) ? "https://" : "http://";
$host = $_SERVER['HTTP_HOST'] ?? 'seedloc.my.id';
$adminDir = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\');
$rootUrl = preg_replace('#/Dashboard/admin$#i', '', $adminDir);
$rootUrl = preg_replace('#/admin$#i', '', $rootUrl);
$apiBaseUrl = $proto . $host . ($rootUrl ? $rootUrl : '') . '/api/';

// =========================================================================
// ENDPOINT AJAX: CHUNKED UPLOAD APK (Potong per 2 MB agar tembus limit 10MB)
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax_action'])) {
    header('Content-Type: application/json');
    $ajaxAct = $_POST['ajax_action'];

    try {
        // A. Terima potongan (chunk) file APK
        if ($ajaxAct === 'upload_chunk') {
            $uploadId = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($_POST['uploadId'] ?? ''));
            $chunkIndex = (int)($_POST['chunkIndex'] ?? 0);
            $totalChunks = (int)($_POST['totalChunks'] ?? 1);

            if ($uploadId === '' || !isset($_FILES['chunk'])) {
                throw new Exception("Parameter chunk tidak lengkap.");
            }
            if ($_FILES['chunk']['error'] !== UPLOAD_ERR_OK) {
                throw new Exception("Gagal menerima potongan #" . ($chunkIndex + 1) . " (Kode: " . $_FILES['chunk']['error'] . ")");
            }

            $tempFile = rtrim($releasesDir, '/\\') . DIRECTORY_SEPARATOR . "part_{$uploadId}.tmp";
            if ($chunkIndex === 0 && file_exists($tempFile)) {
                @unlink($tempFile);
            }

            $in = @fopen($_FILES['chunk']['tmp_name'], 'rb');
            $out = @fopen($tempFile, $chunkIndex === 0 ? 'wb' : 'ab');
            if (!$in || !$out) {
                if ($in) fclose($in);
                if ($out) fclose($out);
                throw new Exception("Gagal menulis ke folder api/releases/. Pastikan izin folder 0755/0777.");
            }
            stream_copy_to_stream($in, $out);
            fclose($in);
            fclose($out);

            echo json_encode([
                'success' => true,
                'chunkIndex' => $chunkIndex,
                'receivedBytes' => filesize($tempFile),
            ]);
            exit;
        }

        // B. Gabungkan / Finalisasi File APK & Simpan ke Database
        if ($ajaxAct === 'finalize_release') {
            $uploadId = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($_POST['uploadId'] ?? ''));
            $versionCode = (int)($_POST['versionCode'] ?? 0);
            $versionName = trim((string)($_POST['versionName'] ?? ''));
            $changelog = trim((string)($_POST['changelog'] ?? ''));
            $externalUrl = trim((string)($_POST['apkUrl'] ?? ''));
            $forceUpdate = !empty($_POST['forceUpdate']) ? 1 : 0;

            if ($versionCode <= 0 || $versionName === '') {
                throw new Exception("Version Code dan Version Name wajib diisi.");
            }

            $apkFileName = '';
            $fileSize = 0;
            $sha256 = '';
            $finalApkUrl = $externalUrl;

            if ($uploadId !== '') {
                $tempFile = rtrim($releasesDir, '/\\') . DIRECTORY_SEPARATOR . "part_{$uploadId}.tmp";
                if (!is_file($tempFile) || filesize($tempFile) < 102400) {
                    throw new Exception("File APK hasil upload tidak ditemukan atau belum lengkap.");
                }
                $expectedSize = (int)($_POST['expectedSize'] ?? 0);
                if ($expectedSize > 0 && (int)filesize($tempFile) !== $expectedSize) {
                    @unlink($tempFile);
                    throw new Exception("Ukuran file APK di server (" . filesize($tempFile) . " B) tidak sesuai dengan file asli (" . $expectedSize . " B). Silakan upload ulang.");
                }
                $fh = @fopen($tempFile, 'rb');
                $magic = $fh ? @fread($fh, 4) : '';
                if ($fh) @fclose($fh);
                if ($magic !== "PK\x03\x04") {
                    @unlink($tempFile);
                    throw new Exception("File yang diunggah bukan arsip APK yang valid (Header ZIP tidak cocok).");
                }

                $safeVer = preg_replace('/[^0-9A-Za-z._-]/', '_', $versionName);
                $apkFileName = "SeedLoc_v{$safeVer}_b{$versionCode}_" . time() . ".apk";
                $destPath = rtrim($releasesDir, '/\\') . DIRECTORY_SEPARATOR . $apkFileName;

                if (!@rename($tempFile, $destPath)) {
                    if (!@copy($tempFile, $destPath)) {
                        throw new Exception("Gagal menyimpan file APK final di folder api/releases/.");
                    }
                    @unlink($tempFile);
                }

                $fileSize = (int)filesize($destPath);
                $sha256 = hash_file('sha256', $destPath) ?: '';
                $finalApkUrl = $apiBaseUrl . 'index.php?path=app_download';
            } elseif ($externalUrl === '') {
                throw new Exception("Silakan pilih file .apk untuk diupload ATAU masukkan Link URL APK.");
            }

            $pdo->beginTransaction();
            $pdo->exec("UPDATE app_versions SET isActive = 0");
            $st = $pdo->prepare("INSERT INTO app_versions (versionCode, versionName, apkFileName, apkUrl, fileSize, sha256, changelog, forceUpdate, isActive) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)");
            $st->execute([$versionCode, $versionName, $apkFileName, $finalApkUrl, $fileSize, $sha256, $changelog, $forceUpdate]);
            $newId = (int)$pdo->lastInsertId();
            if ($apkFileName !== '') {
                $finalApkUrl = $apiBaseUrl . 'index.php?path=app_download&id=' . $newId;
                $pdo->prepare("UPDATE app_versions SET apkUrl = ? WHERE id = ?")->execute([$finalApkUrl, $newId]);
            }
            $pdo->commit();

            echo json_encode([
                'success' => true,
                'message' => "Rilis SeedLoc v{$versionName} (Build #{$versionCode}) berhasil dipublikasikan!",
            ]);
            exit;
        }
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        exit;
    }
}

$flashMsg = '';
$flashType = 'success';

if (isset($_GET['msg']) && $_GET['msg'] !== '') {
    $flashMsg = (string)$_GET['msg'];
    $flashType = 'success';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['form_action'])) {
    $act = $_POST['form_action'];

    // Aktifkan / Jadikan Versi Utama
    if ($act === 'set_active') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id > 0) {
            $pdo->beginTransaction();
            $pdo->exec("UPDATE app_versions SET isActive = 0");
            $pdo->prepare("UPDATE app_versions SET isActive = 1 WHERE id = ?")->execute([$id]);
            $pdo->commit();
            $flashMsg = "Versi aktif berhasil diubah.";
        }
    }
    // Toggle Force Update
    elseif ($act === 'toggle_force') {
        $id = (int)($_POST['id'] ?? 0);
        $val = (int)($_POST['forceUpdate'] ?? 0);
        if ($id > 0) {
            $pdo->prepare("UPDATE app_versions SET forceUpdate = ? WHERE id = ?")->execute([$val, $id]);
            $flashMsg = $val ? "Mode Wajib Update (Force Update) diaktifkan." : "Mode Wajib Update dinonaktifkan.";
        }
    }
    // Hapus Versi
    elseif ($act === 'delete_release') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id > 0) {
            $st = $pdo->prepare("SELECT apkFileName FROM app_versions WHERE id = ?");
            $st->execute([$id]);
            $fn = $st->fetchColumn();
            if ($fn) {
                $fp = rtrim($releasesDir, '/\\') . DIRECTORY_SEPARATOR . basename($fn);
                if (is_file($fp)) @unlink($fp);
            }
            $pdo->prepare("DELETE FROM app_versions WHERE id = ?")->execute([$id]);
            $flashMsg = "Data rilis berhasil dihapus.";
        }
    }
}

$releases = $pdo->query("SELECT * FROM app_versions ORDER BY versionCode DESC, id DESC")->fetchAll(PDO::FETCH_ASSOC);
$activeRelease = null;
$maxCode = 1;
foreach ($releases as $r) {
    if ((int)$r['versionCode'] > $maxCode) $maxCode = (int)$r['versionCode'];
    if ((int)$r['isActive'] === 1 && $activeRelease === null) $activeRelease = $r;
}
$suggestedCode = $maxCode + 1;
$suggestedName = '1.0.' . ($suggestedCode - 1);
if ($activeRelease && preg_match('/^(\d+)\.(\d+)\.(\d+)$/', $activeRelease['versionName'], $m)) {
    $suggestedName = $m[1] . '.' . $m[2] . '.' . ((int)$m[3] + 1);
}

function fmtBytes($bytes) {
    $bytes = (int)$bytes;
    if ($bytes <= 0) return '-';
    if ($bytes >= 1048576) return number_format($bytes / 1048576, 2) . ' MB';
    if ($bytes >= 1024) return number_format($bytes / 1024, 1) . ' KB';
    return $bytes . ' B';
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Auto-Update Aplikasi (OTA) — SeedLoc Admin</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; font-family: 'Segoe UI', system-ui, sans-serif; background: #f1f5f9; color: #0f172a; }
        .topbar { background: linear-gradient(135deg, #1b5e20, #2e7d32); color: #fff; padding: 16px 28px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; box-shadow: 0 2px 10px rgba(0,0,0,0.12); }
        .topbar h1 { margin: 0; font-size: 20px; display: flex; align-items: center; gap: 10px; }
        .topbar a { color: #fff; text-decoration: none; background: rgba(255,255,255,0.16); padding: 8px 14px; border-radius: 8px; font-size: 13px; font-weight: 600; }
        .topbar a:hover { background: rgba(255,255,255,0.25); }
        .container { max-width: 1250px; margin: 24px auto; padding: 0 20px; }
        .grid-top { display: grid; grid-template-columns: 1.2fr 0.8fr; gap: 20px; margin-bottom: 24px; }
        @media (max-width: 900px) { .grid-top { grid-template-columns: 1fr; } }
        .card { background: #fff; border-radius: 14px; padding: 22px; box-shadow: 0 2px 8px rgba(15,23,42,0.06); border: 1px solid #e2e8f0; }
        .card h2 { margin: 0 0 6px 0; font-size: 17px; color: #1e293b; display: flex; align-items: center; gap: 8px; }
        .sub { font-size: 13px; color: #64748b; margin-bottom: 18px; }
        .form-row { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; margin-bottom: 14px; }
        .form-group { margin-bottom: 14px; }
        label { display: block; font-size: 12px; font-weight: 700; color: #334155; margin-bottom: 6px; text-transform: uppercase; letter-spacing: 0.4px; }
        input[type="text"], input[type="number"], input[type="url"], textarea, input[type="file"] {
            width: 100%; padding: 10px 12px; border: 1.5px solid #cbd5e1; border-radius: 8px; font-size: 14px; font-family: inherit;
        }
        textarea { resize: vertical; min-height: 85px; }
        .btn { display: inline-flex; align-items: center; gap: 7px; padding: 10px 16px; border-radius: 8px; font-size: 13px; font-weight: 700; border: none; cursor: pointer; text-decoration: none; }
        .btn:disabled { opacity: 0.6; cursor: not-allowed; }
        .btn-green { background: #2e7d32; color: #fff; }
        .btn-green:hover:not(:disabled) { background: #1b5e20; }
        .btn-blue { background: #0284c7; color: #fff; }
        .btn-outline { background: #f8fafc; color: #334155; border: 1px solid #cbd5e1; }
        .btn-red { background: #fee2e2; color: #b91c1c; }
        .alert { padding: 14px 18px; border-radius: 10px; margin-bottom: 20px; font-weight: 600; font-size: 14px; }
        .alert-success { background: #dcfce7; color: #166534; border: 1px solid #86efac; }
        .alert-error { background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; }
        .badge { display: inline-flex; align-items: center; gap: 5px; padding: 4px 10px; border-radius: 999px; font-size: 11px; font-weight: 700; }
        .badge-active { background: #dcfce7; color: #166534; }
        .badge-force { background: #fef3c7; color: #92400e; }
        .badge-old { background: #f1f5f9; color: #64748b; }
        table { width: 100%; border-collapse: collapse; font-size: 13px; }
        th, td { padding: 12px 14px; text-align: left; border-bottom: 1px solid #e2e8f0; }
        th { background: #f8fafc; font-weight: 700; color: #475569; font-size: 12px; text-transform: uppercase; }
        .progress-wrap { display: none; margin: 14px 0; background: #f8fafc; border: 1px solid #cbd5e1; border-radius: 10px; padding: 12px 14px; }
        .progress-bar-bg { width: 100%; height: 12px; background: #e2e8f0; border-radius: 999px; overflow: hidden; margin-top: 8px; }
        .progress-bar-fill { height: 100%; width: 0%; background: linear-gradient(90deg, #2e7d32, #16a34a); transition: width 0.2s ease; }
        <?= admin_shell_styles() ?>
        .container { max-width: 1220px; width: 100%; margin: 0; padding: 0; }
    </style>
</head>
<body>
    <?php admin_shell_sidebar('app_update'); ?>
    <main class="main">
        <div class="seedloc-page-header">
            <div>
                <h2><i class="fas fa-mobile-screen-button" style="color:#2E7D32;"></i> Update Aplikasi Android (OTA)</h2>
                <small>Kelola rilis APK versi baru &amp; distribusi update otomatis ke HP petugas lapangan</small>
            </div>
            <div style="display:flex; gap:10px; flex-wrap:wrap;">
                <a href="<?= htmlspecialchars($apiBaseUrl . 'index.php?path=app_version') ?>" target="_blank" class="btn btn-outline"><i class="fas fa-code"></i> Cek JSON API</a>
            </div>
        </div>

    <div class="container">
        <?php if ($flashMsg !== ''): ?>
            <div class="alert <?= $flashType === 'error' ? 'alert-error' : 'alert-success' ?>">
                <i class="fas <?= $flashType === 'error' ? 'fa-circle-exclamation' : 'fa-circle-check' ?>"></i>
                <?= htmlspecialchars($flashMsg) ?>
            </div>
        <?php endif; ?>

        <div id="jsErrorBox" class="alert alert-error" style="display:none;"></div>

        <div class="grid-top">
            <!-- Form Upload & Rilis Baru (Chunked Upload Tanpa Batas Ukuran) -->
            <div class="card">
                <h2><i class="fas fa-cloud-arrow-up" style="color:#2e7d32;"></i> Rilis Update Aplikasi Baru</h2>
                <div class="sub">
                    Dilengkapi sistem <b>Smart Chunked Upload (per 2 MB)</b> sehingga file APK besar (75 MB – 200+ MB) bisa langsung diupload tanpa terhalang batas 10 MB server.
                </div>

                <form id="releaseForm" onsubmit="return handleReleaseSubmit(event);">
                    <div class="form-row">
                        <div>
                            <label>Version Code (Angka Build) *</label>
                            <input type="number" id="inpVersionCode" name="versionCode" value="<?= (int)$suggestedCode ?>" min="1" required>
                            <small style="color:#64748b; font-size:11px;">Wajib lebih besar dari versi sebelumnya (misal: <?= (int)$suggestedCode ?>)</small>
                        </div>
                        <div>
                            <label>Version Name (Label Versi) *</label>
                            <input type="text" id="inpVersionName" name="versionName" value="<?= htmlspecialchars($suggestedName) ?>" placeholder="Contoh: 1.1.0" required>
                            <small style="color:#64748b; font-size:11px;">Sesuai <code>version: <?= htmlspecialchars($suggestedName) ?>+<?= (int)$suggestedCode ?></code> di pubspec.yaml</small>
                        </div>
                    </div>

                    <div class="form-group">
                        <label>Opsi 1: Pilih File APK (Bebas Ukuran — Otomatis Dipotong per 2 MB)</label>
                        <input type="file" id="inpApkFile" name="apk_file" accept=".apk,application/vnd.android.package-archive">
                        <small id="fileSizeHint" style="color:#166534; font-weight:600; font-size:11.5px; display:none; margin-top:4px;"></small>
                    </div>

                    <div class="form-group">
                        <label>Opsi 2: Link URL APK Eksternal (Opsional jika tidak pilih file di atas)</label>
                        <input type="url" id="inpApkUrl" name="apkUrl" placeholder="https://.../SeedLoc-release.apk (Kosongkan jika upload file di atas)">
                    </div>

                    <div class="form-group">
                        <label>Catatan Pembaruan (Changelog)</label>
                        <textarea id="inpChangelog" name="changelog" placeholder="- Desain baru QR Blanko 4x4 cm berbasis Group Project&#10;- Perbaikan sinkronisasi data lapangan">- Desain baru QR Blanko 4x4 cm berbasis Group Project
- Peningkatan stabilitas sinkronisasi & pemantauan pohon</textarea>
                    </div>

                    <div class="form-group" style="background:#fffbeb; border:1px solid #fde68a; padding:12px 14px; border-radius:10px;">
                        <label style="display:flex; align-items:center; gap:8px; margin:0; cursor:pointer; text-transform:none; font-size:13px; color:#92400e;">
                            <input type="checkbox" id="inpForceUpdate" name="forceUpdate" value="1" checked style="width:17px; height:17px;">
                            <span><b>Wajib Update (Force Update)</b> — Petugas harus meng-install versi ini sebelum bisa lanjut menggunakan aplikasi.</span>
                        </label>
                    </div>

                    <div id="uploadProgressBox" class="progress-wrap">
                        <div style="display:flex; justify-content:space-between; font-size:13px; font-weight:700; color:#1e293b;">
                            <span id="uploadProgressText">Mengunggah APK ke Server...</span>
                            <span id="uploadProgressPct">0%</span>
                        </div>
                        <div class="progress-bar-bg">
                            <div id="uploadProgressFill" class="progress-bar-fill"></div>
                        </div>
                        <div id="uploadChunkDetail" style="font-size:11.5px; color:#64748b; margin-top:6px;">Menyiapkan potongan file...</div>
                    </div>

                    <button type="submit" id="btnSubmitRelease" class="btn btn-green" style="width:100%; justify-content:center; padding:13px; font-size:14px;">
                        <i class="fas fa-rocket"></i> Publikasikan &amp; Aktifkan Auto-Update
                    </button>
                </form>
            </div>

            <!-- Panel Status Versi Aktif -->
            <div class="card" style="display:flex; flex-direction:column; justify-content:space-between;">
                <div>
                    <h2><i class="fas fa-broadcast-tower" style="color:#0284c7;"></i> Status Versi Aktif di Server</h2>
                    <div class="sub">Informasi versi yang saat ini diterima oleh seluruh perangkat Android petugas.</div>

                    <?php if ($activeRelease): 
                        $dlUrl = !empty($activeRelease['apkFileName'])
                            ? ($apiBaseUrl . 'index.php?path=app_download&id=' . (int)$activeRelease['id'])
                            : $activeRelease['apkUrl'];
                    ?>
                        <div style="background:#f8fafc; border:1.5px solid #cbd5e1; border-radius:12px; padding:16px; margin-bottom:16px;">
                            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px;">
                                <div>
                                    <div style="font-size:22px; font-weight:800; color:#0f172a;">
                                        v<?= htmlspecialchars($activeRelease['versionName']) ?>
                                        <span style="font-size:13px; color:#475569; font-weight:600;">(Build #<?= (int)$activeRelease['versionCode'] ?>)</span>
                                    </div>
                                    <div style="font-size:12px; color:#64748b; margin-top:2px;">
                                        Dirilis: <?= htmlspecialchars($activeRelease['createdAt']) ?> &bull; Ukuran: <?= fmtBytes($activeRelease['fileSize']) ?>
                                    </div>
                                </div>
                                <span class="badge badge-active"><i class="fas fa-check-circle"></i> AKTIF</span>
                            </div>

                            <?php if ((int)$activeRelease['forceUpdate'] === 1): ?>
                                <div class="badge badge-force" style="margin-bottom:10px;">
                                    <i class="fas fa-shield-halved"></i> Wajib Update (Force Update Aktif)
                                </div>
                            <?php endif; ?>

                            <div style="font-size:12px; background:#fff; border:1px solid #e2e8f0; border-radius:8px; padding:10px; white-space:pre-line; color:#334155;">
                                <?= htmlspecialchars($activeRelease['changelog'] ?: 'Tidak ada catatan rilis.') ?>
                            </div>

                            <div style="display:flex; gap:12px; align-items:center; margin-top:14px;">
                                <div id="apkQrBox" style="background:#fff; padding:8px; border:1px solid #e2e8f0; border-radius:8px;"></div>
                                <div style="flex:1;">
                                    <div style="font-size:12px; font-weight:700; color:#1e293b; margin-bottom:6px;">Scan QR untuk Download APK Langsung</div>
                                    <a href="<?= htmlspecialchars($dlUrl) ?>" class="btn btn-blue" style="width:100%; justify-content:center; margin-bottom:6px;">
                                        <i class="fas fa-download"></i> Download File APK
                                    </a>
                                    <div style="font-size:11px; color:#64748b; word-break:break-all;">
                                        Endpoint: <code><?= htmlspecialchars($apiBaseUrl . 'app_version') ?></code>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <script>
                            new QRCode(document.getElementById("apkQrBox"), {
                                text: <?= json_encode($dlUrl) ?>,
                                width: 96,
                                height: 96,
                                correctLevel: QRCode.CorrectLevel.M
                            });
                        </script>
                    <?php else: ?>
                        <div style="padding:32px 16px; text-align:center; background:#f8fafc; border-radius:12px; border:1.5px dashed #cbd5e1; color:#64748b;">
                            <i class="fas fa-box-open" style="font-size:32px; margin-bottom:10px; color:#94a3b8;"></i>
                            <div style="font-weight:700; color:#334155;">Belum Ada Rilis APK di Server</div>
                            <p style="font-size:12px; margin:6px 0 0;">Silakan upload file APK pertama Anda melalui formulir di samping.</p>
                        </div>
                    <?php endif; ?>
                </div>

                <div style="background:#eff6ff; border:1px solid #bfdbfe; border-radius:10px; padding:12px 14px; font-size:12px; color:#1e3a8a;">
                    <b><i class="fas fa-circle-info"></i> Panduan Build Flutter untuk Update:</b><br>
                    Saat membuat versi baru, naikkan angka di <code>pubspec.yaml</code> (misal <code>version: <?= htmlspecialchars($suggestedName) ?>+<?= (int)$suggestedCode ?></code>) lalu jalankan:<br>
                    <code style="background:#dbeafe; padding:2px 6px; border-radius:4px; display:inline-block; margin-top:4px;">flutter build apk --release</code>
                </div>
            </div>
        </div>

        <!-- Tabel Riwayat Rilis -->
        <div class="card">
            <h2><i class="fas fa-clock-rotate-left" style="color:#475569;"></i> Riwayat Versi Aplikasi</h2>
            <div class="sub">Daftar seluruh versi APK yang pernah diunggah ke server. Anda bisa melakukan rollback kapan saja.</div>

            <div style="overflow-x:auto;">
                <table>
                    <thead>
                        <tr>
                            <th>Versi</th>
                            <th>Build Code</th>
                            <th>Ukuran &amp; File</th>
                            <th>Changelog</th>
                            <th>Mode Update</th>
                            <th>Status</th>
                            <th style="text-align:right;">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($releases)): ?>
                            <tr><td colspan="7" style="text-align:center; padding:24px; color:#94a3b8;">Belum ada riwayat rilis aplikasi.</td></tr>
                        <?php else: foreach ($releases as $rel): 
                            $isAct = ((int)$rel['isActive'] === 1);
                            $isForce = ((int)$rel['forceUpdate'] === 1);
                            $rowDl = !empty($rel['apkFileName'])
                                ? ($apiBaseUrl . 'index.php?path=app_download&id=' . (int)$rel['id'])
                                : $rel['apkUrl'];
                        ?>
                            <tr>
                                <td><b>v<?= htmlspecialchars($rel['versionName']) ?></b><br><small style="color:#64748b;"><?= htmlspecialchars($rel['createdAt']) ?></small></td>
                                <td><code>#<?= (int)$rel['versionCode'] ?></code></td>
                                <td>
                                    <?= fmtBytes($rel['fileSize']) ?><br>
                                    <small style="color:#64748b;"><?= htmlspecialchars($rel['apkFileName'] ?: 'Link Eksternal') ?></small>
                                </td>
                                <td style="max-width:300px; white-space:pre-line; font-size:12px; color:#334155;"><?= htmlspecialchars($rel['changelog']) ?></td>
                                <td>
                                    <form method="post" style="display:inline;">
                                        <input type="hidden" name="form_action" value="toggle_force">
                                        <input type="hidden" name="id" value="<?= (int)$rel['id'] ?>">
                                        <input type="hidden" name="forceUpdate" value="<?= $isForce ? 0 : 1 ?>">
                                        <button type="submit" class="btn btn-outline" style="padding:5px 10px; font-size:11px;">
                                            <i class="fas <?= $isForce ? 'fa-lock' : 'fa-lock-open' ?>" style="color:<?= $isForce ? '#d97706' : '#64748b' ?>;"></i>
                                            <?= $isForce ? 'Wajib (Force)' : 'Opsional' ?>
                                        </button>
                                    </form>
                                </td>
                                <td>
                                    <?php if ($isAct): ?>
                                        <span class="badge badge-active"><i class="fas fa-check"></i> Aktif</span>
                                    <?php else: ?>
                                        <span class="badge badge-old">Arsip</span>
                                    <?php endif; ?>
                                </td>
                                <td style="text-align:right; white-space:nowrap;">
                                    <a href="<?= htmlspecialchars($rowDl) ?>" class="btn btn-outline" style="padding:6px 10px;" title="Download APK"><i class="fas fa-download"></i></a>
                                    <?php if (!$isAct): ?>
                                        <form method="post" style="display:inline;">
                                            <input type="hidden" name="form_action" value="set_active">
                                            <input type="hidden" name="id" value="<?= (int)$rel['id'] ?>">
                                            <button type="submit" class="btn btn-green" style="padding:6px 10px;" title="Jadikan Versi Aktif"><i class="fas fa-check"></i> Aktifkan</button>
                                        </form>
                                    <?php endif; ?>
                                    <form method="post" style="display:inline;" onsubmit="return confirm('Hapus rilis versi ini?');">
                                        <input type="hidden" name="form_action" value="delete_release">
                                        <input type="hidden" name="id" value="<?= (int)$rel['id'] ?>">
                                        <button type="submit" class="btn btn-red" style="padding:6px 10px;" title="Hapus"><i class="fas fa-trash"></i></button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <script>
        const CHUNK_SIZE = 2 * 1024 * 1024; // 2 MB per potongan (aman untuk server dengan limit 10MB atau bahkan 2MB)

        function formatMB(bytes) {
            return (bytes / (1024 * 1024)).toFixed(2) + ' MB';
        }

        document.getElementById('inpApkFile').addEventListener('change', function() {
            const hint = document.getElementById('fileSizeHint');
            if (this.files && this.files[0]) {
                const f = this.files[0];
                const chunks = Math.ceil(f.size / CHUNK_SIZE);
                hint.style.display = 'block';
                hint.textContent = `File dipilih: ${f.name} (${formatMB(f.size)}) — Akan diunggah otomatis dalam ${chunks} bagian (@ 2 MB).`;
            } else {
                hint.style.display = 'none';
            }
        });

        async function handleReleaseSubmit(e) {
            e.preventDefault();
            const errBox = document.getElementById('jsErrorBox');
            errBox.style.display = 'none';

            const versionCode = document.getElementById('inpVersionCode').value.trim();
            const versionName = document.getElementById('inpVersionName').value.trim();
            const apkUrl = document.getElementById('inpApkUrl').value.trim();
            const changelog = document.getElementById('inpChangelog').value.trim();
            const forceUpdate = document.getElementById('inpForceUpdate').checked ? '1' : '0';
            const fileInput = document.getElementById('inpApkFile');
            const file = (fileInput.files && fileInput.files[0]) ? fileInput.files[0] : null;

            if (!file && !apkUrl) {
                errBox.textContent = 'Silakan pilih file .apk untuk diupload ATAU isi Link URL APK Eksternal.';
                errBox.style.display = 'block';
                return false;
            }

            if (file && !file.name.toLowerCase().endsWith('.apk')) {
                errBox.textContent = 'File yang dipilih harus berformat .apk';
                errBox.style.display = 'block';
                return false;
            }

            const btn = document.getElementById('btnSubmitRelease');
            const progBox = document.getElementById('uploadProgressBox');
            const progFill = document.getElementById('uploadProgressFill');
            const progPct = document.getElementById('uploadProgressPct');
            const progText = document.getElementById('uploadProgressText');
            const progDetail = document.getElementById('uploadChunkDetail');

            btn.disabled = true;
            progBox.style.display = 'block';

            try {
                let uploadId = '';

                if (file) {
                    uploadId = 'apk_' + Date.now() + '_' + Math.random().toString(36).substring(2, 8);
                    const totalChunks = Math.ceil(file.size / CHUNK_SIZE);

                    for (let i = 0; i < totalChunks; i++) {
                        const start = i * CHUNK_SIZE;
                        const end = Math.min(file.size, start + CHUNK_SIZE);
                        const chunkBlob = file.slice(start, end);

                        const fd = new FormData();
                        fd.append('ajax_action', 'upload_chunk');
                        fd.append('uploadId', uploadId);
                        fd.append('chunkIndex', i);
                        fd.append('totalChunks', totalChunks);
                        fd.append('chunk', chunkBlob, file.name + '.part' + i);

                        progText.textContent = `Mengunggah APK ke Server (Bagian ${i + 1} / ${totalChunks})...`;
                        progDetail.textContent = `Terkirim: ${formatMB(start)} dari ${formatMB(file.size)}`;

                        const res = await fetch('app_update.php', {
                            method: 'POST',
                            body: fd
                        });
                        const data = await res.json();
                        if (!res.ok || !data.success) {
                            throw new Error(data.message || `Gagal mengunggah bagian #${i + 1}`);
                        }

                        const pct = Math.round(((i + 1) / totalChunks) * 100);
                        progFill.style.width = pct + '%';
                        progPct.textContent = pct + '%';
                        progDetail.textContent = `Terkirim: ${formatMB(end)} dari ${formatMB(file.size)}`;
                    }
                }

                progText.textContent = 'Memverifikasi SHA-256 & Menyimpan Rilis...';
                progFill.style.width = '100%';
                progPct.textContent = '100%';

                const finFd = new FormData();
                finFd.append('ajax_action', 'finalize_release');
                finFd.append('uploadId', uploadId);
                if (file) finFd.append('expectedSize', String(file.size));
                finFd.append('versionCode', versionCode);
                finFd.append('versionName', versionName);
                finFd.append('apkUrl', apkUrl);
                finFd.append('changelog', changelog);
                if (forceUpdate === '1') finFd.append('forceUpdate', '1');

                const finRes = await fetch('app_update.php', {
                    method: 'POST',
                    body: finFd
                });
                const finData = await finRes.json();
                if (!finRes.ok || !finData.success) {
                    throw new Error(finData.message || 'Gagal menyimpan rilis APK.');
                }

                window.location.href = 'app_update.php?msg=' + encodeURIComponent(finData.message);
            } catch (err) {
                errBox.textContent = err.message || String(err);
                errBox.style.display = 'block';
                btn.disabled = false;
            }
            return false;
        }
    </script>
    </main>
</body>
</html>
