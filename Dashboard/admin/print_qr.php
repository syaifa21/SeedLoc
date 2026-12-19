<?php
@set_time_limit(0);
@ini_set('memory_limit', '1024M');
require_once 'config.php';
require_auth();

if (!isset($_POST['qr_ids']) && !isset($_POST['qr_ids_json']) && !isset($_POST['qr_blank_ids'])) {
    die("Tidak ada data QR yang dipilih.");
}

$ids = isset($_POST['qr_ids_json']) ? json_decode($_POST['qr_ids_json'], true) : ($_POST['qr_blank_ids'] ?? $_POST['qr_ids']);
if (empty($ids) || !is_array($ids)) {
    die("Format data QR tidak valid.");
}

if (!function_exists('qr_ensure_schema')) {
    die("File api/qr_helper.php tidak ditemukan. Pastikan folder api ikut ter-upload.");
}
qr_ensure_schema($pdo);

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

$qrData = [];
if (isset($_POST['qr_projectId']) || isset($_POST['qr_blank_ids']) || isset($_POST['qr_groupId']) || isset($_POST['qr_blank_ids_mode']) || isset($_POST['qr_ids_json'])) {
    // Cetak QR blanko (id = qr_blanks.id). Terikat secara global ke Group Project (bebas lokasi & project di dalam grup).
    $pidFilter = isset($_POST['qr_projectId']) && (int)$_POST['qr_projectId'] > 0 ? (int)$_POST['qr_projectId'] : null;
    $ids = array_values(array_unique(array_map('intval', $ids)));
    foreach (array_chunk($ids, 1000) as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '?'));
        $sql = "SELECT q.id, q.projectId, q.status,
                       COALESCE(NULLIF(q.groupId, 0), p.groupId, 0) AS groupId,
                       COALESCE(NULLIF(pg.name, ''), NULLIF(p.activityName, ''), CASE WHEN COALESCE(NULLIF(q.groupId, 0), p.groupId, 0) > 0 THEN CONCAT('Group #', COALESCE(NULLIF(q.groupId, 0), p.groupId, 0)) ELSE CONCAT('Project #', q.projectId) END) AS groupName,
                       COALESCE(p.activityName, '') AS activityName,
                       COALESCE(NULLIF(g.locationName, ''), NULLIF(q.locationName, ''), p.locationName, '') AS locationName,
                       COALESCE(g.itemType, '') AS itemType
                FROM qr_blanks q
                LEFT JOIN geotags g ON g.id = q.geotagId
                LEFT JOIN projects p ON p.projectId = q.projectId
                LEFT JOIN project_groups pg ON pg.id = COALESCE(NULLIF(q.groupId, 0), p.groupId)
                WHERE q.id IN ($placeholders)
                ORDER BY groupName ASC, q.id ASC";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($chunk);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($pidFilter !== null && (int)$row['projectId'] > 0 && (int)$row['projectId'] !== $pidFilter) continue;
            $qid = (int)$row['id'];
            $pid = (int)$row['projectId'];
            $gid = (int)$row['groupId'];
            $grpName = trim((string)$row['groupName']);
            if ($grpName === '') $grpName = $gid > 0 ? "Group #$gid" : "Project #$pid";
            $qrData[] = [
                'id'           => $qid,
                'projectId'    => $pid,
                'groupId'      => $gid,
                'groupName'    => $grpName,
                'activityName' => (string)$row['activityName'],
                'locationName' => (string)$row['locationName'],
                'itemType'     => (string)$row['itemType'],
                'status'       => (string)$row['status'],
                'groupCode'    => qr_group_code($grpName, $gid, $pid),
                'trackingCode' => qr_tracking_code($qid, $grpName, $pid, $gid),
                't'            => qr_token($qid, $pid, $gid),
            ];
        }
    }
} else {
    // Cetak QR untuk baris geotag terpilih (mis. bibit yang dipantau khusus).
    $ensured = qr_ensure_for_geotags($pdo, $ids);
    foreach ($ensured as $q) {
        $qid = (int)$q['qrId'];
        $pid = (int)$q['projectId'];
        $gid = (int)($q['groupId'] ?? 0);
        $grpName = trim((string)($q['groupName'] ?? ''));
        if ($grpName === '') {
            $grpName = trim((string)($q['activityName'] ?? '')) ?: ($gid > 0 ? "Group #$gid" : "Project #$pid");
        }
        $qrData[] = [
            'id'           => $qid,
            'projectId'    => $pid,
            'groupId'      => $gid,
            'groupName'    => $grpName,
            'activityName' => (string)($q['activityName'] ?? ''),
            'locationName' => (string)($q['locationName'] ?? ''),
            'itemType'     => (string)($q['itemType'] ?? ''),
            'status'       => 'used',
            'groupCode'    => qr_group_code($grpName, $gid, $pid),
            'trackingCode' => qr_tracking_code($qid, $grpName, $pid, $gid),
            't'            => !empty($q['legacy']) ? '' : qr_token($qid, $pid, $gid),
        ];
    }
}

if (empty($qrData)) {
    die("Data QR tidak ditemukan.");
}

// Urutkan berdasarkan Group Project lalu ID agar setiap Group Project terkumpul rapi & punya nomor urut
usort($qrData, function ($a, $b) {
    $cmp = strcasecmp($a['groupName'], $b['groupName']);
    if ($cmp !== 0) return $cmp;
    return $a['id'] <=> $b['id'];
});

// Hitung total & nomor urut per Group Project
$groupCounts = [];
foreach ($qrData as $item) {
    $gKey = $item['groupName'];
    $groupCounts[$gKey] = ($groupCounts[$gKey] ?? 0) + 1;
}
$groupSeq = [];
foreach ($qrData as &$item) {
    $gKey = $item['groupName'];
    $groupSeq[$gKey] = ($groupSeq[$gKey] ?? 0) + 1;
    $item['seqInGroup'] = $groupSeq[$gKey];
    $item['totalInGroup'] = $groupCounts[$gKey];
}
unset($item);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cetak Label QR 4x4 cm (Per Group Project) - SeedLoc</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@500;600;700;800&family=JetBrains+Mono:wght@700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/jszip/3.10.1/jszip.min.js"></script>
    <style>
        :root {
            --card-size: 40mm; /* Presisi 4 x 4 cm */
            --grid-gap: 2mm;
            --cut-border: 0.35mm dashed #64748B;
        }

        * {
            box-sizing: border-box;
            -webkit-print-color-adjust: exact !important;
            print-color-adjust: exact !important;
        }

        body {
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Arial, sans-serif;
            background: #E2E8F0;
            color: #0F172A;
            margin: 0;
            padding: 0;
        }

        /* ================= TOOLBAR KONTROL CETAK (NON-PRINT) ================= */
        .print-toolbar {
            background: #FFFFFF;
            border-bottom: 1px solid #CBD5E1;
            padding: 14px 24px;
            position: sticky;
            top: 0;
            z-index: 100;
            box-shadow: 0 4px 12px rgba(15, 23, 42, 0.08);
        }
        .toolbar-inner {
            max-width: 1280px;
            margin: 0 auto;
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 14px;
        }
        .toolbar-brand {
            display: flex;
            align-items: center;
            gap: 12px;
        }
        .toolbar-icon {
            width: 40px;
            height: 40px;
            border-radius: 10px;
            background: #1B5E20;
            color: #FFFFFF;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 18px;
        }
        .toolbar-title {
            font-size: 16px;
            font-weight: 800;
            margin: 0;
            color: #0F172A;
        }
        .toolbar-sub {
            font-size: 12px;
            color: #64748B;
            margin: 2px 0 0 0;
        }

        .toolbar-controls {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 10px;
        }
        .ctrl-group {
            display: flex;
            align-items: center;
            gap: 6px;
            background: #F8FAFC;
            border: 1px solid #E2E8F0;
            padding: 6px 10px;
            border-radius: 8px;
            font-size: 12px;
            font-weight: 600;
            color: #334155;
        }
        .ctrl-group select, .ctrl-group input[type="checkbox"] {
            font-family: inherit;
            font-size: 12px;
            font-weight: 600;
            color: #0F172A;
            border: 1px solid #CBD5E1;
            border-radius: 5px;
            padding: 3px 6px;
            background: #FFFFFF;
            cursor: pointer;
        }

        .btn-print-main {
            background: #1B5E20;
            color: #FFFFFF;
            border: none;
            border-radius: 8px;
            padding: 10px 18px;
            font-size: 13px;
            font-weight: 700;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            box-shadow: 0 3px 8px rgba(27, 94, 32, 0.25);
            transition: background 0.15s;
        }
        .btn-print-main:hover { background: #144318; }
        .btn-print-main:disabled { background: #94A3B8; cursor: not-allowed; box-shadow: none; }

        /* Tombol Export JPG / SVG */
        .btn-export {
            background: #FFFFFF;
            color: #0F172A;
            border: 1.5px solid #CBD5E1;
            border-radius: 8px;
            padding: 9px 14px;
            font-size: 12.5px;
            font-weight: 700;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 7px;
            transition: all 0.15s;
        }
        .btn-export:hover { border-color: #1B5E20; color: #1B5E20; background: #F0FDF4; }
        .btn-export:disabled { color: #94A3B8; border-color: #E2E8F0; background: #F8FAFC; cursor: not-allowed; }
        .btn-export .fa-file-image { color: #B45309; }
        .btn-export .fa-bezier-curve { color: #0D47A1; }

        /* Group Project Filter Pills */
        .group-bar {
            max-width: 1280px;
            margin: 10px auto 0;
            padding-top: 10px;
            border-top: 1px solid #F1F5F9;
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }
        .grp-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 4px 10px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 700;
            cursor: pointer;
            border: 1.5px solid #CBD5E1;
            background: #FFFFFF;
            color: #334155;
            transition: all 0.15s;
        }
        .grp-pill.active {
            background: #0F172A;
            color: #FFFFFF;
            border-color: #0F172A;
        }
        .grp-pill .grp-dot {
            width: 8px;
            height: 8px;
            border-radius: 50%;
            display: inline-block;
        }

        /* Progress Bar */
        .progress-banner {
            max-width: 560px;
            margin: 18px auto;
            background: #FFFFFF;
            padding: 16px 20px;
            border-radius: 12px;
            box-shadow: 0 4px 12px rgba(0,0,0,0.06);
            text-align: center;
        }
        .progress-track {
            width: 100%;
            height: 10px;
            background: #E2E8F0;
            border-radius: 99px;
            overflow: hidden;
            margin-top: 10px;
        }
        .progress-fill {
            width: 0%;
            height: 100%;
            background: #1B5E20;
            transition: width 0.15s ease;
        }

        /* ================= AREA KERTAS & SEKSI GROUP PROJECT ================= */
        .print-workspace {
            max-width: 210mm;
            margin: 20px auto 40px;
            padding: 8mm;
            background: #FFFFFF;
            box-shadow: 0 10px 30px rgba(15, 23, 42, 0.12);
            border-radius: 4px;
        }

        .group-section {
            margin-bottom: 6mm;
        }
        .group-section:last-child {
            margin-bottom: 0;
        }
        .group-section.page-break-grp {
            page-break-after: always;
            break-after: page;
        }
        .group-section.page-break-grp:last-child {
            page-break-after: auto;
            break-after: auto;
        }

        .group-section-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 2.5mm 3.5mm;
            margin-bottom: 3mm;
            border-radius: 2mm;
            background: #F8FAFC;
            border-left: 1.5mm solid var(--grp-color, #1B5E20);
            border-top: 0.25mm solid #CBD5E1;
            border-right: 0.25mm solid #CBD5E1;
            border-bottom: 0.25mm solid #CBD5E1;
        }
        .group-section-title {
            font-size: 10pt;
            font-weight: 800;
            color: #0F172A;
            display: flex;
            align-items: center;
            gap: 2mm;
            text-transform: uppercase;
            letter-spacing: 0.3px;
        }
        .group-section-meta {
            font-size: 8pt;
            font-weight: 700;
            color: #475569;
            font-family: 'JetBrains Mono', monospace;
        }

        .qr-grid {
            display: flex;
            flex-wrap: wrap;
            gap: var(--grid-gap);
            justify-content: flex-start;
        }

        /* ================= DESAIN KARTU QR 4x4 CM (40mm x 40mm) ================= */
        .qr-card-4x4 {
            width: 40mm;
            height: 40mm;
            background: #FFFFFF;
            border: var(--cut-border);
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            position: relative;
            overflow: hidden;
            page-break-inside: avoid;
            break-inside: avoid;
        }

        /* 1. Top Group Project Banner (6.6mm) */
        .qr-card-top {
            height: 6.6mm;
            min-height: 6.6mm;
            background: var(--grp-color, #1B5E20);
            color: #FFFFFF;
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0 1.4mm;
            gap: 1mm;
            border-bottom: 0.3mm solid #000000;
        }
        .qr-grp-name-wrap {
            display: flex;
            align-items: center;
            gap: 0.8mm;
            min-width: 0;
            flex: 1;
        }
        .qr-grp-icon {
            font-size: 5.5pt;
            flex-shrink: 0;
            opacity: 0.95;
        }
        .qr-grp-name {
            font-size: 6pt;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.15px;
            line-height: 1.05;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .qr-grp-code-badge {
            background: #FFFFFF;
            color: #000000;
            font-family: 'JetBrains Mono', monospace;
            font-size: 5.5pt;
            font-weight: 800;
            padding: 0.3mm 1.1mm;
            border-radius: 0.8mm;
            letter-spacing: 0.2px;
            flex-shrink: 0;
            line-height: 1;
        }

        /* 2. Middle QR Zone (24.6mm) */
        .qr-card-mid {
            height: 24.6mm;
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0.6mm 0.8mm;
            background: #FFFFFF;
            position: relative;
        }
        .qr-side-tag {
            writing-mode: vertical-rl;
            text-orientation: mixed;
            font-family: 'JetBrains Mono', monospace;
            font-size: 4.5pt;
            font-weight: 700;
            color: #334155;
            letter-spacing: 0.35px;
            text-transform: uppercase;
            user-select: none;
            line-height: 1;
        }
        .qr-side-tag.left {
            transform: rotate(180deg);
        }

        .qr-box-frame {
            width: 23.2mm;
            height: 23.2mm;
            padding: 1.1mm;
            background: #FFFFFF;
            border: 0.25mm solid #0F172A;
            border-radius: 1mm;
            display: flex;
            align-items: center;
            justify-content: center;
            position: relative;
        }
        .qr-canvas-holder {
            width: 21mm;
            height: 21mm;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .qr-canvas-holder img,
        .qr-canvas-holder canvas {
            width: 21mm !important;
            height: 21mm !important;
            display: block;
            image-rendering: pixelated;
        }

        /* 3. Bottom Tracking Bar (8.8mm) */
        .qr-card-bot {
            height: 8.8mm;
            min-height: 8.8mm;
            background: #F8FAFC;
            border-top: 0.35mm solid #0F172A;
            padding: 0.6mm 1.5mm 0.7mm;
            display: flex;
            flex-direction: column;
            justify-content: center;
        }
        .qr-track-primary {
            display: flex;
            align-items: baseline;
            justify-content: space-between;
            gap: 1mm;
        }
        .qr-tracking-code {
            font-family: 'JetBrains Mono', monospace;
            font-size: 7.8pt;
            font-weight: 800;
            color: #000000;
            letter-spacing: 0.2px;
            line-height: 1.1;
        }
        .qr-seq-pill {
            font-family: 'JetBrains Mono', monospace;
            font-size: 5.5pt;
            font-weight: 800;
            color: #0F172A;
            background: #E2E8F0;
            padding: 0.2mm 1mm;
            border-radius: 0.6mm;
            border: 0.2mm solid #94A3B8;
            line-height: 1.1;
        }
        .qr-track-secondary {
            display: flex;
            align-items: center;
            justify-content: space-between;
            font-size: 4.8pt;
            font-weight: 700;
            color: #334155;
            margin-top: 0.4mm;
            line-height: 1;
            text-transform: uppercase;
            letter-spacing: 0.15px;
        }

        /* Mode Hitam Putih Kontras Tinggi (Monochrome / Thermal) */
        body.mode-bw .qr-card-top {
            background: #000000 !important;
            color: #FFFFFF !important;
        }
        body.mode-bw .group-section-header {
            border-left-color: #000000 !important;
        }
        body.mode-bw .qr-card-bot {
            background: #FFFFFF !important;
        }

        /* Mode Sticker Thermal Roll 4x4 cm */
        body.paper-thermal .print-workspace {
            max-width: 40mm;
            padding: 0;
            margin: 10px auto;
            background: transparent;
            box-shadow: none;
        }
        body.paper-thermal .group-section-header {
            display: none !important;
        }
        body.paper-thermal .qr-grid {
            gap: 0 !important;
        }
        body.paper-thermal .qr-card-4x4 {
            page-break-after: always;
            break-after: page;
            margin-bottom: 4px;
        }

        /* ================= ATURAN CETAK (@media print) ================= */
        @page {
            size: A4 portrait;
            margin: 6mm;
        }

        @media print {
            body {
                background: #FFFFFF !important;
                margin: 0 !important;
                padding: 0 !important;
            }
            .print-toolbar,
            .progress-banner,
            #zipBatchModal {
                display: none !important;
            }
            .print-workspace {
                max-width: none !important;
                width: 100% !important;
                margin: 0 !important;
                padding: 0 !important;
                box-shadow: none !important;
                border-radius: 0 !important;
            }
            body.paper-thermal .qr-card-4x4 {
                margin-bottom: 0 !important;
                border: none !important;
            }
        }
    </style>
    <style id="dynamicPageStyle"></style>
</head>
<body>

    <!-- TOOLBAR PENGATURAN CETAK 4x4 CM -->
    <div class="print-toolbar">
        <div class="toolbar-inner">
            <div class="toolbar-brand">
                <div class="toolbar-icon">
                    <i class="fas fa-layer-group"></i>
                </div>
                <div>
                    <h1 class="toolbar-title">Desain Cetak QR 4&times;4 cm (Berbasis Group Project)</h1>
                    <p class="toolbar-sub" id="statusText">
                        Mempersiapkan <?= count($qrData) ?> label QR pada <?= count($groupCounts) ?> Group Project...
                    </p>
                </div>
            </div>

            <div class="toolbar-controls">
                <div class="ctrl-group" title="Ukuran kertas cetak">
                    <i class="fas fa-file-alt"></i>
                    <label for="paperSizeSelect">Kertas:</label>
                    <select id="paperSizeSelect" onchange="applyPrintSettings()">
                        <option value="a4-p" selected>A4 Portrait (20-24 QR/hal)</option>
                        <option value="a4-l">A4 Landscape</option>
                        <option value="f4-p">F4 / Folio</option>
                        <option value="thermal">Roll Stiker Thermal 4&times;4 cm</option>
                    </select>
                </div>

                <div class="ctrl-group" title="Jarak antar stiker 4x4 cm">
                    <i class="fas fa-arrows-alt-h"></i>
                    <label for="gapSelect">Jarak:</label>
                    <select id="gapSelect" onchange="applyPrintSettings()">
                        <option value="0mm">Rapat 0 mm (Sekali Potong)</option>
                        <option value="2mm" selected>Standar 2 mm</option>
                        <option value="4mm">Renggang 4 mm</option>
                    </select>
                </div>

                <div class="ctrl-group" title="Garis bantu potong">
                    <i class="fas fa-cut"></i>
                    <label for="borderSelect">Garis Potong:</label>
                    <select id="borderSelect" onchange="applyPrintSettings()">
                        <option value="dashed" selected>Putus-putus</option>
                        <option value="solid">Garis Tegas</option>
                        <option value="none">Tanpa Garis (Die-Cut)</option>
                    </select>
                </div>

                <div class="ctrl-group" title="Warna identifikasi Group Project">
                    <i class="fas fa-palette"></i>
                    <label for="colorModeSelect">Warna:</label>
                    <select id="colorModeSelect" onchange="applyPrintSettings()">
                        <option value="color" selected>Warna per Group Project</option>
                        <option value="bw">Hitam-Putih (Thermal/BW)</option>
                    </select>
                </div>

                <label class="ctrl-group" style="cursor:pointer;" title="Pisahkan halaman kertas untuk setiap Group Project agar tidak tercampur">
                    <input type="checkbox" id="splitGrpPageToggle" checked onchange="applyPrintSettings()">
                    <span>Pisah Halaman per Grup</span>
                </label>

                <label class="ctrl-group" style="cursor:pointer;" title="Tampilkan judul Group Project di atas lembar QR">
                    <input type="checkbox" id="showGrpHeaderToggle" checked onchange="applyPrintSettings()">
                    <span>Header Group Project</span>
                </label>

                <div class="ctrl-group" title="Atur berapa jumlah item QR di dalam setiap file ZIP saat Export JPG / SVG">
                    <i class="fas fa-file-archive" style="color:#0284C7;"></i>
                    <label for="zipChunkSelect">Isi per ZIP:</label>
                    <select id="zipChunkSelect" onchange="onZipChunkSelectChange()">
                        <option value="0" selected>Semua (1 ZIP)</option>
                        <option value="20">20 item / ZIP</option>
                        <option value="25">25 item / ZIP</option>
                        <option value="50">50 item / ZIP</option>
                        <option value="100">100 item / ZIP</option>
                        <option value="200">200 item / ZIP</option>
                        <option value="250">250 item / ZIP</option>
                        <option value="500">500 item / ZIP</option>
                        <option value="custom">Ketik Jumlah...</option>
                    </select>
                    <input type="number" id="zipChunkCustom" min="1" max="5000" value="50" placeholder="Jml"
                        style="display:none; width:68px; font-family:inherit; font-size:12px; font-weight:700; color:#0F172A; border:1px solid #0284C7; border-radius:5px; padding:3px 6px; background:#fff;"
                        oninput="updateZipExportButtonsLabel()" title="Masukkan jumlah item QR per file ZIP">
                </div>

                <button class="btn-export" id="exportJpgBtn" onclick="exportQr('jpg')" disabled title="Unduh label QR (sesuai filter grup & ukuran per ZIP) sebagai file JPG 300 DPI">
                    <i class="fas fa-file-image"></i> <span id="exportJpgBtnText">Export JPG</span>
                </button>
                <button class="btn-export" id="exportSvgBtn" onclick="exportQr('svg')" disabled title="Unduh label QR (sesuai filter grup & ukuran per ZIP) sebagai file SVG vektor 40×40 mm">
                    <i class="fas fa-bezier-curve"></i> <span id="exportSvgBtnText">Export SVG</span>
                </button>

                <button class="btn-print-main" id="printBtn" onclick="window.print()" disabled>
                    <i class="fas fa-print"></i> Cetak Sekarang (4&times;4 cm)
                </button>
            </div>
        </div>

        <!-- Bar Navigasi Batch Cetak Kertas (Otomatis muncul jika jumlah QR banyak, misal > 500 / 13.000 QR, agar browser tidak hang) -->
        <div class="group-bar" id="printBatchBar" style="<?= count($qrData) > 500 ? 'display:flex;' : 'display:none;' ?> background:#EFF6FF; padding:8px 12px; border-radius:8px; border:1px solid #BFDBFE; justify-content:space-between;">
            <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                <span style="font-size:12px; font-weight:800; color:#1E3A8A;">
                    <i class="fas fa-layer-group"></i> Mode Kertas Cetak Bertahap (Total <?= number_format(count($qrData)) ?> QR):
                </span>
                <label style="font-size:11.5px; font-weight:600; color:#334155;">Tampil Kertas per:</label>
                <select id="printPageSizeSelect" onchange="onPrintPageSizeChange()" style="font-size:12px; font-weight:700; padding:4px 8px; border-radius:6px; border:1px solid #93C5FD; background:#fff; color:#0F172A;">
                    <option value="200">200 QR / Batch Cetak</option>
                    <option value="500" <?= count($qrData) > 500 ? 'selected' : '' ?>>500 QR / Batch Cetak (Disarankan)</option>
                    <option value="1000">1.000 QR / Batch Cetak</option>
                    <option value="2000">2.000 QR / Batch Cetak</option>
                    <option value="0" <?= count($qrData) <= 500 ? 'selected' : '' ?>>Semua Sekaligus (<?= number_format(count($qrData)) ?> QR)</option>
                </select>

                <button type="button" class="grp-pill" id="btnPrevPrintBatch" onclick="stepPrintBatch(-1)" style="padding:4px 10px;">&laquo; Batch Sebelumnya</button>
                <select id="printBatchIndexSelect" onchange="renderPrintBatch(parseInt(this.value, 10))" style="font-size:12px; font-weight:700; padding:4px 10px; border-radius:6px; border:1px solid #2563EB; background:#fff; color:#1E3A8A;"></select>
                <button type="button" class="grp-pill" id="btnNextPrintBatch" onclick="stepPrintBatch(1)" style="padding:4px 10px;">Batch Berikutnya &raquo;</button>
            </div>
            <div style="font-size:11.5px; color:#1E40AF; font-weight:600;">
                <i class="fas fa-bolt"></i> <b>Export JPG &amp; SVG (Per ZIP)</b> tetap mencakup <b>seluruh <?= number_format(count($qrData)) ?> QR</b> secara instan!
            </div>
        </div>

        <!-- Filter & Ringkasan Per Group Project -->
        <div class="group-bar" id="groupFilterBar">
            <span style="font-size:11px; font-weight:700; color:#475569;"><i class="fas fa-layer-group" style="color:#1B5E20;"></i> Filter Group Project:</span>
            <button type="button" class="grp-pill active" data-grp="__ALL__" onclick="filterByGroup('__ALL__')">
                Semua Grup (<?= count($qrData) ?> QR)
            </button>
            <?php foreach ($groupCounts as $grpName => $cnt): 
                $grpCode = qr_group_code($grpName, 0, 0);
            ?>
                <button type="button" class="grp-pill" data-grp="<?= htmlspecialchars($grpName) ?>" onclick="filterByGroup(this.getAttribute('data-grp'))">
                    <span class="grp-dot" data-grp-dot="<?= htmlspecialchars($grpName) ?>"></span>
                    <?= htmlspecialchars($grpName) ?> (<strong><?= htmlspecialchars($grpCode) ?></strong>: <?= $cnt ?>)
                </button>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- PROGRESS BAR SAAT RENDERING -->
    <div class="progress-banner" id="progressContainer">
        <div style="font-size:14px; font-weight:700; color:#1E293B;" id="progressTitle">
            Menyusun Kartu QR 4&times;4 cm...
        </div>
        <div class="progress-track">
            <div class="progress-fill" id="progressBar"></div>
        </div>
    </div>

    <!-- AREA KERTAS CETAK -->
    <div class="print-workspace" id="qrWorkspace"></div>

    <script>
        const qrData = <?= json_encode($qrData, JSON_UNESCAPED_UNICODE) ?>;
        const total = qrData.length;
        const workspace = document.getElementById('qrWorkspace');
        const progressBar = document.getElementById('progressBar');
        const progressContainer = document.getElementById('progressContainer');
        const progressTitle = document.getElementById('progressTitle');
        const statusText = document.getElementById('statusText');
        const printBtn = document.getElementById('printBtn');

        // Palet warna gelap kontras tinggi agar tiap Group Project punya warna khas & tidak tertukar
        const GROUP_PALETTE = [
            '#1B5E20', // Forest Green
            '#0D47A1', // Royal Navy
            '#7F1D1D', // Deep Crimson
            '#4A148C', // Deep Purple
            '#004D40', // Dark Teal
            '#B45309', // Dark Amber / Ochre
            '#1E293B', // Slate Black
            '#831843', // Dark Magenta
            '#1E3A8A', // Indigo Blue
            '#365314'  // Olive Green
        ];

        const groupColorMap = {};
        function getGroupColor(grpName) {
            const key = (grpName || '').trim().toUpperCase();
            if (groupColorMap[key]) return groupColorMap[key];
            let hash = 0;
            for (let i = 0; i < key.length; i++) {
                hash = ((hash << 5) - hash) + key.charCodeAt(i);
                hash |= 0;
            }
            const idx = Math.abs(hash) % GROUP_PALETTE.length;
            groupColorMap[key] = GROUP_PALETTE[idx];
            return groupColorMap[key];
        }

        // Warnai titik indikator pada tombol filter Group Project
        document.querySelectorAll('[data-grp-dot]').forEach(el => {
            el.style.backgroundColor = getGroupColor(el.getAttribute('data-grp-dot'));
        });

        function escHtml(str) {
            const div = document.createElement('div');
            div.textContent = str == null ? '' : String(str);
            return div.innerHTML;
        }

        // Buat container seksi per Group Project
        const sectionMap = {};
        function getOrCreateGroupSection(grpName, grpCode, totalInGroup, projectId, groupId) {
            if (sectionMap[grpName]) return sectionMap[grpName];

            const color = getGroupColor(grpName);
            const sec = document.createElement('section');
            sec.className = 'group-section page-break-grp';
            sec.setAttribute('data-group', grpName);
            sec.style.setProperty('--grp-color', color);

            const grpMetaLabel = groupId > 0
                ? (projectId > 0 ? `GROUP #${escHtml(groupId)} (PRJ #${escHtml(projectId)})` : `GROUP #${escHtml(groupId)} (GLOBAL SEMUA LOKASI)`)
                : `PROJECT #${escHtml(projectId)}`;
            const header = document.createElement('div');
            header.className = 'group-section-header';
            header.innerHTML = `
                <div class="group-section-title">
                    <i class="fas fa-layer-group" style="color:${color};"></i>
                    <span>GROUP PROJECT: ${escHtml(grpName)}</span>
                    <span style="background:${color};color:#fff;padding:1px 6px;border-radius:4px;font-size:8pt;">KODE: ${escHtml(grpCode)}</span>
                </div>
                <div class="group-section-meta">
                    ${grpMetaLabel} &bull; ${escHtml(totalInGroup)} LABEL (4&times;4 CM)
                </div>
            `;

            const grid = document.createElement('div');
            grid.className = 'qr-grid';

            sec.appendChild(header);
            sec.appendChild(grid);
            workspace.appendChild(sec);

            sectionMap[grpName] = { section: sec, grid: grid, color: color };
            return sectionMap[grpName];
        }

        let currentIndex = 0;
        let renderEndIndex = total;
        const batchSize = 50;
        const cardExportMeta = [];
        let renderGenerationToken = 0;
        let activePrintBatchIdx = 0;

        // 1. Siapkan metadata export untuk SELURUH QR (termasuk 13.000+ QR) secara instan (< 20ms)
        //    sehingga tombol Export JPG / Export SVG langsung aktif tanpa harus menunggu render DOM selesai!
        function initAllExportMetadata() {
            for (let i = 0; i < total; i++) {
                const data = qrData[i];
                const color = getGroupColor(data.groupName);
                const payloadObj = {
                    serverId: data.id,
                    groupId: data.groupId || 0,
                    projectId: data.projectId || 0
                };
                if (data.t) payloadObj.t = data.t;
                const content = JSON.stringify(payloadObj);
                const seqStr = String(data.seqInGroup).padStart(3, '0');
                const leftSideTag = data.groupId > 0
                    ? (data.projectId > 0 ? `GRP#${data.groupId}•P#${data.projectId}` : `GRP #${data.groupId}•GLOBAL`)
                    : `PRJ #${data.projectId}`;
                const subInfoRaw = (data.itemType && data.itemType !== 'BLANKO')
                    ? data.itemType.split('(')[0].trim().substring(0, 16)
                    : 'PLOT UKUR PERMANEN';

                cardExportMeta.push({
                    idx: i,
                    id: data.id,
                    projectId: data.projectId || 0,
                    groupId: data.groupId || 0,
                    groupName: data.groupName || 'TANPA GRUP',
                    groupCode: data.groupCode || '',
                    trackingCode: data.trackingCode || ('QR-' + data.id),
                    seqStr: seqStr,
                    totalInGroup: data.totalInGroup,
                    totalStr: String(data.totalInGroup).padStart(3, '0'),
                    leftSideTag: leftSideTag,
                    subInfo: subInfoRaw,
                    color: color,
                    content: content,
                    qr: null
                });
            }

            // Langsung aktifkan tombol Export JPG & SVG seketika!
            document.getElementById('exportJpgBtn').disabled = false;
            document.getElementById('exportSvgBtn').disabled = false;
            updateZipExportButtonsLabel();
        }

        function getPrintPageSize() {
            const sel = document.getElementById('printPageSizeSelect');
            if (!sel) return (total > 500 ? 500 : 0);
            const v = parseInt(sel.value, 10);
            return (!isNaN(v) && v > 0) ? v : 0;
        }

        function updatePrintBatchDropdown() {
            const pageSize = getPrintPageSize();
            const sel = document.getElementById('printBatchIndexSelect');
            const prevBtn = document.getElementById('btnPrevPrintBatch');
            const nextBtn = document.getElementById('btnNextPrintBatch');
            if (!sel) return;

            sel.innerHTML = '';
            if (pageSize <= 0 || pageSize >= total) {
                const opt = document.createElement('option');
                opt.value = '0';
                opt.textContent = `Semua QR (#1 - #${total.toLocaleString('id-ID')})`;
                sel.appendChild(opt);
                sel.disabled = true;
                if (prevBtn) prevBtn.disabled = true;
                if (nextBtn) nextBtn.disabled = true;
                return;
            }

            sel.disabled = false;
            const totalBatches = Math.ceil(total / pageSize);
            if (activePrintBatchIdx >= totalBatches) activePrintBatchIdx = 0;

            for (let b = 0; b < totalBatches; b++) {
                const sNo = b * pageSize + 1;
                const eNo = Math.min((b + 1) * pageSize, total);
                const firstId = qrData[sNo - 1].id;
                const lastId = qrData[eNo - 1].id;
                const opt = document.createElement('option');
                opt.value = String(b);
                opt.selected = (b === activePrintBatchIdx);
                opt.textContent = `Batch Cetak ${b + 1}/${totalBatches}: Urut #${sNo} - #${eNo} (ID #${firstId} - #${lastId})`;
                sel.appendChild(opt);
            }
            if (prevBtn) prevBtn.disabled = (activePrintBatchIdx <= 0);
            if (nextBtn) nextBtn.disabled = (activePrintBatchIdx >= totalBatches - 1);
        }

        function onPrintPageSizeChange() {
            activePrintBatchIdx = 0;
            updatePrintBatchDropdown();
            renderPrintBatch(0);
        }

        function stepPrintBatch(delta) {
            const pageSize = getPrintPageSize();
            if (pageSize <= 0) return;
            const totalBatches = Math.ceil(total / pageSize);
            const nextIdx = activePrintBatchIdx + delta;
            if (nextIdx >= 0 && nextIdx < totalBatches) {
                renderPrintBatch(nextIdx);
            }
        }

        function renderPrintBatch(batchIdx) {
            activePrintBatchIdx = batchIdx;
            updatePrintBatchDropdown();

            renderGenerationToken++;
            const myToken = renderGenerationToken;

            workspace.innerHTML = '';
            Object.keys(sectionMap).forEach(k => delete sectionMap[k]);

            const pageSize = getPrintPageSize();
            const startIdx = (pageSize > 0) ? batchIdx * pageSize : 0;
            renderEndIndex = (pageSize > 0) ? Math.min(startIdx + pageSize, total) : total;
            currentIndex = startIdx;

            progressContainer.style.display = 'block';
            printBtn.disabled = true;

            processBatch(myToken, startIdx, renderEndIndex, batchIdx === 0 && total <= 300);
        }

        function processBatch(myToken, startIdx, endIdxTarget, autoTriggerPrint) {
            if (myToken !== renderGenerationToken) return;

            const end = Math.min(currentIndex + batchSize, endIdxTarget);

            for (let i = currentIndex; i < end; i++) {
                const m = cardExportMeta[i];
                const grpSection = getOrCreateGroupSection(m.groupName, m.groupCode, m.totalInGroup, m.projectId, m.groupId);

                const card = document.createElement('div');
                card.className = 'qr-card-4x4';
                card.style.setProperty('--grp-color', grpSection.color);

                const grpLen = (m.groupName || '').length;
                const grpFontSize = grpLen > 20 ? '4.9pt' : (grpLen > 14 ? '5.4pt' : '6pt');
                const subInfoHtml = escHtml(m.subInfo);

                card.innerHTML = `
                    <div class="qr-card-top">
                        <div class="qr-grp-name-wrap">
                            <i class="fas fa-layer-group qr-grp-icon"></i>
                            <span class="qr-grp-name" style="font-size:${grpFontSize};" title="${escHtml(m.groupName)}">${escHtml(m.groupName)}</span>
                        </div>
                        <span class="qr-grp-code-badge">${escHtml(m.groupCode)}</span>
                    </div>
                    <div class="qr-card-mid">
                        <span class="qr-side-tag left">${escHtml(m.leftSideTag)}</span>
                        <div class="qr-box-frame">
                            <div class="qr-canvas-holder" id="qrcode_${m.id}"></div>
                        </div>
                        <span class="qr-side-tag right">NO.${m.seqStr}</span>
                    </div>
                    <div class="qr-card-bot">
                        <div class="qr-track-primary">
                            <span class="qr-tracking-code">${escHtml(m.trackingCode)}</span>
                            <span class="qr-seq-pill">#${escHtml(m.id)}</span>
                        </div>
                        <div class="qr-track-secondary">
                            <span>${subInfoHtml}</span>
                            <span>${m.seqStr}/${m.totalStr}</span>
                        </div>
                    </div>
                `;

                grpSection.grid.appendChild(card);

                m.qr = new QRCode(document.getElementById(`qrcode_${m.id}`), {
                    text: m.content,
                    width: 180,
                    height: 180,
                    colorDark: "#000000",
                    colorLight: "#ffffff",
                    correctLevel: QRCode.CorrectLevel.M
                });
            }

            currentIndex = end;
            const totalInView = Math.max(1, endIdxTarget - startIdx);
            const doneInView = currentIndex - startIdx;
            const percent = Math.round((doneInView / totalInView) * 100);
            progressBar.style.width = percent + '%';
            progressTitle.innerText = `Menyusun Tampilan Kertas QR 4×4 cm... ${doneInView} / ${totalInView} (${percent}%)`;

            if (currentIndex < endIdxTarget) {
                setTimeout(() => processBatch(myToken, startIdx, endIdxTarget, autoTriggerPrint), 8);
            } else {
                progressContainer.style.display = 'none';
                const batchInfo = (endIdxTarget - startIdx < total)
                    ? ` (Menampilkan Batch Kertas #${startIdx + 1}–#${endIdxTarget} dari total ${total.toLocaleString('id-ID')} QR)`
                    : '';
                statusText.innerText = `Siap Cetak & Export: Total ${total.toLocaleString('id-ID')} Label QR (4×4 cm)${batchInfo} • <?= count($groupCounts) ?> Group Project.`;
                printBtn.disabled = false;
                applyPrintSettings();
                if (autoTriggerPrint) {
                    setTimeout(() => window.print(), 450);
                }
            }
        }

        function applyPrintSettings() {
            const paper = document.getElementById('paperSizeSelect').value;
            const gap = document.getElementById('gapSelect').value;
            const border = document.getElementById('borderSelect').value;
            const colorMode = document.getElementById('colorModeSelect').value;
            const splitPage = document.getElementById('splitGrpPageToggle').checked;
            const showHeader = document.getElementById('showGrpHeaderToggle').checked;

            document.documentElement.style.setProperty('--grid-gap', gap);

            if (border === 'dashed') {
                document.documentElement.style.setProperty('--cut-border', '0.35mm dashed #475569');
            } else if (border === 'solid') {
                document.documentElement.style.setProperty('--cut-border', '0.35mm solid #000000');
            } else {
                document.documentElement.style.setProperty('--cut-border', 'none');
            }

            document.body.classList.toggle('mode-bw', colorMode === 'bw');
            document.body.classList.toggle('paper-thermal', paper === 'thermal');

            const dynStyle = document.getElementById('dynamicPageStyle');
            if (paper === 'a4-p') {
                dynStyle.innerHTML = '@page { size: A4 portrait; margin: 6mm; }';
                workspace.style.maxWidth = '210mm';
            } else if (paper === 'a4-l') {
                dynStyle.innerHTML = '@page { size: A4 landscape; margin: 6mm; }';
                workspace.style.maxWidth = '297mm';
            } else if (paper === 'f4-p') {
                dynStyle.innerHTML = '@page { size: 215mm 330mm; margin: 6mm; }';
                workspace.style.maxWidth = '215mm';
            } else if (paper === 'thermal') {
                dynStyle.innerHTML = '@page { size: 40mm 40mm; margin: 0mm; }';
                workspace.style.maxWidth = '40mm';
            }

            document.querySelectorAll('.group-section').forEach(sec => {
                if (sec.style.display === 'none') return;
                sec.classList.toggle('page-break-grp', splitPage && paper !== 'thermal');
            });

            document.querySelectorAll('.group-section-header').forEach(h => {
                h.style.display = (showHeader && paper !== 'thermal') ? 'flex' : 'none';
            });
        }

        function filterByGroup(grp) {
            document.querySelectorAll('.grp-pill').forEach(btn => {
                btn.classList.toggle('active', btn.getAttribute('data-grp') === grp);
            });
            document.querySelectorAll('.group-section').forEach(sec => {
                const secGrp = sec.getAttribute('data-group');
                sec.style.display = (grp === '__ALL__' || secGrp === grp) ? '' : 'none';
            });
            updateZipExportButtonsLabel();
            applyPrintSettings();
        }

        // ================= EXPORT JPG / SVG (per label 4x4 cm, dikemas ZIP per Group Project) =================
        function xmlEsc(str) {
            return String(str == null ? '' : str)
                .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;').replace(/'/g, '&apos;');
        }

        function fitText(text, maxWidthMm, fontMm, charRatio) {
            const t = String(text || '');
            const maxChars = Math.max(3, Math.floor(maxWidthMm / (fontMm * charRatio)));
            return t.length > maxChars ? t.substring(0, maxChars - 1) + '…' : t;
        }

        function safeFileName(str) {
            return String(str || '').replace(/[^A-Za-z0-9._-]+/g, '_').replace(/^_+|_+$/g, '').substring(0, 60) || 'QR';
        }

        // Helper on-demand QR matrix generator (agar 13.000+ QR bisa di-export ke SVG/JPG tanpa harus dirender semua ke DOM)
        let offscreenQrScratch = null;
        function getQrMatrixModel(m) {
            if (m.qr && m.qr._oQRCode) {
                return m.qr._oQRCode;
            }
            if (!offscreenQrScratch) {
                offscreenQrScratch = document.createElement('div');
                offscreenQrScratch.style.cssText = 'position:fixed;left:-9999px;top:-9999px;width:64px;height:64px;visibility:hidden;pointer-events:none;';
                document.body.appendChild(offscreenQrScratch);
            }
            offscreenQrScratch.innerHTML = '';
            const tempQr = new QRCode(offscreenQrScratch, {
                text: m.content,
                width: 64,
                height: 64,
                colorDark: "#000000",
                colorLight: "#ffffff",
                correctLevel: QRCode.CorrectLevel.M
            });
            offscreenQrScratch.innerHTML = '';
            return tempQr._oQRCode;
        }

        // Bangun SVG vektor presisi 40x40 mm (satuan viewBox = mm) yang meniru desain kartu cetak
        function buildCardSvg(m) {
            const PT = 0.3528; // 1 pt = 0.3528 mm
            const bw = document.getElementById('colorModeSelect').value === 'bw';
            const borderMode = document.getElementById('borderSelect').value;
            const topColor = bw ? '#000000' : m.color;
            const botBg = bw ? '#FFFFFF' : '#F8FAFC';
            const SANS = "Inter, 'Segoe UI', Arial, Helvetica, sans-serif";
            const MONO = "'JetBrains Mono', Consolas, 'Courier New', monospace";

            const model = getQrMatrixModel(m);
            if (!model) throw new Error('Data matriks QR #' + m.id + ' tidak tersedia');
            const n = model.getModuleCount();
            const qrX = 9.5, qrY = 8.4, qrSize = 21;
            const cell = qrSize / n;
            let path = '';
            for (let r = 0; r < n; r++) {
                for (let c = 0; c < n; c++) {
                    if (model.isDark(r, c)) {
                        const x = (qrX + c * cell).toFixed(4);
                        const y = (qrY + r * cell).toFixed(4);
                        const s = (cell + 0.002).toFixed(4); // overlap tipis agar tidak ada garis celah
                        path += `M${x} ${y}h${s}v${s}h-${s}z`;
                    }
                }
            }

            // Header: badge kode grup di kanan, nama grup di kiri (dipotong otomatis bila panjang)
            const codeFs = 5.5 * PT;
            const codeText = m.groupCode || '';
            const badgeW = codeText ? codeText.length * codeFs * 0.62 + 2.2 : 0;
            const badgeX = 40 - 1.4 - badgeW;
            const grpLen = m.groupName.length;
            const grpFs = (grpLen > 20 ? 4.9 : (grpLen > 14 ? 5.4 : 6)) * PT;
            const grpText = fitText(m.groupName.toUpperCase(), badgeX - 1.4 - 1, grpFs, 0.66);

            const idText = '#' + m.id;
            const pillFs = 5.5 * PT;
            const pillW = idText.length * pillFs * 0.62 + 2;
            const pillX = 40 - 1.5 - pillW;
            const trackFs = 7.8 * PT;
            const trackText = fitText(m.trackingCode, pillX - 1.5 - 0.8, trackFs, 0.62);

            let cutBorder = '';
            if (borderMode === 'dashed') {
                cutBorder = `<rect x="0.175" y="0.175" width="39.65" height="39.65" fill="none" stroke="#475569" stroke-width="0.35" stroke-dasharray="1.2 0.8"/>`;
            } else if (borderMode === 'solid') {
                cutBorder = `<rect x="0.175" y="0.175" width="39.65" height="39.65" fill="none" stroke="#000000" stroke-width="0.35"/>`;
            }

            // Catatan: header XML dipecah ('<' + '?xml') agar tidak dianggap tag pembuka PHP (short_open_tag)
            return '<' + `?xml version="1.0" encoding="UTF-8"?` + `>
<svg xmlns="http://www.w3.org/2000/svg" width="40mm" height="40mm" viewBox="0 0 40 40">
  <title>${xmlEsc(m.trackingCode)} - ${xmlEsc(m.groupName)}</title>
  <rect x="0" y="0" width="40" height="40" fill="#FFFFFF"/>
  <rect x="0" y="0" width="40" height="6.6" fill="${topColor}"/>
  <line x1="0" y1="6.6" x2="40" y2="6.6" stroke="#000000" stroke-width="0.3"/>
  <text x="1.4" y="${(3.3 + grpFs * 0.36).toFixed(3)}" font-family="${SANS}" font-size="${grpFs.toFixed(3)}" font-weight="800" fill="#FFFFFF" letter-spacing="0.05">${xmlEsc(grpText)}</text>
  ${codeText ? `<rect x="${badgeX.toFixed(3)}" y="1.85" width="${badgeW.toFixed(3)}" height="2.9" rx="0.8" fill="#FFFFFF"/>
  <text x="${(badgeX + badgeW / 2).toFixed(3)}" y="${(3.3 + codeFs * 0.36).toFixed(3)}" text-anchor="middle" font-family="${MONO}" font-size="${codeFs.toFixed(3)}" font-weight="800" fill="#000000">${xmlEsc(codeText)}</text>` : ''}
  <text transform="translate(3.2 18.9) rotate(-90)" text-anchor="middle" font-family="${MONO}" font-size="${(4.5 * PT).toFixed(3)}" font-weight="700" fill="#334155" letter-spacing="0.12">${xmlEsc(m.leftSideTag.toUpperCase())}</text>
  <rect x="8.4" y="7.3" width="23.2" height="23.2" rx="1" fill="#FFFFFF" stroke="#0F172A" stroke-width="0.25"/>
  <path d="${path}" fill="#000000" shape-rendering="crispEdges"/>
  <text transform="translate(36.8 18.9) rotate(90)" text-anchor="middle" font-family="${MONO}" font-size="${(4.5 * PT).toFixed(3)}" font-weight="700" fill="#334155" letter-spacing="0.12">NO.${xmlEsc(m.seqStr)}</text>
  <rect x="0" y="31.2" width="40" height="8.8" fill="${botBg}"/>
  <line x1="0" y1="31.2" x2="40" y2="31.2" stroke="#0F172A" stroke-width="0.35"/>
  <text x="1.5" y="35.4" font-family="${MONO}" font-size="${trackFs.toFixed(3)}" font-weight="800" fill="#000000">${xmlEsc(trackText)}</text>
  <rect x="${pillX.toFixed(3)}" y="32.9" width="${pillW.toFixed(3)}" height="2.6" rx="0.6" fill="#E2E8F0" stroke="#94A3B8" stroke-width="0.2"/>
  <text x="${(pillX + pillW / 2).toFixed(3)}" y="34.85" text-anchor="middle" font-family="${MONO}" font-size="${pillFs.toFixed(3)}" font-weight="800" fill="#0F172A">${xmlEsc(idText)}</text>
  <text x="1.5" y="38.5" font-family="${SANS}" font-size="${(4.8 * PT).toFixed(3)}" font-weight="700" fill="#334155">${xmlEsc(m.subInfo.toUpperCase())}</text>
  <text x="38.5" y="38.5" text-anchor="end" font-family="${SANS}" font-size="${(4.8 * PT).toFixed(3)}" font-weight="700" fill="#334155">${xmlEsc(m.seqStr)}/${xmlEsc(m.totalStr)}</text>
  ${cutBorder}
</svg>`;
        }

        // Render SVG ke JPG resolusi cetak (default 300 DPI -> 40 mm = 472 px)
        function svgToJpgBlob(svgText, dpi) {
            return new Promise((resolve, reject) => {
                const px = Math.round(40 / 25.4 * dpi);
                const img = new Image();
                img.onload = () => {
                    const canvas = document.createElement('canvas');
                    canvas.width = px;
                    canvas.height = px;
                    const ctx = canvas.getContext('2d');
                    ctx.fillStyle = '#FFFFFF';
                    ctx.fillRect(0, 0, px, px);
                    ctx.imageSmoothingEnabled = false;
                    ctx.drawImage(img, 0, 0, px, px);
                    canvas.toBlob(b => b ? resolve(b) : reject(new Error('Gagal membuat JPG')), 'image/jpeg', 0.95);
                };
                img.onerror = () => reject(new Error('Gagal merender SVG ke JPG'));
                img.src = 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(svgText);
            });
        }

        function triggerDownload(blob, fileName) {
            const url = URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = fileName;
            document.body.appendChild(a);
            a.click();
            a.remove();
            setTimeout(() => URL.revokeObjectURL(url), 4000);
        }

        // ================= PENGATURAN JUMLAH ITEM PER ZIP & MULTI-PART EXPORT =================
        let currentExportFormat = 'jpg';
        let zipBatchCancelRequested = false;
        const downloadedPartsMap = {};

        function getActiveFilteredItems() {
            const activePill = document.querySelector('.grp-pill.active');
            const activeGrp = activePill ? activePill.getAttribute('data-grp') : '__ALL__';
            const items = cardExportMeta.filter(m => activeGrp === '__ALL__' || m.groupName === activeGrp);
            return { activeGrp, items };
        }

        function getToolbarChunkSize() {
            const sel = document.getElementById('zipChunkSelect');
            const customInp = document.getElementById('zipChunkCustom');
            if (!sel) return 0;
            if (sel.value === 'custom') {
                const v = parseInt(customInp ? customInp.value : '50', 10);
                return (!isNaN(v) && v > 0) ? v : 50;
            }
            const parsed = parseInt(sel.value, 10);
            return (!isNaN(parsed) && parsed > 0) ? parsed : 0;
        }

        function onZipChunkSelectChange() {
            const sel = document.getElementById('zipChunkSelect');
            const customInp = document.getElementById('zipChunkCustom');
            if (sel && customInp) {
                customInp.style.display = (sel.value === 'custom') ? 'inline-block' : 'none';
                if (sel.value === 'custom') customInp.focus();
            }
            updateZipExportButtonsLabel();
        }

        function updateZipExportButtonsLabel() {
            const { items } = getActiveFilteredItems();
            const chunkSize = getToolbarChunkSize();
            const jpgTxt = document.getElementById('exportJpgBtnText');
            const svgTxt = document.getElementById('exportSvgBtnText');
            if (!jpgTxt || !svgTxt) return;

            if (chunkSize > 0 && items.length > chunkSize) {
                const parts = Math.ceil(items.length / chunkSize);
                jpgTxt.textContent = `Export JPG (${parts} ZIP)`;
                svgTxt.textContent = `Export SVG (${parts} ZIP)`;
            } else {
                jpgTxt.textContent = 'Export JPG';
                svgTxt.textContent = 'Export SVG';
            }
        }

        function setModalChunkPreset(val) {
            const inp = document.getElementById('modalZipChunkInput');
            const sel = document.getElementById('zipChunkSelect');
            const customInp = document.getElementById('zipChunkCustom');
            if (inp) inp.value = val;
            if (sel) {
                const strVal = String(val);
                const hasOpt = Array.from(sel.options).some(o => o.value === strVal);
                if (hasOpt) {
                    sel.value = strVal;
                    if (customInp) customInp.style.display = 'none';
                } else {
                    sel.value = 'custom';
                    if (customInp) {
                        customInp.style.display = 'inline-block';
                        customInp.value = val;
                    }
                }
            }
            updateZipExportButtonsLabel();
            renderZipPartsPreview();
        }

        function onModalChunkInputChange() {
            const inp = document.getElementById('modalZipChunkInput');
            const val = Math.max(0, parseInt(inp ? inp.value : '0', 10) || 0);
            const sel = document.getElementById('zipChunkSelect');
            const customInp = document.getElementById('zipChunkCustom');
            if (sel) {
                const strVal = String(val);
                const hasOpt = Array.from(sel.options).some(o => o.value === strVal);
                if (hasOpt) {
                    sel.value = strVal;
                    if (customInp) customInp.style.display = 'none';
                } else {
                    sel.value = 'custom';
                    if (customInp) {
                        customInp.style.display = 'inline-block';
                        customInp.value = val;
                    }
                }
            }
            updateZipExportButtonsLabel();
            renderZipPartsPreview();
        }

        function getZipChunksArray(items, chunkSize) {
            if (!chunkSize || chunkSize <= 0 || chunkSize >= items.length) {
                return [items];
            }
            const chunks = [];
            for (let i = 0; i < items.length; i += chunkSize) {
                chunks.push(items.slice(i, i + chunkSize));
            }
            return chunks;
        }

        async function exportQr(format) {
            const { items } = getActiveFilteredItems();
            if (!items.length) {
                alert('Tidak ada label QR untuk diexport pada filter grup ini.');
                return;
            }

            currentExportFormat = (format === 'svg') ? 'svg' : 'jpg';

            // Jika hanya 1 QR, langsung unduh file tunggal tanpa modal
            if (items.length === 1) {
                await downloadSingleQrItem(items[0], currentExportFormat);
                return;
            }

            openZipBatchModal(currentExportFormat);
        }

        async function downloadSingleQrItem(m, format) {
            const ext = format === 'jpg' ? 'jpg' : 'svg';
            const svg = buildCardSvg(m);
            const blob = ext === 'jpg' ? await svgToJpgBlob(svg, 300) : new Blob([svg], { type: 'image/svg+xml' });
            const name = `${safeFileName(m.trackingCode)}_NO${m.seqStr}_ID${m.id}.${ext}`;
            triggerDownload(blob, name);
        }

        function openZipBatchModal(format) {
            currentExportFormat = format;
            const modal = document.getElementById('zipBatchModal');
            if (!modal) return;

            const chunkSize = getToolbarChunkSize();
            const inp = document.getElementById('modalZipChunkInput');
            if (inp) inp.value = chunkSize;

            updateModalFormatTabs();
            renderZipPartsPreview();
            modal.style.display = 'flex';
        }

        function closeZipBatchModal() {
            const modal = document.getElementById('zipBatchModal');
            if (modal) modal.style.display = 'none';
        }

        function switchModalExportFormat(fmt) {
            currentExportFormat = fmt;
            updateModalFormatTabs();
            renderZipPartsPreview();
        }

        function updateModalFormatTabs() {
            const btnJpg = document.getElementById('modalFmtBtnJpg');
            const btnSvg = document.getElementById('modalFmtBtnSvg');
            const isJpg = currentExportFormat === 'jpg';
            if (btnJpg) {
                btnJpg.style.background = isJpg ? '#B45309' : '#F8FAFC';
                btnJpg.style.color = isJpg ? '#FFFFFF' : '#475569';
                btnJpg.style.borderColor = isJpg ? '#B45309' : '#CBD5E1';
            }
            if (btnSvg) {
                btnSvg.style.background = !isJpg ? '#0D47A1' : '#F8FAFC';
                btnSvg.style.color = !isJpg ? '#FFFFFF' : '#475569';
                btnSvg.style.borderColor = !isJpg ? '#0D47A1' : '#CBD5E1';
            }
        }

        function renderZipPartsPreview() {
            const { activeGrp, items } = getActiveFilteredItems();
            const inp = document.getElementById('modalZipChunkInput');
            const chunkSize = Math.max(0, parseInt(inp ? inp.value : '0', 10) || 0);
            const chunks = getZipChunksArray(items, chunkSize);
            const totalParts = chunks.length;
            const extUpper = currentExportFormat.toUpperCase();

            // Highlight preset chip yang aktif
            document.querySelectorAll('.zip-preset-chip').forEach(btn => {
                const chipVal = parseInt(btn.getAttribute('data-val'), 10);
                const isActive = chipVal === chunkSize;
                btn.style.background = isActive ? '#0284C7' : '#FFFFFF';
                btn.style.color = isActive ? '#FFFFFF' : '#334155';
                btn.style.borderColor = isActive ? '#0284C7' : '#CBD5E1';
            });

            const summaryEl = document.getElementById('zipModalSummaryText');
            const scopeLabel = activeGrp === '__ALL__' ? 'Semua Group Project' : activeGrp;
            if (summaryEl) {
                if (totalParts === 1) {
                    summaryEl.innerHTML = `Total <b>${items.length} QR</b> (${escHtml(scopeLabel)}) akan dikemas menjadi <b>1 file ZIP (${extUpper})</b>.`;
                } else {
                    summaryEl.innerHTML = `Total <b>${items.length} QR</b> (${escHtml(scopeLabel)}) dibagi menjadi <b>${totalParts} file ZIP (${extUpper})</b> @ maksimal <b>${chunkSize} item/ZIP</b>.`;
                }
            }

            const btnAll = document.getElementById('btnDownloadAllZipParts');
            if (btnAll) {
                btnAll.innerHTML = totalParts === 1
                    ? `<i class="fas fa-download"></i> Unduh 1 File ZIP (${items.length} ${extUpper}) Sekarang`
                    : `<i class="fas fa-cloud-download-alt"></i> Unduh Semua ${totalParts} File ZIP (${extUpper}) Secara Berurutan`;
            }

            const listWrap = document.getElementById('zipPartsListContainer');
            if (!listWrap) return;
            listWrap.innerHTML = '';

            const padLen = String(totalParts).length < 2 ? 2 : String(totalParts).length;
            const itemPadLen = String(items.length).length < 3 ? 3 : String(items.length).length;

            chunks.forEach((chunkItems, idx) => {
                const partNo = idx + 1;
                const startItemNo = idx * (chunkSize > 0 ? chunkSize : items.length) + 1;
                const endItemNo = startItemNo + chunkItems.length - 1;
                const firstItem = chunkItems[0];
                const lastItem = chunkItems[chunkItems.length - 1];
                const partKey = `${currentExportFormat}_${activeGrp}_${chunkSize}_${partNo}`;
                const isDownloaded = !!downloadedPartsMap[partKey];

                const row = document.createElement('div');
                row.style.cssText = 'display:flex; align-items:center; justify-content:space-between; gap:10px; padding:10px 14px; border-bottom:1px solid #E2E8F0; background:' + (isDownloaded ? '#F0FDF4' : '#FFFFFF') + '; flex-wrap:wrap;';
                row.innerHTML = `
                    <div style="display:flex; align-items:center; gap:10px; flex:1; min-width:240px;">
                        <span style="background:${isDownloaded ? '#16A34A' : '#0F172A'}; color:#fff; font-family:'JetBrains Mono',monospace; font-size:11.5px; font-weight:800; padding:4px 9px; border-radius:6px; white-space:nowrap;">
                            ${totalParts === 1 ? 'FULL ZIP' : `PART ${String(partNo).padStart(padLen, '0')}/${String(totalParts).padStart(padLen, '0')}`}
                        </span>
                        <div>
                            <div style="font-size:13px; font-weight:700; color:#0F172A;">
                                Urutan #${String(startItemNo).padStart(itemPadLen, '0')} &ndash; #${String(endItemNo).padStart(itemPadLen, '0')}
                                <span style="color:#0284C7; font-weight:800;">(${chunkItems.length} item ${extUpper})</span>
                                ${isDownloaded ? '<span style="background:#DCFCE7; color:#15803D; font-size:11px; padding:2px 7px; border-radius:99px; margin-left:6px;"><i class="fas fa-check"></i> Terunduh</span>' : ''}
                            </div>
                            <div style="font-size:11.5px; color:#64748B; font-family:'JetBrains Mono',monospace; margin-top:2px;">
                                Kode: ${escHtml(firstItem.trackingCode)} (ID #${firstItem.id}) s/d ${escHtml(lastItem.trackingCode)} (ID #${lastItem.id})
                            </div>
                        </div>
                    </div>
                    <div>
                        <button type="button" class="btn-export" id="btnZipPart_${idx}" onclick="downloadSingleZipPart(${idx})" style="padding:6px 12px; font-size:12px; border-color:#0284C7; color:#0284C7;">
                            <i class="fas fa-file-archive"></i> Unduh ${totalParts === 1 ? 'ZIP' : 'Part #' + partNo}
                        </button>
                    </div>
                `;
                listWrap.appendChild(row);
            });
        }

        async function buildAndDownloadZipChunk(chunkItems, partNo, totalParts, startItemNo, endItemNo, activeGrp, format, onProgress) {
            if (typeof JSZip === 'undefined') {
                throw new Error('Library JSZip gagal dimuat. Periksa koneksi internet lalu muat ulang halaman.');
            }
            const ext = format === 'jpg' ? 'jpg' : 'svg';
            const zip = new JSZip();

            for (let i = 0; i < chunkItems.length; i++) {
                if (zipBatchCancelRequested) {
                    throw new Error('Dibatalkan oleh pengguna.');
                }
                const m = chunkItems[i];
                const svg = buildCardSvg(m);
                const blob = ext === 'jpg' ? await svgToJpgBlob(svg, 300) : new Blob([svg], { type: 'image/svg+xml' });
                const name = `${safeFileName(m.trackingCode)}_NO${m.seqStr}_ID${m.id}.${ext}`;
                const folder = safeFileName((m.groupCode ? m.groupCode + '_' : '') + m.groupName);
                zip.folder(folder).file(name, blob);

                if (i % 5 === 0 || i === chunkItems.length - 1) {
                    if (onProgress) onProgress(i + 1, chunkItems.length);
                    await new Promise(r => setTimeout(r, 0));
                }
            }

            const zipBlob = await zip.generateAsync({ type: 'blob', compression: ext === 'svg' ? 'DEFLATE' : 'STORE' });
            const scope = activeGrp === '__ALL__' ? 'SemuaGrup' : safeFileName(activeGrp);
            const stamp = new Date().toISOString().slice(0, 10);

            let fileName;
            if (totalParts === 1) {
                fileName = `SeedLoc_QR_4x4_${ext.toUpperCase()}_${scope}_${chunkItems.length}item_${stamp}.zip`;
            } else {
                const pPad = String(totalParts).length < 2 ? 2 : String(totalParts).length;
                const iPad = String(endItemNo).length < 3 ? 3 : String(endItemNo).length;
                const partTag = `Part${String(partNo).padStart(pPad, '0')}of${String(totalParts).padStart(pPad, '0')}`;
                const rangeTag = `No${String(startItemNo).padStart(iPad, '0')}-${String(endItemNo).padStart(iPad, '0')}`;
                fileName = `SeedLoc_QR_4x4_${ext.toUpperCase()}_${scope}_${partTag}_${rangeTag}_${stamp}.zip`;
            }

            triggerDownload(zipBlob, fileName);
        }

        async function downloadSingleZipPart(partIdx) {
            const { activeGrp, items } = getActiveFilteredItems();
            const inp = document.getElementById('modalZipChunkInput');
            const chunkSize = Math.max(0, parseInt(inp ? inp.value : '0', 10) || 0);
            const chunks = getZipChunksArray(items, chunkSize);
            if (!chunks[partIdx]) return;

            const totalParts = chunks.length;
            const partNo = partIdx + 1;
            const chunkItems = chunks[partIdx];
            const startItemNo = partIdx * (chunkSize > 0 ? chunkSize : items.length) + 1;
            const endItemNo = startItemNo + chunkItems.length - 1;

            const progWrap = document.getElementById('zipModalProgressWrap');
            const progBar = document.getElementById('zipModalProgressBar');
            const progText = document.getElementById('zipModalProgressText');
            const btnPart = document.getElementById('btnZipPart_' + partIdx);

            zipBatchCancelRequested = false;
            if (progWrap) progWrap.style.display = 'block';
            if (btnPart) btnPart.disabled = true;

            try {
                await buildAndDownloadZipChunk(
                    chunkItems, partNo, totalParts, startItemNo, endItemNo, activeGrp, currentExportFormat,
                    (done, tot) => {
                        const pct = Math.round((done / tot) * 100);
                        if (progBar) progBar.style.width = pct + '%';
                        if (progText) progText.textContent = `Menyiapkan Part #${partNo}/${totalParts}: ${done}/${tot} label (${pct}%)...`;
                    }
                );
                const partKey = `${currentExportFormat}_${activeGrp}_${chunkSize}_${partNo}`;
                downloadedPartsMap[partKey] = true;
                renderZipPartsPreview();
            } catch (e) {
                if (e.message !== 'Dibatalkan oleh pengguna.') {
                    alert('Gagal mengunduh ZIP: ' + e.message);
                }
            } finally {
                if (progWrap) progWrap.style.display = 'none';
                if (btnPart) btnPart.disabled = false;
            }
        }

        async function downloadAllZipPartsSequentially() {
            const { activeGrp, items } = getActiveFilteredItems();
            const inp = document.getElementById('modalZipChunkInput');
            const chunkSize = Math.max(0, parseInt(inp ? inp.value : '0', 10) || 0);
            const chunks = getZipChunksArray(items, chunkSize);
            const totalParts = chunks.length;

            const progWrap = document.getElementById('zipModalProgressWrap');
            const progBar = document.getElementById('zipModalProgressBar');
            const progText = document.getElementById('zipModalProgressText');
            const btnAll = document.getElementById('btnDownloadAllZipParts');
            const btnStop = document.getElementById('btnStopAllZipParts');

            zipBatchCancelRequested = false;
            if (progWrap) progWrap.style.display = 'block';
            if (btnAll) btnAll.disabled = true;
            if (btnStop) btnStop.style.display = 'inline-flex';

            try {
                for (let idx = 0; idx < totalParts; idx++) {
                    if (zipBatchCancelRequested) break;
                    const partNo = idx + 1;
                    const chunkItems = chunks[idx];
                    const startItemNo = idx * (chunkSize > 0 ? chunkSize : items.length) + 1;
                    const endItemNo = startItemNo + chunkItems.length - 1;

                    await buildAndDownloadZipChunk(
                        chunkItems, partNo, totalParts, startItemNo, endItemNo, activeGrp, currentExportFormat,
                        (done, tot) => {
                            const overallDone = idx * (chunkSize > 0 ? chunkSize : items.length) + done;
                            const pct = Math.round((overallDone / items.length) * 100);
                            if (progBar) progBar.style.width = pct + '%';
                            if (progText) {
                                progText.textContent = `Mengunduh ZIP Part ${partNo}/${totalParts} (Item ${done}/${tot}) • Total ${pct}%`;
                            }
                        }
                    );

                    const partKey = `${currentExportFormat}_${activeGrp}_${chunkSize}_${partNo}`;
                    downloadedPartsMap[partKey] = true;
                    renderZipPartsPreview();

                    // Jeda singkat antar-ZIP agar browser tidak memblokir multiple download
                    if (idx < totalParts - 1 && !zipBatchCancelRequested) {
                        await new Promise(r => setTimeout(r, 650));
                    }
                }
            } catch (e) {
                if (e.message !== 'Dibatalkan oleh pengguna.') {
                    alert('Export gagal: ' + e.message);
                }
            } finally {
                if (progWrap) progWrap.style.display = 'none';
                if (btnAll) btnAll.disabled = false;
                if (btnStop) btnStop.style.display = 'none';
            }
        }

        initAllExportMetadata();
        setTimeout(() => renderPrintBatch(0), 50);
    </script>

    <!-- MODAL PENGATURAN & DOWNLOAD MULTI-ZIP (JPG / SVG PER BATCH) -->
    <div id="zipBatchModal" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.65); z-index:9999; align-items:center; justify-content:center; padding:18px;">
        <div style="background:#FFFFFF; width:100%; max-width:740px; border-radius:14px; box-shadow:0 20px 50px rgba(0,0,0,0.3); overflow:hidden; border:1px solid #CBD5E1; display:flex; flex-direction:column; max-height:90vh;">
            <!-- Header -->
            <div style="background:#0F172A; color:#FFFFFF; padding:16px 22px; display:flex; align-items:center; justify-content:space-between;">
                <div>
                    <h3 style="margin:0; font-size:16px; font-weight:800; display:flex; align-items:center; gap:9px;">
                        <i class="fas fa-file-archive" style="color:#38BDF8;"></i> Download QR (JPG / SVG) &mdash; Atur Jumlah Item per ZIP
                    </h3>
                    <p style="margin:3px 0 0 0; font-size:12px; color:#94A3B8;">
                        Bagi ratusan/ribuan QR ke beberapa file ZIP sesuai kapasitas yang Anda inginkan.
                    </p>
                </div>
                <button type="button" onclick="closeZipBatchModal()" style="background:rgba(255,255,255,0.12); border:none; color:#fff; width:32px; height:32px; border-radius:8px; cursor:pointer; font-size:15px;">
                    <i class="fas fa-times"></i>
                </button>
            </div>

            <!-- Body -->
            <div style="padding:18px 22px; overflow-y:auto; flex:1;">
                <!-- Pilihan Format & Jumlah Item per ZIP -->
                <div style="background:#F8FAFC; border:1px solid #E2E8F0; border-radius:10px; padding:14px; margin-bottom:14px;">
                    <div style="display:flex; flex-wrap:wrap; gap:14px; align-items:center; justify-content:space-between; margin-bottom:12px;">
                        <div>
                            <label style="display:block; font-size:12px; font-weight:700; color:#334155; margin-bottom:5px;">1. Format File Gambar QR:</label>
                            <div style="display:flex; gap:8px;">
                                <button type="button" id="modalFmtBtnJpg" onclick="switchModalExportFormat('jpg')" style="padding:7px 14px; border-radius:7px; border:1.5px solid #B45309; background:#B45309; color:#fff; font-weight:700; font-size:12.5px; cursor:pointer; display:inline-flex; align-items:center; gap:6px;">
                                    <i class="fas fa-file-image"></i> JPG (300 DPI Siap Cetak)
                                </button>
                                <button type="button" id="modalFmtBtnSvg" onclick="switchModalExportFormat('svg')" style="padding:7px 14px; border-radius:7px; border:1.5px solid #CBD5E1; background:#F8FAFC; color:#475569; font-weight:700; font-size:12.5px; cursor:pointer; display:inline-flex; align-items:center; gap:6px;">
                                    <i class="fas fa-bezier-curve"></i> SVG (Vektor 40&times;40 mm)
                                </button>
                            </div>
                        </div>

                        <div>
                            <label style="display:block; font-size:12px; font-weight:700; color:#334155; margin-bottom:5px;">2. Jumlah Item QR per 1 File ZIP:</label>
                            <div style="display:flex; align-items:center; gap:8px;">
                                <input type="number" id="modalZipChunkInput" min="0" max="5000" value="0" oninput="onModalChunkInputChange()"
                                    style="width:110px; padding:7px 10px; font-size:13.5px; font-weight:800; border:1.5px solid #0284C7; border-radius:7px; color:#0F172A;">
                                <span style="font-size:12px; color:#64748B; font-weight:600;">item / ZIP <small>(0 = Semua dalam 1 ZIP)</small></span>
                            </div>
                        </div>
                    </div>

                    <!-- Tombol Preset Cepat -->
                    <div style="display:flex; align-items:center; gap:6px; flex-wrap:wrap;">
                        <span style="font-size:11.5px; font-weight:700; color:#475569; margin-right:4px;">Pilih Cepat:</span>
                        <button type="button" class="zip-preset-chip" data-val="0" onclick="setModalChunkPreset(0)" style="padding:4px 10px; border-radius:6px; border:1px solid #CBD5E1; font-size:11.5px; font-weight:700; cursor:pointer;">Semua (1 ZIP)</button>
                        <button type="button" class="zip-preset-chip" data-val="20" onclick="setModalChunkPreset(20)" style="padding:4px 10px; border-radius:6px; border:1px solid #CBD5E1; font-size:11.5px; font-weight:700; cursor:pointer;">20 / ZIP (1 Hal A4)</button>
                        <button type="button" class="zip-preset-chip" data-val="25" onclick="setModalChunkPreset(25)" style="padding:4px 10px; border-radius:6px; border:1px solid #CBD5E1; font-size:11.5px; font-weight:700; cursor:pointer;">25 / ZIP</button>
                        <button type="button" class="zip-preset-chip" data-val="50" onclick="setModalChunkPreset(50)" style="padding:4px 10px; border-radius:6px; border:1px solid #CBD5E1; font-size:11.5px; font-weight:700; cursor:pointer;">50 / ZIP</button>
                        <button type="button" class="zip-preset-chip" data-val="100" onclick="setModalChunkPreset(100)" style="padding:4px 10px; border-radius:6px; border:1px solid #CBD5E1; font-size:11.5px; font-weight:700; cursor:pointer;">100 / ZIP</button>
                        <button type="button" class="zip-preset-chip" data-val="200" onclick="setModalChunkPreset(200)" style="padding:4px 10px; border-radius:6px; border:1px solid #CBD5E1; font-size:11.5px; font-weight:700; cursor:pointer;">200 / ZIP</button>
                        <button type="button" class="zip-preset-chip" data-val="250" onclick="setModalChunkPreset(250)" style="padding:4px 10px; border-radius:6px; border:1px solid #CBD5E1; font-size:11.5px; font-weight:700; cursor:pointer;">250 / ZIP</button>
                        <button type="button" class="zip-preset-chip" data-val="500" onclick="setModalChunkPreset(500)" style="padding:4px 10px; border-radius:6px; border:1px solid #CBD5E1; font-size:11.5px; font-weight:700; cursor:pointer;">500 / ZIP</button>
                    </div>
                </div>

                <!-- Ringkasan Pembagian Batch ZIP -->
                <div style="background:#EFF6FF; border:1px solid #BFDBFE; color:#1E3A8A; padding:10px 14px; border-radius:8px; font-size:12.5px; margin-bottom:12px; display:flex; align-items:center; justify-content:space-between; gap:10px; flex-wrap:wrap;">
                    <span id="zipModalSummaryText">Menyiapkan ringkasan ZIP...</span>
                </div>

                <!-- Progress Bar Saat Mengunduh -->
                <div id="zipModalProgressWrap" style="display:none; background:#F0FDF4; border:1px solid #86EFAC; padding:12px 14px; border-radius:8px; margin-bottom:12px;">
                    <div style="font-size:12.5px; font-weight:700; color:#166534; margin-bottom:6px;" id="zipModalProgressText">Memproses...</div>
                    <div style="width:100%; height:9px; background:#DCFCE7; border-radius:99px; overflow:hidden;">
                        <div id="zipModalProgressBar" style="width:0%; height:100%; background:#16A34A; transition:width 0.15s;"></div>
                    </div>
                </div>

                <!-- Daftar Part ZIP -->
                <div style="border:1px solid #CBD5E1; border-radius:10px; overflow:hidden; max-height:280px; overflow-y:auto;" id="zipPartsListContainer"></div>
            </div>

            <!-- Footer -->
            <div style="background:#F8FAFC; border-top:1px solid #E2E8F0; padding:14px 22px; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:10px;">
                <button type="button" onclick="closeZipBatchModal()" class="btn-export" style="padding:8px 16px;">
                    Tutup
                </button>
                <div style="display:flex; gap:8px; align-items:center;">
                    <button type="button" id="btnStopAllZipParts" onclick="zipBatchCancelRequested = true;" class="btn-export" style="display:none; border-color:#DC2626; color:#DC2626; padding:9px 14px;">
                        <i class="fas fa-stop-circle"></i> Hentikan
                    </button>
                    <button type="button" id="btnDownloadAllZipParts" onclick="downloadAllZipPartsSequentially()" class="btn-print-main" style="background:#0284C7; padding:9px 18px;">
                        <i class="fas fa-cloud-download-alt"></i> Unduh Semua ZIP Sekarang
                    </button>
                </div>
            </div>
        </div>
    </div>
</body>
</html>
