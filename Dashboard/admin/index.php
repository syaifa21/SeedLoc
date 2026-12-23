<?php
// index.php - FIXED FILTERS, EXPORT & LAZY LOADING

require_once 'config.php';
require_once 'functions.php';
require_once 'actions.php';

$global_group_filter = '';
if (!empty($_GET['groupId']) && is_numeric($_GET['groupId'])) {
    $global_group_filter = (string)(int)$_GET['groupId'];
} elseif (file_exists(__DIR__ . '/../public_group.json')) {
    $__pubCfg = json_decode(@file_get_contents(__DIR__ . '/../public_group.json'), true);
    if (!empty($__pubCfg['groupId']) && is_numeric($__pubCfg['groupId'])) {
        $global_group_filter = (string)(int)$__pubCfg['groupId'];
    }
}

// =================================================================
// ENDPOINT API KHUSUS CLIENT-SIDE EXPORT
// =================================================================
if (isset($_GET['ajax_export'])) {
    $stl = 'set_time_limit';
    if (is_callable($stl))
        @$stl(0);
    $ins = 'ini_set';
    if (is_callable($ins))
        @$ins('memory_limit', '2048M');
    header('Content-Type: application/json');
    list($where, $params) = buildWhere('geotags', $pdo);
    $w_sql = $where ? "WHERE " . implode(' AND ', $where) : "";
    $base_sql = get_unified_geotags_base_sql($pdo);

    $sql = "SELECT geotags.*, projects.officers, COALESCE(projects.areaHa, '') AS areaHa, COALESCE(projects.desaKecamatan, '') AS desaKecamatan, COALESCE(projects.activityName, '') AS activityName
            FROM $base_sql AS geotags 
            LEFT JOIN projects ON geotags.projectId = projects.projectId 
            $w_sql ORDER BY geotags.timestamp DESC, geotags.raw_id DESC";

    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $data = $stmt->fetchAll();

        $last_id = 0;
        foreach ($data as &$row) {
            $row['full_photo_url'] = !empty($row['photoPath']) ? get_photo_url($row['photoPath'], $photo_base_url) : '';
            if ((int)$row['id'] > $last_id) {
                $last_id = (int)$row['id'];
            }
        }

        $scope = export_scope_key();
        $type = export_type_key($_GET['type'] ?? 'json');

        echo json_encode([
            'status' => 'success', 
            'data' => $data,
            'last_id' => $last_id,
            'scope' => $scope,
            'type' => $type
        ]);
    } catch (Exception $e) {
        echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
    }
    exit;
}
// =================================================================

// Optimization: Load Data PHP hanya untuk Dashboard & List NON-Geotags
if ($action === 'list' && $table === 'geotags') {
    $list_data = [];
    // Fetch project_groups agar dropdown tidak kosong
    $has_groups = false;
    try {
        $has_groups = $pdo->query("SHOW COLUMNS FROM projects LIKE 'groupId'")->rowCount() > 0;
    } catch (Exception $e) {
    }
    $project_groups = $has_groups ? $pdo->query("SELECT * FROM project_groups ORDER BY id DESC")->fetchAll() : [];
    $projects_list = $has_groups
        ? $pdo->query("SELECT p.projectId, p.locationName, p.activityName, p.groupId, pg.name AS groupName FROM projects p LEFT JOIN project_groups pg ON pg.id = p.groupId ORDER BY p.projectId DESC LIMIT 100")->fetchAll()
        : $pdo->query("SELECT projectId, locationName, activityName FROM projects ORDER BY projectId DESC LIMIT 100")->fetchAll();

} else {
    require_once 'fetch_data.php';
}

// Helper Filter (Masih dipakai untuk retensi filter saat reload/aksi lain)
$hidden_filters = '';
$filter_keys = ['search', 'page', 'projectId', 'groupId', 'condition', 'start_date', 'end_date', 'locationName', 'itemType', 'has_photo', 'is_duplicate', 'plot_number', 'sub_type', 'officer_filter', 'qr_status', 'size_filter'];
foreach ($filter_keys as $key) {
    if (isset($_GET[$key]) && $_GET[$key] !== '') {
        $hidden_filters .= '<input type="hidden" name="ret_' . htmlspecialchars($key) . '" value="' . htmlspecialchars($_GET[$key]) . '">';
    }
}
?>
<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>SeedLoc Admin Panel</title>
    <link rel="icon" href="https://seedloc.my.id/logo.png" type="image/png">

    <script src="https://unpkg.com/shp-write@0.3.2/shpwrite.js"></script>

    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
    <link rel="stylesheet" href="https://unpkg.com/leaflet.markercluster@1.4.1/dist/MarkerCluster.css" />
    <link rel="stylesheet" href="https://unpkg.com/leaflet.markercluster@1.4.1/dist/MarkerCluster.Default.css" />

    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
    <script src="https://unpkg.com/leaflet.markercluster@1.4.1/dist/leaflet.markercluster.js"></script>
    <script src='https://cdnjs.cloudflare.com/ajax/libs/leaflet-omnivore/0.3.4/leaflet-omnivore.min.js'></script>
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

    <script src="https://cdnjs.cloudflare.com/ajax/libs/jszip/3.10.1/jszip.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/FileSaver.js/2.0.5/FileSaver.min.js"></script>
    <script src="https://unpkg.com/fflate@0.8.2"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/piexifjs/1.0.6/piexif.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf-autotable/3.5.28/jspdf.plugin.autotable.min.js"></script>

    <style>
        /* BASE STYLES */
        body {
            font-family: 'Segoe UI', sans-serif;
            background: #f4f6f8;
            margin: 0;
            display: flex;
            height: 100vh;
            overflow: hidden;
            color: #333
        }

        .sidebar {
            width: 250px;
            background: #fff;
            border-right: 1px solid #e0e0e0;
            display: flex;
            flex-direction: column;
            flex-shrink: 0
        }

        .brand {
            padding: 20px;
            border-bottom: 1px solid #f0f0f0;
            font-weight: 700;
            color: #2E7D32;
            display: flex;
            align-items: center;
            gap: 10px;
            font-size: 18px
        }

        .nav {
            list-style: none;
            padding: 10px 0;
            margin: 0;
            flex: 1;
            overflow-y: auto
        }

        .nav a {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 12px 20px;
            color: #555;
            text-decoration: none;
            border-left: 4px solid transparent;
            transition: all 0.2s
        }

        .nav a:hover,
        .nav a.active {
            background: #e8f5e9;
            color: #2E7D32;
            border-left-color: #2E7D32
        }

        .main {
            flex: 1;
            padding: 25px;
            overflow-y: auto;
            display: flex;
            flex-direction: column
        }

        .header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
            margin-bottom: 22px
        }

        .card {
            background: #fff;
            padding: 20px;
            border-radius: 12px;
            box-shadow: 0 2px 6px rgba(15, 23, 42, 0.04);
            margin-bottom: 20px;
            border: 1px solid #e2e8f0
        }

        .btn {
            padding: 8px 14px;
            border: none;
            border-radius: 8px;
            color: #fff;
            cursor: pointer;
            text-decoration: none;
            font-size: 13.5px;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-weight: 600;
            transition: opacity 0.2s, transform 0.1s
        }

        .btn:hover {
            opacity: 0.92
        }

        .btn-p {
            background: #2E7D32
        }

        .btn-d {
            background: #DC2626
        }

        .btn-w {
            background: #D97706
        }

        .btn-b {
            background: #0284C7
        }

        .btn-i {
            background: #1D4ED8
        }

        /* TABLE & FORMS */
        table {
            width: 100%;
            border-collapse: collapse;
            font-size: 14px
        }

        th {
            background: #f8f9fa;
            font-weight: 600;
            color: #666;
            text-transform: uppercase;
            font-size: 12px;
            letter-spacing: 0.5px
        }

        th,
        td {
            padding: 12px 15px;
            border-bottom: 1px solid #eee;
            text-align: left;
            vertical-align: middle
        }

        tr:hover {
            background-color: #fafafa
        }

        /* Filter Bar Responsive */
        .filter-bar {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
            background: #fff;
            padding: 15px;
            border-radius: 10px;
            border: 1px solid #e0e0e0;
            margin-bottom: 20px;
            align-items: center
        }

        input,
        select,
        textarea {
            padding: 9px 12px;
            border: 1px solid #cbd5e1;
            border-radius: 8px;
            font-size: 14px;
            outline: none
        }

        input:focus,
        select:focus,
        textarea:focus {
            border-color: #2E7D32
        }

        /* PAGINATION JS */
        .pagination {
            display: flex;
            justify-content: center;
            gap: 5px;
            margin-top: 20px;
            flex-wrap: wrap;
        }

        .pagination a {
            padding: 8px 12px;
            border: 1px solid #ddd;
            background: #fff;
            color: #333;
            text-decoration: none;
            border-radius: 4px;
            font-size: 14px;
            transition: all 0.2s;
            cursor: pointer;
        }

        .pagination a:hover {
            background: #f0f0f0;
        }

        .pagination a.active {
            background: #2E7D32;
            color: #fff;
            border-color: #2E7D32;
            pointer-events: none;
        }

        .pagination a.disabled {
            color: #ccc;
            pointer-events: none;
            border-color: #eee;
        }

        /* MODALS & OTHERS */
        .status-badge {
            padding: 4px 8px;
            border-radius: 4px;
            font-size: 11px;
            font-weight: bold;
            text-transform: uppercase
        }

        .status-Active {
            background: #e8f5e9;
            color: #2E7D32
        }

        .status-Completed {
            background: #e3f2fd;
            color: #1976d2
        }

        /* Map specific */
        .custom-div-icon div {
            width: 100%;
            height: 100%;
            border-radius: 50%;
            border: 2px solid white;
            box-shadow: 0 0 3px black;
        }

        @media(max-width:768px) {
            .sidebar {
                width: 60px
            }

            .main {
                padding: 14px
            }

            .card {
                padding: 14px
            }

            .header h2 {
                font-size: 18px
            }

            .brand span,
            .nav span {
                display: none
            }

            .brand {
                justify-content: center;
                padding: 15px
            }

            .nav a {
                justify-content: center;
                padding: 15px
            }
        }
    </style>
</head>

<body>

    <?php
    if (isset($_SESSION['swal_success'])) {
        echo "<script>Swal.fire({icon:'success',title:'Berhasil',text:" . json_encode((string)$_SESSION['swal_success']) . ",timer:1800,showConfirmButton:false});</script>";
        unset($_SESSION['swal_success']);
    }
    if (isset($_SESSION['swal_error'])) {
        echo "<script>Swal.fire({icon:'error',title:'Gagal',text:" . json_encode((string)$_SESSION['swal_error']) . "});</script>";
        unset($_SESSION['swal_error']);
    }
    ?>

    <?php if ($action === 'login'): ?>
        <div style="width:100%;display:flex;justify-content:center;align-items:center;background:#eef2f5;">
            <div class="card" style="width:320px;text-align:center;padding:40px 30px;">
                <img src="https://seedloc.my.id/logo.png" width="80" style="margin-bottom:20px;border-radius:15px;">
                <h2 style="color:#2E7D32;margin-bottom:5px;">Admin Login</h2>
                <form method="post" style="margin-top:25px;">
                    <div style="margin-bottom:15px;"><input type="text" name="username" placeholder="Username"
                            style="width:100%;box-sizing:border-box;" required></div>
                    <div style="margin-bottom:20px;"><input type="password" name="password" placeholder="Password"
                            style="width:100%;box-sizing:border-box;" required></div>
                    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                    <button name="login" class="btn btn-p"
                        style="width:100%;justify-content:center;padding:12px;">LOGIN</button>
                </form>
            </div>
        </div>

    <?php else: ?>

        <nav class="sidebar">
            <div class="brand"><img src="https://seedloc.my.id/logo.png" width="32"> <span>SeedLoc</span></div>
            <ul class="nav">
                <li><a href="?action=dashboard"
                        class="<?= $action == 'dashboard' ? 'active' : '' ?>"><i class="fas fa-chart-pie"></i>
                        <span>Dashboard</span></a></li>
                <li><a href="?action=monitor"
                        class="<?= $action == 'monitor' ? 'active' : '' ?>"><i class="fas fa-bullseye"></i>
                        <span>Monitoring</span></a></li>
                <li><a href="?action=map" class="<?= $action == 'map' ? 'active' : '' ?>"><i
                            class="fas fa-map-marked-alt"></i> <span>Peta Sebaran</span></a></li>
                <li><a href="?action=layers" class="<?= $action == 'layers' ? 'active' : '' ?>"><i
                            class="fas fa-layer-group"></i> <span>Lapisan Overlay</span></a></li>
                <li><a href="?action=list&table=projects"
                        class="<?= ($action == 'list' && $table == 'projects') ? 'active' : '' ?>"><i
                            class="fas fa-folder-open"></i>
                        <span>Data Projects</span></a></li>
                <li><a href="?action=groups" class="<?= $action == 'groups' ? 'active' : '' ?>"><i
                            class="fas fa-layer-group"></i>
                        <span>Kelola Grup Project</span></a></li>
                <li><a href="?action=metadata" class="<?= $action == 'metadata' ? 'active' : '' ?>"><i
                            class="fas fa-tags"></i>
                        <span>Kelola Metadata SANTI</span></a></li>
                <li><a href="?action=list&table=geotags"
                        class="<?= ($action == 'list' && $table == 'geotags') ? 'active' : '' ?>"><i
                            class="fas fa-leaf"></i> <span>Data
                            Geotags</span></a></li>
                <li><a href="?action=gallery"
                        class="<?= $action == 'gallery' ? 'active' : '' ?>"><i class="fas fa-images"></i> <span>Galeri
                            Foto</span></a></li>
                <li><a href="qr_status.php"><i class="fas fa-qrcode"></i> <span>QR &amp; Pemantauan</span></a></li>
                <li><a href="app_update.php"><i class="fas fa-mobile-alt"></i> <span>Update Aplikasi (APK)</span></a></li>
                <li style="border-top:1px solid #f0f0f0;margin:10px 0;"></li>
                <li><a href="?action=users" class="<?= $action == 'users' ? 'active' : '' ?>"><i
                            class="fas fa-user-shield"></i>
                        <span>Admin Users</span></a></li>
                <li><a href="backup_db.php" target="_blank" style="color:#0277bd;"><i class="fas fa-database"></i>
                        <span>Backup Database</span></a></li>
                <li><a href="?action=logout" style="color:#d32f2f;"><i class="fas fa-sign-out-alt"></i>
                        <span>Keluar</span></a></li>
            </ul>
        </nav>

        <main class="main">

            <?php if ($action === 'dashboard'): ?>
                <div class="header"
                    style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:15px;">
                    <h2 style="margin:0;">Overview Dashboard
                        <?= !empty($_GET['groupId']) ? '<span style="color:#2E7D32;">- Grup Manual</span>' : '' ?>
                    </h2>
                    <form id="projectFilterForm" style="display:flex; align-items:center; gap:10px;">
                        <input type="hidden" name="action" value="dashboard">
                        <select name="groupId" onchange="document.getElementById('projectFilterForm').submit()"
                            style="padding:8px 15px; border:2px solid #2E7D32; border-radius:8px; min-width:250px; font-weight:bold; font-size:15px; outline:none; cursor:pointer; background:#fff;">
                            <option value="all">-- Semua Grup Kegiatan --</option>
                            <?php foreach ($project_groups as $p): ?>
                                <option value="<?= $p['id'] ?>" <?= ($_GET['groupId'] ?? '') == $p['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($p['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <input type="date" name="start_date" value="<?= htmlspecialchars($_GET['start_date'] ?? '') ?>"
                            onchange="document.getElementById('projectFilterForm').submit()"
                            style="padding:8px 10px; border-radius:8px; border:1px solid #ccc; outline:none;"
                            title="Dari Tanggal">
                        <span style="font-weight:bold; color:#555;">s/d</span>
                        <input type="date" name="end_date" value="<?= htmlspecialchars($_GET['end_date'] ?? '') ?>"
                            onchange="document.getElementById('projectFilterForm').submit()"
                            style="padding:8px 10px; border-radius:8px; border:1px solid #ccc; outline:none;"
                            title="Sampai Tanggal">

                        <a href="?action=groups" class="btn btn-b" style="padding:9px 12px; font-size:14px; border-radius:8px;"
                            title="Manajemen Grup Manual"><i class="fas fa-cog"></i></a>
                    </form>
                </div>

                <?php if (empty($stats)): ?>
                    <div class="card"
                        style="text-align:center; padding:60px 20px; color:#666; margin-top:20px; border:2px dashed #ccc; box-shadow:none;">
                        <i class="fas fa-hand-pointer fa-4x" style="color:#ddd; margin-bottom:20px;"></i>
                        <h3 style="margin-top:0; color:#444;">Belum Ada Grup Dipilih</h3>
                        <p style="font-size:15px; max-width:500px; margin:0 auto; line-height:1.5;">Silakan pilih salah satu Grup
                            Manual pada menu dropdown di atas untuk mulai melihat ringkasan data, grafik progres, dan leaderboard
                            petugas secara spesifik.</p>
                        <br>
                        <a href="?action=groups" class="btn btn-p"
                            style="padding:10px 20px; font-size:15px; margin-top:10px; display:inline-block;"><i
                                class="fas fa-layer-group"></i> Kelola Grup Kegiatan</a>
                    </div>
                <?php else: ?>

                    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:20px;margin-bottom:25px;">
                        <div class="card" style="border-left:5px solid #2E7D32;display:flex;align-items:center;gap:15px;">
                            <div style="background:#e8f5e9;padding:15px;border-radius:50%;color:#2E7D32;"><i
                                    class="fas fa-leaf fa-2x"></i></div>
                            <div>
                                <h2 style="margin:0;font-size:28px;"><?= $stats['geotags'] ?></h2><small style="color:#888;">Total
                                    Geotags</small>
                            </div>
                        </div>
                        <div class="card" style="border-left:5px solid #1976d2;display:flex;align-items:center;gap:15px;">
                            <div style="background:#e3f2fd;padding:15px;border-radius:50%;color:#1976d2;"><i
                                    class="fas fa-folder fa-2x"></i></div>
                            <div>
                                <h2 style="margin:0;font-size:28px;"><?= $stats['projects'] ?></h2><small style="color:#888;">Active
                                    Projects</small>
                            </div>
                        </div>
                    </div>

                    <div style="display:flex;gap:20px;flex-wrap:wrap;margin-bottom:20px;">
                        <div class="card" style="flex:1;min-width:300px;">
                            <h4>Kondisi Tanaman</h4><canvas id="c1"></canvas>
                        </div>
                        <div class="card" style="flex:2;min-width:400px;">
                            <h4>Aktivitas Harian</h4><canvas id="c2"></canvas>
                        </div>
                    </div>
                    <div class="card" style="width:100%; box-sizing:border-box;">
                        <h4>Jumlah Data per Lokasi</h4>
                        <div style="height:350px;"><canvas id="c3"></canvas></div>
                    </div>

                    <div class="card" style="width:100%; box-sizing:border-box; margin-top:20px;">
                        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:15px;">
                            <h4><i class="fas fa-trophy" style="color:#f39c12;"></i> Top 10 Perolehan Petugas</h4>
                        </div>
                        <div style="overflow-x:auto;">
                            <table>
                                <thead>
                                    <tr>
                                        <th width="50" style="text-align:center;">Rank</th>
                                        <th>Nama Petugas</th>
                                        <th style="text-align:right;">Total Perolehan</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($stats['officer_stats'])): ?>
                                        <tr>
                                            <td colspan="3" align="center" style="padding:20px;color:#999;">Belum ada data masuk.</td>
                                        </tr>
                                    <?php else:
                                        $rank = 1;
                                        foreach ($stats['officer_stats'] as $off): ?>
                                            <tr>
                                                <td align="center">
                                                    <?php if ($rank == 1): ?><i class="fas fa-medal" style="color:#FFD700;"></i>
                                                    <?php elseif ($rank == 2): ?><i class="fas fa-medal" style="color:#C0C0C0;"></i>
                                                    <?php elseif ($rank == 3): ?><i class="fas fa-medal" style="color:#CD7F32;"></i>
                                                    <?php else:
                                                        echo $rank;
                                                    endif; ?>
                                                </td>
                                                <td>
                                                    <div style="font-weight:bold;color:#333;"><?= $off['officers'] ?></div>
                                                </td>
                                                <td align="right">
                                                    <span class="status-badge"
                                                        style="background:#e8f5e9;color:#2E7D32;font-size:14px;padding:5px 10px;">
                                                        <?= number_format($off['total']) ?> Pohon
                                                    </span>
                                                </td>
                                            </tr>
                                            <?php $rank++; endforeach; endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                    <script>
                        new Chart(document.getElementById('c1'), { type: 'doughnut', data: { labels: <?= json_encode(array_keys($stats['cond'])) ?>, datasets: [{ data: <?= json_encode(array_values($stats['cond'])) ?>, backgroundColor: ['#4caf50', '#ffeb3b', '#f44336', '#ff9800'] }] } });
                        new Chart(document.getElementById('c2'), { type: 'line', data: { labels: <?= json_encode(array_keys($stats['daily'])) ?>, datasets: [{ label: 'Geotag Masuk', data: <?= json_encode(array_values($stats['daily'])) ?>, borderColor: '#2E7D32', tension: 0.3, fill: true, backgroundColor: 'rgba(46,125,50,0.1)' }] } });
                        new Chart(document.getElementById('c3'), { type: 'bar', data: { labels: <?= json_encode(array_keys($stats['loc_stats'])) ?>, datasets: [{ label: 'Jumlah Data', data: <?= json_encode(array_values($stats['loc_stats'])) ?>, backgroundColor: '#1976d2', borderRadius: 4 }] }, options: { responsive: true, maintainAspectRatio: false, scales: { y: { beginAtZero: true, ticks: { precision: 0 } } } } });
                    </script>
                <?php endif; ?>

            <?php elseif ($action === 'metadata'): 
                $meta_candidates = [
                    __DIR__ . '/../../api/metadata.php',
                    __DIR__ . '/../api/metadata.php',
                    __DIR__ . '/api/metadata.php',
                    dirname(dirname(__DIR__)) . '/api/metadata.php',
                    dirname(__DIR__) . '/api/metadata.php'
                ];
                $meta_file = null;
                foreach ($meta_candidates as $cand) {
                    if (file_exists($cand)) {
                        $meta_file = $cand;
                        break;
                    }
                }
                $meta = ($meta_file && file_exists($meta_file)) ? include($meta_file) : ['treeTypes' => [], 'locations' => []];
                if (!is_array($meta)) $meta = ['treeTypes' => [], 'locations' => []];
                
                $fileTrees = $meta['treeTypes'] ?? [];
                $fileLocs = $meta['locations'] ?? [];

                $pub_meta_cfg_file = __DIR__ . '/../public_group.json';
                $pub_meta_cfg = file_exists($pub_meta_cfg_file) ? json_decode(file_get_contents($pub_meta_cfg_file), true) : [];
                $active_pub_meta_gid = (!empty($pub_meta_cfg['groupId']) && $pub_meta_cfg['groupId'] !== 'all') ? (int)$pub_meta_cfg['groupId'] : 0;
                $selectedMetaGroup = isset($_GET['meta_groupId']) ? (int)$_GET['meta_groupId'] : (isset($_GET['groupId']) && $_GET['groupId'] !== 'all' ? (int)$_GET['groupId'] : $active_pub_meta_gid);

                // 1. Cek tabel santi_metadata di DB (Master SANTI per Group Project)
                $santiTrees = [];
                $santiLocs = [];
                $isCustomGroupMeta = false;
                try {
                    $pdo->exec("CREATE TABLE IF NOT EXISTS santi_metadata (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        groupId INT NOT NULL DEFAULT 0,
                        type VARCHAR(50) NOT NULL,
                        name VARCHAR(255) NOT NULL,
                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                        UNIQUE KEY uq_group_type_name (groupId, type, name)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

                    $hasGroupCol = $pdo->query("SHOW COLUMNS FROM santi_metadata LIKE 'groupId'")->rowCount() > 0;
                    if (!$hasGroupCol) {
                        $pdo->exec("ALTER TABLE santi_metadata ADD COLUMN groupId INT NOT NULL DEFAULT 0 AFTER id");
                    }
                    $oldIdx = $pdo->query("SHOW INDEX FROM santi_metadata WHERE Key_name = 'uq_type_name'")->rowCount() > 0;
                    if ($oldIdx) {
                        try { $pdo->exec("ALTER TABLE santi_metadata DROP INDEX uq_type_name"); } catch(Exception $e) {}
                        try { $pdo->exec("ALTER TABLE santi_metadata ADD UNIQUE KEY uq_group_type_name (groupId, type, name)"); } catch(Exception $e) {}
                    }

                    $stT = $pdo->prepare("SELECT name FROM santi_metadata WHERE groupId = ? AND type = 'treeTypes' ORDER BY id ASC");
                    $stT->execute([$selectedMetaGroup]);
                    $santiTrees = $stT->fetchAll(PDO::FETCH_COLUMN);

                    $stL = $pdo->prepare("SELECT name FROM santi_metadata WHERE groupId = ? AND type = 'locations' ORDER BY id ASC");
                    $stL->execute([$selectedMetaGroup]);
                    $santiLocs = $stL->fetchAll(PDO::FETCH_COLUMN);

                    if ($selectedMetaGroup > 0 && (!empty($santiTrees) || !empty($santiLocs))) {
                        $isCustomGroupMeta = true;
                    }

                    // Fallback ke Global (groupId = 0) sebagai template awal jika grup ini belum punya daftar sendiri
                    if (empty($santiTrees) && $selectedMetaGroup > 0) {
                        $santiTrees = $pdo->query("SELECT name FROM santi_metadata WHERE groupId = 0 AND type = 'treeTypes' ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
                    }
                    if (empty($santiLocs) && $selectedMetaGroup > 0) {
                        $santiLocs = $pdo->query("SELECT name FROM santi_metadata WHERE groupId = 0 AND type = 'locations' ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
                    }
                } catch(Exception $e) {}

                if (!empty($santiTrees)) {
                    $baseTrees = $santiTrees;
                } else {
                    $baseTrees = $fileTrees;
                    try {
                        $gtTrees = $pdo->query("SELECT DISTINCT itemType FROM geotags WHERE itemType IS NOT NULL AND itemType != '' AND itemType != 'BLANKO'")->fetchAll(PDO::FETCH_COLUMN);
                        if (!empty($gtTrees)) $baseTrees = array_merge($baseTrees, $gtTrees);
                    } catch(Exception $e) {}
                }

                if (!empty($santiLocs)) {
                    $baseLocs = $santiLocs;
                } else {
                    $baseLocs = $fileLocs;
                    try {
                        $gtLocs = $pdo->query("SELECT DISTINCT locationName FROM geotags WHERE locationName IS NOT NULL AND locationName != ''")->fetchAll(PDO::FETCH_COLUMN);
                        $prLocs = $pdo->query("SELECT DISTINCT locationName FROM projects WHERE locationName IS NOT NULL AND locationName != ''")->fetchAll(PDO::FETCH_COLUMN);
                        if (!empty($gtLocs)) $baseLocs = array_merge($baseLocs, $gtLocs);
                        if (!empty($prLocs)) $baseLocs = array_merge($baseLocs, $prLocs);
                    } catch(Exception $e) {}
                }

                // 3. Bersihkan & rapikan daftar
                $cleanList = function($merged) {
                    $unique = [];
                    $lowerSeen = [];
                    $hasLainnya = false;
                    foreach ($merged as $item) {
                        $trimmed = trim($item);
                        if ($trimmed === '' || $trimmed === 'BLANKO' || $trimmed === 'Metadata File Not Found') continue;
                        if (strcasecmp($trimmed, 'Lainnya') === 0 || strcasecmp($trimmed, 'Lainnnya') === 0) {
                            $hasLainnya = true;
                            continue;
                        }
                        $low = strtolower($trimmed);
                        if (!isset($lowerSeen[$low])) {
                            $lowerSeen[$low] = true;
                            $unique[] = $trimmed;
                        }
                    }
                    if ($hasLainnya) {
                        $unique[] = 'Lainnya';
                    }
                    return array_values($unique);
                };

                $allTrees = $cleanList($baseTrees);
                $allLocs = $cleanList($baseLocs);
            ?>
                <div class="header" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px;">
                    <div>
                        <h2 style="margin:0; display:flex; align-items:center; gap:10px;">
                            <span style="background:#E8F5E9; color:#2E7D32; width:36px; height:36px; border-radius:10px; display:inline-flex; align-items:center; justify-content:center;"><i class="fas fa-sliders-h"></i></span>
                            Kelola Metadata SANTI
                        </h2>
                        <small style="color:#64748b; display:block; margin-top:4px;">Atur daftar <b>Jenis Pohon</b> &amp; <b>Lokasi Penanaman</b> secara visual per Group Project (mendukung tambah cepat, edit inline, urutkan A-Z, dan paste massal).</small>
                    </div>
                    <form method="get" style="display:flex; align-items:center; gap:8px;">
                        <input type="hidden" name="action" value="metadata">
                        <label style="font-weight:600; font-size:13px; color:#1B5E20;">Group Project:</label>
                        <select name="meta_groupId" onchange="this.form.submit()" style="padding:9px 14px; border:2px solid #2E7D32; border-radius:10px; font-weight:600; background:#fff; cursor:pointer; min-width:240px;">
                            <option value="0" <?= $selectedMetaGroup === 0 ? 'selected' : '' ?>>🌐 Global / Default Semua Grup</option>
                            <?php foreach ($project_groups as $pg):
                                $isActM = ($active_pub_meta_gid > 0 && $active_pub_meta_gid === (int)$pg['id']);
                            ?>
                                <option value="<?= (int)$pg['id'] ?>" <?= $selectedMetaGroup === (int)$pg['id'] ? 'selected' : '' ?>>
                                    🗂️ <?= htmlspecialchars($pg['name']) ?> (#<?= (int)$pg['id'] ?>)<?= $isActM ? ' ★ Aktif' : '' ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </form>
                </div>

                <!-- Quick Group Pills -->
                <div style="display:flex; gap:8px; flex-wrap:wrap; margin-bottom:14px;">
                    <a href="?action=metadata&meta_groupId=0" class="btn" style="text-decoration:none; padding:6px 12px; font-size:12.5px; border-radius:20px; background:<?= $selectedMetaGroup === 0 ? '#1E293B' : '#fff' ?>; color:<?= $selectedMetaGroup === 0 ? '#fff' : '#334155' ?>; border:1px solid #CBD5E1;">
                        <i class="fas fa-globe"></i> Global (Default)
                    </a>
                    <?php foreach ($project_groups as $pg):
                        $isSelG = ($selectedMetaGroup === (int)$pg['id']);
                        $isActM = ($active_pub_meta_gid > 0 && $active_pub_meta_gid === (int)$pg['id']);
                    ?>
                        <a href="?action=metadata&meta_groupId=<?= (int)$pg['id'] ?>" class="btn" style="text-decoration:none; padding:6px 12px; font-size:12.5px; border-radius:20px; background:<?= $isSelG ? '#2E7D32' : '#E8F5E9' ?>; color:<?= $isSelG ? '#fff' : '#1B5E20' ?>; border:1px solid #A5D6A7;">
                            <?= $isActM ? '<i class="fas fa-star" style="font-size:11px;"></i> ' : '' ?><?= htmlspecialchars($pg['name']) ?>
                        </a>
                    <?php endforeach; ?>
                </div>

                <div class="card" style="max-width: 1120px; padding:20px; border-radius:14px;">
                    <div style="background:<?= $selectedMetaGroup > 0 ? '#F0FDF4' : '#EFF6FF' ?>; border:1px solid <?= $selectedMetaGroup > 0 ? '#BBF7D0' : '#BFDBFE' ?>; padding:12px 16px; border-radius:10px; margin-bottom:18px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; font-size:13px;">
                        <div>
                            <?php if ($selectedMetaGroup > 0):
                                $gNameCur = 'Group #' . $selectedMetaGroup;
                                foreach ($project_groups as $pg) { if ((int)$pg['id'] === $selectedMetaGroup) { $gNameCur = $pg['name']; break; } }
                            ?>
                                <b><i class="fas fa-layer-group" style="color:#15803D;"></i> Group Aktif: <span style="color:#15803D;"><?= htmlspecialchars($gNameCur) ?></span></b>
                                <?= $isCustomGroupMeta ? '<span style="background:#16A34A;color:#fff;padding:3px 10px;border-radius:12px;font-size:11px;margin-left:8px;font-weight:600;">Tersimpan Khusus Grup Ini</span>' : '<span style="background:#F59E0B;color:#fff;padding:3px 10px;border-radius:12px;font-size:11px;margin-left:8px;font-weight:600;">Belum Disimpan (Mengikuti Global)</span>' ?>
                            <?php else: ?>
                                <b><i class="fas fa-globe" style="color:#1D4ED8;"></i> Metadata Global (Default)</b> — Dipakai otomatis jika Group Project belum memiliki daftar khusus.
                            <?php endif; ?>
                        </div>
                        <span id="metaUnsavedBadge" style="display:none; background:#FEF3C7; color:#B45309; border:1px solid #FCD34D; padding:4px 10px; border-radius:12px; font-size:12px; font-weight:600;">
                            <i class="fas fa-exclamation-circle"></i> Ada perubahan belum disimpan
                        </span>
                    </div>

                    <form method="post" action="index.php?action=metadata&meta_groupId=<?= (int)$selectedMetaGroup ?>" id="santiMetadataForm" onsubmit="syncMetaBeforeSubmit()">
                        <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                        <input type="hidden" name="meta_groupId" value="<?= (int)$selectedMetaGroup ?>">

                        <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(360px, 1fr)); gap:20px;">
                            <!-- PANEL 1: JENIS POHON -->
                            <div style="border:1px solid #E2E8F0; border-radius:12px; background:#FAFAFA; overflow:hidden; display:flex; flex-direction:column;">
                                <div style="background:#ECFDF5; border-bottom:1px solid #D1FAE5; padding:12px 16px; display:flex; justify-content:space-between; align-items:center;">
                                    <div style="font-weight:700; color:#065F46; font-size:14.5px; display:flex; align-items:center; gap:8px;">
                                        <i class="fas fa-seedling"></i> Jenis Pohon (Tree Types)
                                    </div>
                                    <span id="treeCountBadge" style="background:#059669; color:#fff; padding:2px 10px; border-radius:12px; font-size:12px; font-weight:600;">0 item</span>
                                </div>
                                <div style="padding:14px; display:flex; flex-direction:column; gap:10px; flex:1;">
                                    <div style="display:flex; gap:8px;">
                                        <input type="text" id="addTreeInput" placeholder="Ketik jenis pohon baru lalu Enter..." style="flex:1; padding:9px 12px; border:1px solid #CBD5E1; border-radius:8px; background:#fff;" onkeydown="if(event.key==='Enter'){event.preventDefault(); metaAddItem('tree');}">
                                        <button type="button" class="btn btn-p" onclick="metaAddItem('tree')" style="padding:9px 14px; border-radius:8px;"><i class="fas fa-plus"></i> Tambah</button>
                                    </div>
                                    <div style="display:flex; gap:6px; flex-wrap:wrap; align-items:center;">
                                        <input type="text" id="searchTreeInput" placeholder="Cari jenis..." oninput="metaRender('tree')" style="flex:1; min-width:140px; padding:6px 10px; border:1px solid #E2E8F0; border-radius:6px; font-size:12.5px; background:#fff;">
                                        <button type="button" class="btn" onclick="metaSort('tree')" style="background:#fff; color:#334155; border:1px solid #CBD5E1; padding:6px 10px; font-size:12px;" title="Urutkan A-Z"><i class="fas fa-sort-alpha-down"></i> A-Z</button>
                                        <button type="button" class="btn" onclick="metaToggleRaw('tree')" id="btnRawTree" style="background:#fff; color:#0284C7; border:1px solid #BAE6FD; padding:6px 10px; font-size:12px;" title="Paste banyak baris sekaligus"><i class="fas fa-paste"></i> Paste / Teks</button>
                                    </div>
                                    <div id="treeListContainer" style="background:#fff; border:1px solid #E2E8F0; border-radius:8px; padding:10px; min-height:260px; max-height:360px; overflow-y:auto; display:flex; flex-direction:column; gap:6px;"></div>
                                    <textarea name="treeTypes" id="treeRawTextarea" rows="12" oninput="metaSyncFromRaw('tree')" style="display:none; width:100%; padding:10px; border:1px solid #93C5FD; border-radius:8px; font-family:monospace; font-size:13px; box-sizing:border-box;"><?= htmlspecialchars(implode("\n", $allTrees)) ?></textarea>
                                </div>
                            </div>

                            <!-- PANEL 2: LOKASI PENANAMAN -->
                            <div style="border:1px solid #E2E8F0; border-radius:12px; background:#FAFAFA; overflow:hidden; display:flex; flex-direction:column;">
                                <div style="background:#EFF6FF; border-bottom:1px solid #DBEAFE; padding:12px 16px; display:flex; justify-content:space-between; align-items:center;">
                                    <div style="font-weight:700; color:#1E40AF; font-size:14.5px; display:flex; align-items:center; gap:8px;">
                                        <i class="fas fa-map-marker-alt"></i> Lokasi Penanaman
                                    </div>
                                    <span id="locCountBadge" style="background:#2563EB; color:#fff; padding:2px 10px; border-radius:12px; font-size:12px; font-weight:600;">0 item</span>
                                </div>
                                <div style="padding:14px; display:flex; flex-direction:column; gap:10px; flex:1;">
                                    <div style="display:flex; gap:8px;">
                                        <input type="text" id="addLocInput" placeholder="Ketik nama lokasi/blok lalu Enter..." style="flex:1; padding:9px 12px; border:1px solid #CBD5E1; border-radius:8px; background:#fff;" onkeydown="if(event.key==='Enter'){event.preventDefault(); metaAddItem('loc');}">
                                        <button type="button" class="btn btn-b" onclick="metaAddItem('loc')" style="padding:9px 14px; border-radius:8px; background:#2563EB;"><i class="fas fa-plus"></i> Tambah</button>
                                    </div>
                                    <div style="display:flex; gap:6px; flex-wrap:wrap; align-items:center;">
                                        <input type="text" id="searchLocInput" placeholder="Cari lokasi..." oninput="metaRender('loc')" style="flex:1; min-width:140px; padding:6px 10px; border:1px solid #E2E8F0; border-radius:6px; font-size:12.5px; background:#fff;">
                                        <button type="button" class="btn" onclick="metaSort('loc')" style="background:#fff; color:#334155; border:1px solid #CBD5E1; padding:6px 10px; font-size:12px;" title="Urutkan A-Z"><i class="fas fa-sort-alpha-down"></i> A-Z</button>
                                        <button type="button" class="btn" onclick="metaToggleRaw('loc')" id="btnRawLoc" style="background:#fff; color:#0284C7; border:1px solid #BAE6FD; padding:6px 10px; font-size:12px;" title="Paste banyak baris sekaligus"><i class="fas fa-paste"></i> Paste / Teks</button>
                                    </div>
                                    <div id="locListContainer" style="background:#fff; border:1px solid #E2E8F0; border-radius:8px; padding:10px; min-height:260px; max-height:360px; overflow-y:auto; display:flex; flex-direction:column; gap:6px;"></div>
                                    <textarea name="locations" id="locRawTextarea" rows="12" oninput="metaSyncFromRaw('loc')" style="display:none; width:100%; padding:10px; border:1px solid #93C5FD; border-radius:8px; font-family:monospace; font-size:13px; box-sizing:border-box;"><?= htmlspecialchars(implode("\n", $allLocs)) ?></textarea>
                                </div>
                            </div>
                        </div>

                        <div style="margin-top:20px; padding-top:16px; border-top:1px solid #E2E8F0; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px;">
                            <small style="color:#64748b;"><i class="fas fa-info-circle"></i> Klik ikon pensil untuk mengubah nama item, atau gunakan <b>Paste / Teks</b> untuk tempel massal dari Excel.</small>
                            <button type="submit" name="update_metadata" class="btn btn-p" style="padding:12px 28px; font-size:15px; border-radius:10px;">
                                <i class="fas fa-save"></i> Simpan Metadata <?= $selectedMetaGroup > 0 ? 'Grup Ini' : 'Global' ?>
                            </button>
                        </div>
                    </form>
                </div>

                <script>
                    (function() {
                        const metaState = {
                            tree: <?= json_encode(array_values($allTrees), JSON_UNESCAPED_UNICODE) ?>,
                            loc: <?= json_encode(array_values($allLocs), JSON_UNESCAPED_UNICODE) ?>
                        };
                        const rawVisible = { tree: false, loc: false };

                        function markDirty() {
                            const b = document.getElementById('metaUnsavedBadge');
                            if (b) b.style.display = 'inline-flex';
                        }

                        function syncTextarea(kind) {
                            const ta = document.getElementById(kind === 'tree' ? 'treeRawTextarea' : 'locRawTextarea');
                            if (ta) ta.value = metaState[kind].join('\n');
                        }

                        window.metaRender = function(kind) {
                            const container = document.getElementById(kind === 'tree' ? 'treeListContainer' : 'locListContainer');
                            const badge = document.getElementById(kind === 'tree' ? 'treeCountBadge' : 'locCountBadge');
                            const searchEl = document.getElementById(kind === 'tree' ? 'searchTreeInput' : 'searchLocInput');
                            const q = (searchEl ? searchEl.value : '').trim().toLowerCase();
                            const items = metaState[kind];

                            if (badge) badge.textContent = items.length + ' item';
                            syncTextarea(kind);
                            if (!container) return;

                            const filtered = items.map((val, idx) => ({ val, idx })).filter(o => !q || o.val.toLowerCase().includes(q));
                            if (filtered.length === 0) {
                                container.innerHTML = '<div style="text-align:center; color:#94a3b8; padding:30px 10px; font-size:13px;">' + (q ? 'Tidak ada item yang cocok.' : 'Belum ada data. Tambahkan di kolom atas.') + '</div>';
                                return;
                            }

                            container.innerHTML = filtered.map(o => {
                                const safeVal = o.val.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
                                return '<div style="display:flex; align-items:center; justify-content:space-between; gap:8px; padding:7px 10px; border:1px solid #E2E8F0; border-radius:8px; background:#F8FAFC;">'
                                    + '<div style="display:flex; align-items:center; gap:8px; min-width:0; flex:1;">'
                                    + '<span style="color:#94a3b8; font-size:11.5px; min-width:22px;">' + (o.idx + 1) + '.</span>'
                                    + '<span style="font-size:13.5px; font-weight:500; color:#1E293B; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;">' + safeVal + '</span>'
                                    + '</div>'
                                    + '<div style="display:flex; gap:4px;">'
                                    + '<button type="button" onclick="metaEditItem(\'' + kind + '\',' + o.idx + ')" style="border:none; background:#E0F2FE; color:#0369A1; width:26px; height:26px; border-radius:6px; cursor:pointer;" title="Ubah"><i class="fas fa-pen" style="font-size:11px;"></i></button>'
                                    + '<button type="button" onclick="metaRemoveItem(\'' + kind + '\',' + o.idx + ')" style="border:none; background:#FEE2E2; color:#B91C1C; width:26px; height:26px; border-radius:6px; cursor:pointer;" title="Hapus"><i class="fas fa-times" style="font-size:12px;"></i></button>'
                                    + '</div>'
                                    + '</div>';
                            }).join('');
                        };

                        window.metaAddItem = function(kind) {
                            const inp = document.getElementById(kind === 'tree' ? 'addTreeInput' : 'addLocInput');
                            if (!inp) return;
                            const val = inp.value.trim();
                            if (!val) return;
                            const exists = metaState[kind].some(x => x.toLowerCase() === val.toLowerCase());
                            if (exists) {
                                Swal.fire({ icon: 'info', title: 'Sudah ada', text: '"' + val + '" sudah ada di daftar.', timer: 1600, showConfirmButton: false });
                                return;
                            }
                            metaState[kind].push(val);
                            inp.value = '';
                            markDirty();
                            metaRender(kind);
                        };

                        window.metaEditItem = function(kind, idx) {
                            const cur = metaState[kind][idx];
                            Swal.fire({
                                title: 'Ubah Nama',
                                input: 'text',
                                inputValue: cur,
                                showCancelButton: true,
                                confirmButtonText: 'Simpan',
                                cancelButtonText: 'Batal',
                                confirmButtonColor: '#2E7D32'
                            }).then(res => {
                                if (res.isConfirmed && res.value && res.value.trim() !== '') {
                                    metaState[kind][idx] = res.value.trim();
                                    markDirty();
                                    metaRender(kind);
                                }
                            });
                        };

                        window.metaRemoveItem = function(kind, idx) {
                            metaState[kind].splice(idx, 1);
                            markDirty();
                            metaRender(kind);
                        };

                        window.metaSort = function(kind) {
                            const hasLainnya = metaState[kind].some(x => x.toLowerCase() === 'lainnya');
                            const rest = metaState[kind].filter(x => x.toLowerCase() !== 'lainnya').sort((a, b) => a.localeCompare(b, 'id'));
                            if (hasLainnya) rest.push('Lainnya');
                            metaState[kind] = rest;
                            markDirty();
                            metaRender(kind);
                        };

                        window.metaToggleRaw = function(kind) {
                            rawVisible[kind] = !rawVisible[kind];
                            const ta = document.getElementById(kind === 'tree' ? 'treeRawTextarea' : 'locRawTextarea');
                            const box = document.getElementById(kind === 'tree' ? 'treeListContainer' : 'locListContainer');
                            const btn = document.getElementById(kind === 'tree' ? 'btnRawTree' : 'btnRawLoc');
                            if (ta && box) {
                                ta.style.display = rawVisible[kind] ? 'block' : 'none';
                                box.style.display = rawVisible[kind] ? 'none' : 'flex';
                                if (btn) btn.innerHTML = rawVisible[kind] ? '<i class="fas fa-list"></i> Mode Kartu' : '<i class="fas fa-paste"></i> Paste / Teks';
                            }
                        };

                        window.metaSyncFromRaw = function(kind) {
                            const ta = document.getElementById(kind === 'tree' ? 'treeRawTextarea' : 'locRawTextarea');
                            if (!ta) return;
                            const lines = ta.value.split(/\r?\n/).map(s => s.trim()).filter(Boolean);
                            const seen = new Set();
                            metaState[kind] = lines.filter(s => {
                                const k = s.toLowerCase();
                                if (seen.has(k)) return false;
                                seen.add(k);
                                return true;
                            });
                            const badge = document.getElementById(kind === 'tree' ? 'treeCountBadge' : 'locCountBadge');
                            if (badge) badge.textContent = metaState[kind].length + ' item';
                            markDirty();
                        };

                        window.syncMetaBeforeSubmit = function() {
                            if (rawVisible.tree) metaSyncFromRaw('tree'); else syncTextarea('tree');
                            if (rawVisible.loc) metaSyncFromRaw('loc'); else syncTextarea('loc');
                        };

                        metaRender('tree');
                        metaRender('loc');
                    })();
                </script>

            <?php elseif ($action === 'monitor'): ?>
                <div class="header"
                    style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:15px;">
                    <h2 style="margin:0;">Monitoring Target Penanaman
                        <?= !empty($_GET['groupId']) && $_GET['groupId'] != 'all' ? '<span style="color:#2E7D32;">- Grup Terpilih</span>' : '' ?>
                    </h2>
                    <form id="monitorFilterForm" style="display:flex; align-items:center;">
                        <input type="hidden" name="action" value="monitor">
                        <select name="groupId" onchange="document.getElementById('monitorFilterForm').submit()"
                            style="padding:8px 15px; border:2px solid #2E7D32; border-radius:8px; min-width:250px; font-weight:bold; font-size:15px; outline:none; cursor:pointer; background:#fff;">
                            <option value="all">-- Semua Grup --</option>
                            <?php foreach ($project_groups as $p): ?>
                                <option value="<?= $p['id'] ?>" <?= ($_GET['groupId'] ?? '') == $p['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($p['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </form>
                </div>
                <div class="card">
                    <div style="margin-bottom:20px;"><select id="locationSelect" onchange="switchTable(this.value)"
                            style="padding:10px; border:1px solid #2E7D32; min-width:200px;"><?php $first_id = '';
                            foreach ($loc_keys as $id => $name):
                                if ($first_id === '')
                                    $first_id = $id; ?>
                                <option value="<?= $id ?>"><?= htmlspecialchars($name) ?></option><?php endforeach; ?>
                        </select></div>
                    <?php foreach ($monitoring_tables as $id => $rows): ?>
                        <div id="<?= $id ?>" class="monitor-table" style="display: <?= ($id === $first_id) ? 'block' : 'none' ?>;">
                            <table class="table">
                                <thead>
                                    <tr style="background:#f1f8e9;">
                                        <th style="padding:15px;">Jenis Bibit</th>
                                        <th style="text-align:center;">Target</th>
                                        <th style="text-align:center;">Tertanam</th>
                                        <th style="width:40%;">Progress</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($rows)): ?>
                                        <tr>
                                            <td colspan="4" align="center">Belum ada target.</td>
                                        </tr>
                                    <?php else:
                                        foreach ($rows as $r):
                                            $color = $r['percent'] < 50 ? '#c62828' : ($r['percent'] < 100 ? '#f57f17' : '#2E7D32'); ?>
                                            <tr>
                                                <td style="padding:15px;"><b><?= $r['jenis'] ?></b></td>
                                                <td align="center"><?= number_format($r['target']) ?></td>
                                                <td align="center"><b><?= number_format($r['real']) ?></b></td>
                                                <td style="padding:15px;">
                                                    <div style="background:#eee;height:10px;border-radius:10px;overflow:hidden;">
                                                        <div
                                                            style="width:<?= $r['percent'] > 100 ? 100 : $r['percent'] ?>%;background:<?= $color ?>;height:100%;">
                                                        </div>
                                                    </div><small style="color:<?= $color ?>;font-weight:bold;"><?= $r['percent'] ?>%</small>
                                                </td>
                                            </tr>
                                        <?php endforeach; endif; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endforeach; ?>
                </div>
                <script>function switchTable(id) { document.querySelectorAll('.monitor-table').forEach(el => el.style.display = 'none'); if (document.getElementById(id)) document.getElementById(id).style.display = 'block'; }</script>

            <?php elseif ($action === 'map'): ?>

                <div class="header">
                    <h2>Peta Sebaran Real-time</h2>
                </div>

                <form class="filter-bar">
                    <input type="hidden" name="action" value="map">

                    <input type="text" name="search" placeholder="Cari ID, Petugas, atau Detail..."
                        value="<?= htmlspecialchars($_GET['search'] ?? '') ?>" style="max-width:200px; flex:1;">

                    <select name="groupId" style="max-width:150px;" onchange="this.form.submit()">
                        <option value="all">Semua Grup</option>
                        <?php foreach ($project_groups as $p): ?>
                            <option value="<?= $p['id'] ?>" <?= ($_GET['groupId'] ?? '') == $p['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($p['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>

                    <input type="date" name="start_date" value="<?= htmlspecialchars($_GET['start_date'] ?? '') ?>"
                        style="max-width:130px;" title="Dari Tanggal">
                    <input type="date" name="end_date" value="<?= htmlspecialchars($_GET['end_date'] ?? '') ?>"
                        style="max-width:130px;" title="Sampai Tanggal">

                    <select name="locationName" style="max-width:150px;">
                        <option value="all">Semua Lokasi</option>
                        <?php foreach ($locations_list as $loc): ?>
                            <option value="<?= htmlspecialchars($loc) ?>" <?= ($_GET['locationName'] ?? '') == $loc ? 'selected' : '' ?>>
                                <?= htmlspecialchars($loc) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>

                    <select name="itemType" style="max-width:150px;">
                        <option value="all">Semua Jenis</option>
                        <?php foreach ($tree_types as $type): ?>
                            <option value="<?= htmlspecialchars($type) ?>" <?= ($_GET['itemType'] ?? '') == $type ? 'selected' : '' ?>>
                                <?= htmlspecialchars($type) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>

                    <select name="condition">
                        <option value="all">Semua Kondisi</option>
                        <option value="Hidup" <?= ($_GET['condition'] ?? '') == 'Hidup' ? 'selected' : '' ?>>Hidup</option>
                        <option value="Merana" <?= ($_GET['condition'] ?? '') == 'Merana' ? 'selected' : '' ?>>Merana</option>
                        <option value="Mati" <?= ($_GET['condition'] ?? '') == 'Mati' ? 'selected' : '' ?>>Mati</option>
                    </select>

                    <button class="btn btn-p">Filter</button>
                    <a href="?action=map" class="btn btn-d">Reset</a>
                </form>

                <div class="card" style="padding:0; overflow:hidden; position:relative;">
                    <div id="map" style="height:650px; z-index: 1;"></div>
                </div>

                <script>
                    // A. Inisialisasi Peta & Base Layers
                    var m = L.map('map').setView([-6.9, 107.6], 10); // Default View (Jabar)

                    var streets = L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                        attribution: '&copy; OpenStreetMap', maxZoom: 19
                    });

                    var satellite = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', {
                        attribution: '&copy; Esri', maxZoom: 19
                    });

                    // Restore Layer Pilihan User
                    var savedLayer = localStorage.getItem('SelectedLayer');
                    if (savedLayer === 'Satelit') { m.addLayer(satellite); } else { m.addLayer(streets); }

                    var baseMaps = { "Peta Jalan": streets, "Satelit": satellite };
                    var overlayMaps = {};

                    // B. KML LAYER & ZOOM BUTTON
                    <?php if (file_exists($kml_file_path)): ?>
                        var kmlLayer = omnivore.kml('<?= $kml_url_path ?>?t=<?= time() ?>').on('ready', function () {
                            this.eachLayer(function (layer) {
                                if (layer.feature && layer.feature.properties) {
                                    var desc = layer.feature.properties.description || layer.feature.properties.name || "Area Batas";
                                    layer.bindPopup(desc);
                                }
                            });
                        });

                        overlayMaps["Batas Area (KML)"] = kmlLayer;
                        m.addLayer(kmlLayer); // Default ON

                        // Tombol Custom: Zoom to KML Area
                        var ZoomControl = L.Control.extend({
                            options: { position: 'topright' },
                            onAdd: function (map) {
                                var container = L.DomUtil.create('div', 'leaflet-bar leaflet-control custom-map-btn');
                                container.innerHTML = '<i class="fas fa-expand-arrows-alt"></i>';
                                container.title = "Fokus ke Area Batas";
                                container.style.backgroundColor = 'white';
                                container.style.width = '30px'; container.style.height = '30px';
                                container.style.lineHeight = '30px'; container.style.textAlign = 'center';
                                container.style.cursor = 'pointer'; container.style.fontSize = '14px';

                                container.onclick = function () {
                                    if (kmlLayer && kmlLayer.getBounds().isValid()) { map.fitBounds(kmlLayer.getBounds()); }
                                    else { Swal.fire('Info', 'Layer area tidak ditemukan.', 'info'); }
                                };
                                return container;
                            }
                        });
                        m.addControl(new ZoomControl());
                    <?php endif; ?>

                    L.control.layers(baseMaps, overlayMaps).addTo(m);
                    m.on('baselayerchange', function (e) { localStorage.setItem('SelectedLayer', e.name); });

                    // C. MARKER CLUSTERING & DATA RENDERING
                    var markers = L.markerClusterGroup({
                        chunkedLoading: true,
                        chunkInterval: 200,
                        chunkDelay: 50
                    });

                    var pts = <?= json_encode($map_data ?? []) ?>;
                    if (!Array.isArray(pts)) pts = [];

                    var bounds = [];
                    var mapDataStore = {};

                    // Helper: Buka Modal Detail dari Klik Marker
                    window.openDetailFromMap = function (id) {
                        if (mapDataStore[id]) {
                            viewDetail(mapDataStore[id]);
                        }
                    };

                    // Loading Indicator
                    if (pts.length > 2000) {
                        Swal.fire({
                            title: 'Memuat Peta...',
                            text: 'Menampilkan ' + pts.length + ' titik...',
                            allowOutsideClick: false,
                            didOpen: () => { Swal.showLoading(); }
                        });
                    }

                    // Render Marker (Async)
                    setTimeout(function () {
                        pts.forEach(p => {
                            var lat = parseFloat(p.latitude);
                            var lng = parseFloat(p.longitude);

                            if (!isNaN(lat) && !isNaN(lng)) {
                                mapDataStore[p.id] = p;

                                var color = (p.condition == 'Hidup' || p.condition == 'Baik') ? 'green' : ((p.condition == 'Merana') ? 'orange' : 'red');

                                var icon = L.divIcon({
                                    className: 'custom-div-icon',
                                    html: `<div style="background-color:${color}; width:12px; height:12px; border-radius:50%; border:2px solid white; box-shadow:0 0 3px black;"></div>`,
                                    iconSize: [12, 12], iconAnchor: [6, 6]
                                });

                                var photoUrl = p.photoPath ? (p.photoPath.startsWith('http') ? p.photoPath : '<?= $photo_base_url ?>' + p.photoPath) : '';

                                // Isi Popup di Peta -> DIBERI LAZY LOADING
                                var popupContent = `
                            <div style="min-width:200px; text-align:center;">
                                <b style="font-size:14px;">${p.itemType}</b> <br>
                                <span style="font-size:10px; color:#666;">#${p.id} - ${p.locationName}</span><br>
                                <span style="color:${color}; font-weight:bold;">${p.condition}</span><br>
                                ${photoUrl ? `<img src="${photoUrl}" loading="lazy" style="width:100%; height:120px; object-fit:cover; margin-top:5px; border-radius:4px; background:#eee;">` : ''}
                                
                                <div style="margin-top:10px; display:flex; gap:5px;">
                                    <button onclick="openDetailFromMap('${p.id}')" class="btn btn-i" style="flex:1; padding:5px; font-size:11px; border-radius:4px;">
                                        <i class="fas fa-info-circle"></i> Detail Pop-up
                                    </button>
                                    <a href="?action=edit&table=geotags&id=${p.id}" class="btn btn-b" style="flex:1; padding:5px; font-size:11px; text-decoration:none; color:white; border-radius:4px;">
                                        <i class="fas fa-edit"></i> Edit
                                    </a>
                                </div>
                            </div>
                        `;

                                var mkr = L.marker([lat, lng], { icon: icon });
                                mkr.bindPopup(popupContent);
                                markers.addLayer(mkr);
                                bounds.push([lat, lng]);
                            }
                        });

                        m.addLayer(markers);
                        Swal.close();

                        <?php if (!file_exists($kml_file_path)): ?>
                            if (bounds.length) m.fitBounds(bounds);
                        <?php endif; ?>

                    }, 500); 
                </script>

            <?php elseif ($action === 'layers'): ?>
                <div class="header">
                    <h2>Manajemen Layer</h2>
                </div>
                <div class="card" style="text-align:center;">
                    <h3>Upload File KML/KMZ</h3>
                    <?php if (file_exists($kml_file_path)): ?>
                        <p style="color:green;">File terpasang: <b>admin_layer.kml</b></p><?php endif; ?>
                    <?php if (is_admin()): ?>
                        <form method="post" enctype="multipart/form-data" style="margin-top:20px;">
                            <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                            <input type="file" name="kml_file" required
                                style="border:1px solid #ddd;padding:10px;width:100%;margin-bottom:10px;">
                            <button name="upload_kml" class="btn btn-p">Upload</button> <button name="delete_kml"
                                class="btn btn-d">Hapus Layer</button>
                        </form>
                    <?php else: ?>
                        <p style="color:red;">Akses terbatas.</p><?php endif; ?>
                </div>

            <?php elseif (in_array($action, ['list', 'users'])):
                $pk = ($table == 'projects') ? 'projectId' : 'id';
                // Simpan filter untuk Form Delete Multiple
                $hidden_filters = '<input type="hidden" name="action" value="list"><input type="hidden" name="table" value="' . $table . '"><input type="hidden" name="search" value="' . htmlspecialchars($_GET['search'] ?? '') . '">';
                ?>
                <div class="header" style="display:flex;justify-content:space-between;align-items:center;">
                    <h2 style="margin:0;">Data <?= ucfirst($table) ?></h2>
                    <div style="display:flex; gap:10px; flex-wrap:wrap;">
                        <?php if ($table == 'geotags'): ?>
                            <button type="button" onclick="generateBlankoGlobal()" class="btn btn-w" style="background:#8e44ad;"
                                title="Buat QR Blanko secara Massal tanpa perlu data petugas dulu"><i class="fas fa-qrcode"></i> + Buat Blanko</button>
                            <button type="button" onclick="chooseExportAll()" class="btn btn-w" style="background:#f39c12;"
                                title="Akan mendownload data sesuai filter Grup/Waktu/Lokasi yang aktif di bawah."><i
                                    class="fas fa-download"></i> Download Data (Terfilter)</button>
                            <button type="button" onclick="generateBeritaAcaraPDF()" class="btn btn-d" style="background:#be123c;"
                                title="Cetak Laporan / Berita Acara PDF 1-Klik sesuai Grup & Mode aktif"><i
                                    class="fas fa-file-pdf"></i> Berita Acara PDF</button>
                            <button type="button" onclick="openTallySheetExportModal()" class="btn btn-p" style="background:#0f766e;"
                                title="Ekspor Format Resmi Tally Sheet 1 (Tanaman), 2 (Regenerasi Alam), 3 (Satwa)"><i
                                    class="fas fa-table"></i> Tally Sheet (1/2/3)</button>
                        <?php elseif ($table == 'projects'): ?>
                            <button type="button" onclick="openMassCreateProjectModal(0, '?action=list&table=projects')" class="btn btn-w" style="background:#0284C7;"
                                title="Buat banyak Project sekaligus (Tabel Multi-Baris / Generator Lokasi & Tim / Paste Excel)"><i class="fas fa-layer-group"></i> + Mass Create Project</button>
                        <?php endif; ?>
                        <a href="?action=create&table=<?= $action == 'users' ? 'admin_users' : $table ?>" class="btn btn-p"><i
                                class="fas fa-plus-circle"></i> Tambah Data</a>
                    </div>
                </div>

                <?php if ($action == 'list'): ?>
                    <form class="filter-bar" id="filterForm">
                        <input type="hidden" name="action" value="list"><input type="hidden" name="table" value="<?= $table ?>">

                        <?php if ($table == 'geotags'):
                            $selectedGeoGroup = $_GET['groupId'] ?? ($global_group_filter !== '' ? $global_group_filter : 'all');
                            $plot_numbers_list = [];
                            $officers_filter_list = [];
                            try {
                                $plot_numbers_list = $pdo->query("SELECT DISTINCT plotNumber FROM geotags WHERE plotNumber IS NOT NULL AND plotNumber != '' ORDER BY plotNumber ASC LIMIT 200")->fetchAll(PDO::FETCH_COLUMN);
                                $offSet = [];
                                foreach ($pdo->query("SELECT DISTINCT officerName FROM geotags WHERE officerName IS NOT NULL AND officerName != '' LIMIT 100")->fetchAll(PDO::FETCH_COLUMN) as $on) {
                                    $offSet[trim($on)] = true;
                                }
                                foreach ($projects_list as $prItem) {
                                    foreach (explode(',', (string)($prItem['officers'] ?? '')) as $part) {
                                        $pt = trim($part);
                                        if ($pt !== '' && $pt !== '-') $offSet[$pt] = true;
                                    }
                                }
                                $officers_filter_list = array_keys($offSet);
                                sort($officers_filter_list);
                            } catch (Throwable $e) {}
                        ?>
                            <div style="width:100%; display:flex; flex-direction:column; gap:10px;">
                                <!-- Baris 1: Pencarian & Filter Utama -->
                                <div style="display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
                                    <input type="text" name="search" placeholder="Cari ID, Plot, Jenis, Lokasi, Petugas..."
                                        value="<?= htmlspecialchars($_GET['search'] ?? '') ?>" style="min-width:220px; flex:2;">

                                    <select name="groupId" id="geoGroupFilter" style="min-width:190px; flex:1; border:2px solid #2E7D32; font-weight:600;" onchange="onGeoGroupChange(this.value)">
                                        <option value="all" <?= $selectedGeoGroup === 'all' ? 'selected' : '' ?>>Semua Grup</option>
                                        <?php foreach ($project_groups as $p):
                                            $isActGeoG = ($global_group_filter !== '' && (string)$global_group_filter === (string)$p['id']);
                                        ?>
                                            <option value="<?= (int)$p['id'] ?>" <?= (string)$selectedGeoGroup === (string)$p['id'] ? 'selected' : '' ?>>
                                                <?= htmlspecialchars($p['name']) ?><?= $isActGeoG ? ' ★ (Aktif)' : '' ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>

                                    <select name="projectId" id="geoProjectFilter" style="min-width:210px; flex:1.2;" onchange="loadGeotagsData(1)">
                                        <option value="all">Semua Project</option>
                                        <?php foreach ($projects_list as $p):
                                            $pGid = (string)($p['groupId'] ?? '');
                                            $pLabel = '#' . $p['projectId'] . ' - ' . ($p['locationName'] ?: '-') . (!empty($p['activityName']) ? ' (' . $p['activityName'] . ')' : '');
                                        ?>
                                            <option value="<?= (int)$p['projectId'] ?>" data-gid="<?= htmlspecialchars($pGid) ?>" <?= ($_GET['projectId'] ?? '') == $p['projectId'] ? 'selected' : '' ?>>
                                                <?= htmlspecialchars($pLabel) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>

                                    <select name="locationName" style="min-width:140px; flex:1;" onchange="loadGeotagsData(1)">
                                        <option value="all">Semua Lokasi</option>
                                        <?php foreach ($locations_list as $loc): ?>
                                            <option value="<?= htmlspecialchars($loc) ?>" <?= ($_GET['locationName'] ?? '') == $loc ? 'selected' : '' ?>>
                                                <?= htmlspecialchars($loc) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>

                                    <select name="itemType" style="min-width:140px; flex:1;" onchange="loadGeotagsData(1)">
                                        <option value="all">Semua Jenis</option>
                                        <option value="BLANKO" <?= ($_GET['itemType'] ?? '') == 'BLANKO' ? 'selected' : '' ?>>BLANKO (Kosong)</option>
                                        <?php foreach ($tree_types as $type): ?>
                                            <option value="<?= htmlspecialchars($type) ?>" <?= ($_GET['itemType'] ?? '') == $type ? 'selected' : '' ?>>
                                                <?= htmlspecialchars($type) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <!-- Baris 2: Kondisi, Foto, Mode, Duplikat, Tanggal & Tombol -->
                                <div style="display:flex; gap:8px; flex-wrap:wrap; align-items:center; padding-top:8px; border-top:1px dashed #e2e8f0;">
                                    <select name="condition" style="min-width:120px;" onchange="loadGeotagsData(1)">
                                        <option value="all">Semua Kondisi</option>
                                        <option value="Hidup" <?= ($_GET['condition'] ?? '') == 'Hidup' ? 'selected' : '' ?>>Hidup</option>
                                        <option value="Merana" <?= ($_GET['condition'] ?? '') == 'Merana' ? 'selected' : '' ?>>Merana</option>
                                        <option value="Mati" <?= ($_GET['condition'] ?? '') == 'Mati' ? 'selected' : '' ?>>Mati</option>
                                    </select>

                                    <select name="has_photo" style="min-width:120px;" onchange="loadGeotagsData(1)">
                                        <option value="all">Semua Foto</option>
                                        <option value="yes" <?= ($_GET['has_photo'] ?? '') == 'yes' ? 'selected' : '' ?>>Ada Foto</option>
                                        <option value="no" <?= ($_GET['has_photo'] ?? '') == 'no' ? 'selected' : '' ?>>Tanpa Foto</option>
                                    </select>

                                    <select name="entry_type" id="entryTypeFilter" style="min-width:155px;" onchange="syncModeTabsAndLoad(this.value)">
                                        <option value="all">Semua Mode (3 Mode)</option>
                                        <option value="penanaman" <?= in_array(($_GET['entry_type'] ?? ''), ['tanam', 'penanaman'], true) ? 'selected' : '' ?>>1. Mode Penanaman</option>
                                        <option value="pemantauan" <?= in_array(($_GET['entry_type'] ?? ''), ['monitoring', 'pemantauan'], true) ? 'selected' : '' ?>>2. Mode Pemantauan</option>
                                        <option value="penilaian" <?= ($_GET['entry_type'] ?? '') == 'penilaian' ? 'selected' : '' ?>>3. Mode Penilaian</option>
                                    </select>

                                    <select name="plot_number" style="min-width:130px;" onchange="loadGeotagsData(1)">
                                        <option value="all">Semua Plot</option>
                                        <?php foreach ($plot_numbers_list as $pn): ?>
                                            <option value="<?= htmlspecialchars($pn) ?>" <?= ($_GET['plot_number'] ?? '') === $pn ? 'selected' : '' ?>>
                                                Plot: <?= htmlspecialchars($pn) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>

                                    <select name="sub_type" style="min-width:145px;" onchange="loadGeotagsData(1)">
                                        <option value="all">Sub-Tipe / Fase</option>
                                        <option value="Tanaman" <?= ($_GET['sub_type'] ?? '') === 'Tanaman' ? 'selected' : '' ?>>Tanaman</option>
                                        <option value="Regenerasi Alam" <?= ($_GET['sub_type'] ?? '') === 'Regenerasi Alam' ? 'selected' : '' ?>>Regenerasi Alam</option>
                                        <option value="Satwa" <?= ($_GET['sub_type'] ?? '') === 'Satwa' ? 'selected' : '' ?>>Satwa</option>
                                        <option value="Tahun ke-3" <?= ($_GET['sub_type'] ?? '') === 'Tahun ke-3' ? 'selected' : '' ?>>Fase: Tahun ke-3</option>
                                        <option value="Tahun ke-5" <?= ($_GET['sub_type'] ?? '') === 'Tahun ke-5' ? 'selected' : '' ?>>Fase: Tahun ke-5</option>
                                        <option value="Tahun ke-10" <?= ($_GET['sub_type'] ?? '') === 'Tahun ke-10' ? 'selected' : '' ?>>Fase: Tahun ke-10</option>
                                        <option value="Tahun ke-15" <?= ($_GET['sub_type'] ?? '') === 'Tahun ke-15' ? 'selected' : '' ?>>Fase: Tahun ke-15</option>
                                        <option value="Tahun ke-20" <?= ($_GET['sub_type'] ?? '') === 'Tahun ke-20' ? 'selected' : '' ?>>Fase: Tahun ke-20</option>
                                    </select>

                                    <select name="officer_filter" style="min-width:140px;" onchange="loadGeotagsData(1)">
                                        <option value="all">Semua Petugas</option>
                                        <?php foreach ($officers_filter_list as $ofc): ?>
                                            <option value="<?= htmlspecialchars($ofc) ?>" <?= ($_GET['officer_filter'] ?? '') === $ofc ? 'selected' : '' ?>>
                                                <?= htmlspecialchars($ofc) ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>

                                    <select name="qr_status" style="min-width:135px;" onchange="loadGeotagsData(1)">
                                        <option value="all">Semua QR</option>
                                        <option value="with_qr" <?= ($_GET['qr_status'] ?? '') === 'with_qr' ? 'selected' : '' ?>>Pakai QR / PUP</option>
                                        <option value="no_qr" <?= ($_GET['qr_status'] ?? '') === 'no_qr' ? 'selected' : '' ?>>Tanpa QR (Manual)</option>
                                    </select>

                                    <select name="size_filter" style="min-width:145px;" onchange="loadGeotagsData(1)">
                                        <option value="all">Semua Ukuran</option>
                                        <option value="h_lt_50" <?= ($_GET['size_filter'] ?? '') === 'h_lt_50' ? 'selected' : '' ?>>Tinggi &lt; 50 cm</option>
                                        <option value="h_50_100" <?= ($_GET['size_filter'] ?? '') === 'h_50_100' ? 'selected' : '' ?>>Tinggi 50–100 cm</option>
                                        <option value="h_gt_100" <?= ($_GET['size_filter'] ?? '') === 'h_gt_100' ? 'selected' : '' ?>>Tinggi &gt; 100 cm</option>
                                        <option value="d_lt_10" <?= ($_GET['size_filter'] ?? '') === 'd_lt_10' ? 'selected' : '' ?>>Diameter &lt; 10 mm</option>
                                        <option value="d_gte_10" <?= ($_GET['size_filter'] ?? '') === 'd_gte_10' ? 'selected' : '' ?>>Diameter &ge; 10 mm</option>
                                    </select>

                                    <select name="is_duplicate" style="min-width:150px;" onchange="loadGeotagsData(1)">
                                        <option value="all">Cek Duplikat</option>
                                        <option value="exact" <?= ($_GET['is_duplicate'] ?? '') == 'exact' ? 'selected' : '' ?>>Koordinat Persis</option>
                                        <option value="near" <?= ($_GET['is_duplicate'] ?? '') == 'near' ? 'selected' : '' ?>>Koordinat Dekat (1m)</option>
                                        <option value="photo" <?= ($_GET['is_duplicate'] ?? '') == 'photo' ? 'selected' : '' ?>>File Foto Sama</option>
                                    </select>

                                    <input type="date" name="start_date" value="<?= htmlspecialchars($_GET['start_date'] ?? '') ?>"
                                        style="max-width:135px;" title="Mulai Tanggal" onchange="loadGeotagsData(1)">
                                    <span style="color:#64748b; font-size:12px;">s/d</span>
                                    <input type="date" name="end_date" value="<?= htmlspecialchars($_GET['end_date'] ?? '') ?>"
                                        style="max-width:135px;" title="Sampai Tanggal" onchange="loadGeotagsData(1)">

                                    <div style="margin-left:auto; display:flex; gap:6px;">
                                        <button class="btn btn-b" type="submit"><i class="fas fa-search"></i> Cari</button>
                                        <a href="?action=list&table=geotags&groupId=all" class="btn btn-d" title="Reset semua filter & tampilkan semua grup"><i class="fas fa-sync"></i> Reset</a>
                                    </div>
                                </div>
                            </div>
                            <script>
                                function filterGeoProjectOptions(gid) {
                                    var sel = document.getElementById('geoProjectFilter');
                                    if (!sel) return;
                                    var curVal = sel.value;
                                    var curStillValid = false;
                                    Array.from(sel.options).forEach(function(opt) {
                                        if (opt.value === 'all') { opt.hidden = false; return; }
                                        var og = opt.getAttribute('data-gid') || '';
                                        var show = (gid === 'all' || gid === '' || og === String(gid));
                                        opt.hidden = !show;
                                        if (show && opt.value === curVal) curStillValid = true;
                                    });
                                    if (!curStillValid && curVal !== 'all') sel.value = 'all';
                                }
                                function onGeoGroupChange(gid) {
                                    filterGeoProjectOptions(gid);
                                    if (typeof loadGeotagsData === 'function') loadGeotagsData(1);
                                }
                                document.addEventListener('DOMContentLoaded', function() {
                                    var gf = document.getElementById('geoGroupFilter');
                                    if (gf) filterGeoProjectOptions(gf.value);
                                });
                            </script>
                        <?php elseif ($table == 'projects'): ?>
                            <input type="text" name="search" placeholder="Cari ID, Nama Kegiatan, Lokasi, Petugas..."
                                value="<?= htmlspecialchars($_GET['search'] ?? '') ?>" style="flex:1; min-width:220px;">
                            <select name="groupId" style="max-width:260px;" onchange="document.getElementById('filterForm').submit()">
                                <option value="all" <?= ($selected_proj_group ?? 'all') === 'all' ? 'selected' : '' ?>>Semua Grup</option>
                                <option value="unassigned" <?= ($selected_proj_group ?? '') === 'unassigned' ? 'selected' : '' ?>>
                                    Belum Terikat Grup<?= !empty($unassigned_project_count) ? " ({$unassigned_project_count})" : '' ?>
                                </option>
                                <?php foreach ($project_groups as $pg):
                                    $isActG = (isset($active_public_gid) && $active_public_gid !== 'all' && (string)$active_public_gid === (string)$pg['id']);
                                ?>
                                    <option value="<?= (int)$pg['id'] ?>" <?= (string)($selected_proj_group ?? '') === (string)$pg['id'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($pg['name']) ?><?= $isActG ? ' ★ (Grup Aktif)' : '' ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        <?php else: ?>
                            <input type="text" name="search" placeholder="Cari..."
                                value="<?= htmlspecialchars($_GET['search'] ?? '') ?>" style="flex:1;">
                        <?php endif; ?>

                        <?php if ($table != 'geotags'): ?>
                            <button class="btn btn-b" type="submit"><i class="fas fa-search"></i> Cari</button>
                            <a href="?action=list&table=<?= $table ?>" class="btn btn-d"><i class="fas fa-sync"></i></a>
                        <?php endif; ?>
                    </form>

                    <form method="post" id="bulkForm">
                        <?= $hidden_filters ?>
                        <?php if ($table == 'geotags'): 
                            $curModeTab = $_GET['entry_type'] ?? 'all';
                            if ($curModeTab === 'tanam') $curModeTab = 'penanaman';
                            if ($curModeTab === 'monitoring') $curModeTab = 'pemantauan';
                        ?>
                            <!-- Bar Rekap Data Terfilter (Total, Persentase Kondisi, Per Lokasi) -->
                            <div id="geotagsRecapBar" style="background:#fff; border:1px solid #e2e8f0; border-radius:10px; padding:12px 15px; margin-bottom:12px; display:none;">
                                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
                                    <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;" id="recapSummaryBadges"></div>
                                </div>
                                <div id="recapLocationChips" style="display:flex; gap:6px; flex-wrap:wrap; margin-top:8px; padding-top:8px; border-top:1px dashed #e2e8f0;"></div>
                            </div>
                            <!-- Tab Pemisah 3 Mode agar tidak pusing -->
                            <div id="adminModeTabs" style="display:flex; gap:8px; flex-wrap:wrap; margin-bottom:12px;">
                                <button type="button" class="btn mode-tab-btn" data-mode="all" onclick="switchAdminModeTab('all')" style="background:<?= $curModeTab === 'all' ? '#1E293B' : '#fff' ?>; color:<?= $curModeTab === 'all' ? '#fff' : '#334155' ?>; border:1px solid #CBD5E1; padding:7px 14px; font-size:12.5px;">
                                    <i class="fas fa-layer-group"></i> Semua Mode
                                </button>
                                <button type="button" class="btn mode-tab-btn" data-mode="penanaman" onclick="switchAdminModeTab('penanaman')" style="background:<?= $curModeTab === 'penanaman' ? '#2E7D32' : '#E8F5E9' ?>; color:<?= $curModeTab === 'penanaman' ? '#fff' : '#2E7D32' ?>; border:1px solid #A5D6A7; padding:7px 14px; font-size:12.5px;">
                                    <i class="fas fa-seedling"></i> 1. Penanaman
                                </button>
                                <button type="button" class="btn mode-tab-btn" data-mode="pemantauan" onclick="switchAdminModeTab('pemantauan')" style="background:<?= $curModeTab === 'pemantauan' ? '#6A1B9A' : '#F3E5F5' ?>; color:<?= $curModeTab === 'pemantauan' ? '#fff' : '#6A1B9A' ?>; border:1px solid #CE93D8; padding:7px 14px; font-size:12.5px;">
                                    <i class="fas fa-clipboard-check"></i> 2. Pemantauan (Sampling Plot)
                                </button>
                                <button type="button" class="btn mode-tab-btn" data-mode="penilaian" onclick="switchAdminModeTab('penilaian')" style="background:<?= $curModeTab === 'penilaian' ? '#D97706' : '#FEF3C7' ?>; color:<?= $curModeTab === 'penilaian' ? '#fff' : '#B45309' ?>; border:1px solid #FCD34D; padding:7px 14px; font-size:12.5px;">
                                    <i class="fas fa-award"></i> 3. Penilaian
                                </button>
                            </div>
                            <div
                                style="background:#e8f5e9;padding:12px;border-radius:8px;margin-bottom:15px;display:flex;gap:10px;align-items:center;border:1px solid #c8e6c9;flex-wrap:wrap;">
                                <i class="fas fa-check-square" style="color:#2E7D32;"></i> <b>Aksi Terpilih:</b>
                                <select name="bulk_action_type" required style="border-color:#2E7D32;"
                                    onchange="toggleBulkInputs(this.value)">
                                    <option value="">-- Pilih Aksi --</option>
                                    <option value="mass_edit_type">Ubah Jenis Pohon</option>
                                    <option value="delete_selected">Hapus Data</option>
                                    <option value="print_qr">Cetak QR Code</option>
                                </select>
                                <select name="new_tree_type" id="newTreeTypeInput" style="display:none; border-color:#1976d2;">
                                    <option value="">-- Pilih Jenis Baru --</option><?php foreach ($tree_types as $t): ?>
                                        <option value="<?= htmlspecialchars($t) ?>"><?= htmlspecialchars($t) ?></option><?php endforeach; ?>
                                </select>
                                <button type="button" onclick="confirmBulk()" class="btn btn-w">Proses</button> <button
                                    name="bulk_action" id="realBulkBtn" style="display:none;"></button><input type="hidden"
                                    name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                            </div>
                            <script>function toggleBulkInputs(val) { var t = document.getElementById('newTreeTypeInput'); if (val === 'mass_edit_type') { t.style.display = 'inline-block'; t.required = true; } else { t.style.display = 'none'; t.required = false; } }</script>
                        <?php elseif ($table == 'projects'): ?>
                            <?php
                                $curProjG = $selected_proj_group ?? 'all';
                                $activePubName = '';
                                if (!empty($active_public_gid) && $active_public_gid !== 'all') {
                                    foreach ($project_groups as $pgItem) {
                                        if ((string)$pgItem['id'] === (string)$active_public_gid) {
                                            $activePubName = $pgItem['name'];
                                            break;
                                        }
                                    }
                                }
                            ?>
                            <div style="display:flex; gap:8px; flex-wrap:wrap; margin-bottom:12px; align-items:center;">
                                <?php if ($activePubName !== ''): ?>
                                    <a href="?action=list&table=projects&groupId=<?= urlencode((string)$active_public_gid) ?>" class="btn"
                                       style="background:<?= (string)$curProjG === (string)$active_public_gid ? '#2E7D32' : '#E8F5E9' ?>; color:<?= (string)$curProjG === (string)$active_public_gid ? '#fff' : '#2E7D32' ?>; border:1px solid #A5D6A7; padding:7px 14px; font-size:12.5px; text-decoration:none;">
                                        <i class="fas fa-star"></i> Grup Aktif: <?= htmlspecialchars($activePubName) ?>
                                    </a>
                                <?php endif; ?>
                                <a href="?action=list&table=projects&groupId=unassigned" class="btn"
                                   style="background:<?= $curProjG === 'unassigned' ? '#D97706' : '#FEF3C7' ?>; color:<?= $curProjG === 'unassigned' ? '#fff' : '#B45309' ?>; border:1px solid #FCD34D; padding:7px 14px; font-size:12.5px; text-decoration:none;">
                                    <i class="fas fa-unlink"></i> Belum Terikat Grup (<?= (int)($unassigned_project_count ?? 0) ?>)
                                </a>
                                <a href="?action=list&table=projects&groupId=all" class="btn"
                                   style="background:<?= $curProjG === 'all' ? '#1E293B' : '#fff' ?>; color:<?= $curProjG === 'all' ? '#fff' : '#334155' ?>; border:1px solid #CBD5E1; padding:7px 14px; font-size:12.5px; text-decoration:none;">
                                    <i class="fas fa-layer-group"></i> Semua Grup
                                </a>
                            </div>
                            <div
                                style="background:#eff6ff;padding:12px;border-radius:8px;margin-bottom:15px;display:flex;gap:10px;align-items:center;border:1px solid #bfdbfe;flex-wrap:wrap;">
                                <i class="fas fa-check-square" style="color:#0284C7;"></i> <b>Aksi Massal Project Terpilih:</b>
                                <select name="bulk_action_type" required style="border-color:#0284C7;"
                                    onchange="toggleProjectBulkInputs(this.value)">
                                    <option value="">-- Pilih Aksi --</option>
                                    <option value="mass_move_group">Pindahkan ke Grup Kegiatan</option>
                                    <option value="mass_change_status">Ubah Status Project (Active/Completed)</option>
                                    <option value="export_selected_projects">Export Data Project (CSV / Excel)</option>
                                    <option value="copy_share_projects">Salin Daftar Project (Share WA)</option>
                                    <option value="delete_selected">Hapus Project Terpilih</option>
                                </select>
                                <select name="bulk_group_id" id="bulkProjectGroupInput" style="display:none; border-color:#0284C7;">
                                    <option value="">-- Tanpa Grup (Unassigned) --</option>
                                    <?php foreach ($project_groups as $pg): ?>
                                        <option value="<?= (int)$pg['id'] ?>"><?= htmlspecialchars($pg['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <select name="bulk_project_status" id="bulkProjectStatusInput" style="display:none; border-color:#0284C7;">
                                    <option value="Active">Active</option>
                                    <option value="Completed">Completed</option>
                                </select>
                                <button type="button" onclick="confirmBulk()" class="btn btn-b" style="background:#0284C7;">Proses</button>
                                <button name="bulk_action" id="realBulkBtn" style="display:none;"></button>
                                <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                            </div>
                            <script>
                                function toggleProjectBulkInputs(val) {
                                    var g = document.getElementById('bulkProjectGroupInput');
                                    var s = document.getElementById('bulkProjectStatusInput');
                                    if (g) g.style.display = (val === 'mass_move_group') ? 'inline-block' : 'none';
                                    if (s) s.style.display = (val === 'mass_change_status') ? 'inline-block' : 'none';
                                }
                            </script>
                        <?php endif; ?>

                        <div class="card" style="padding:0;overflow:hidden;">
                            <div style="overflow-x:auto;">
                                <table>
                                    <thead>
                                        <tr>
                                            <?php if ($table == 'geotags'): ?>
                                                <th width="30"><input type="checkbox" onclick="toggle(this)"></th>
                                                <th width="40">No</th>
                                                <th>Foto</th>
                                                <th>ID</th>
                                                <th>Mode &amp; Plot/Jalur</th>
                                                <th>QR Code</th>
                                                <th>Jenis / Spesies</th>
                                                <th>Ukuran / Jml</th>
                                                <th>Petugas</th>
                                                <th>Lokasi</th>
                                                <th>Koordinat</th>
                                                <th>Tanggal</th>
                                                <th>Kondisi / Klasifikasi / Umur</th>
                                                <th>Keterangan</th>
                                            <?php else: ?>
                                                <th width="30"><input type="checkbox" onclick="toggle(this)"></th>
                                                <th>ID Project</th>
                                                <th>Grup</th>
                                                <th>Nama Kegiatan</th>
                                                <th>Lokasi Project</th>
                                                <th>Petugas</th>
                                                <th>Status</th>
                                            <?php endif; ?>
                                            <th style="text-align:right;">Aksi</th>
                                        </tr>
                                    </thead>
                                    <tbody id="<?= ($table == 'geotags') ? 'geotagsTableBody' : '' ?>">
                                        <?php if ($table != 'geotags'): ?>
                                            <?php if (empty($list_data)): ?>
                                                <tr>
                                                    <td colspan="11" align="center" style="padding:30px;">Tidak ada data.</td>
                                                </tr><?php else:
                                                foreach ($list_data as $r): ?>
                                                    <tr>
                                                        <td><input type="checkbox" name="selected_ids[]" value="<?= $r['projectId'] ?>" class="cb"></td>
                                                        <td><b>#<?= $r['projectId'] ?></b></td>
                                                        <td><span
                                                                style="background:#e3f2fd;color:#1976d2;padding:2px 6px;border-radius:4px;font-size:12px;"><?= htmlspecialchars($r['groupName'] ?? 'Unassigned') ?></span>
                                                        </td>
                                                        <td><?= $r['activityName'] ?></td>
                                                        <td><?= $r['locationName'] ?></td>
                                                        <td><?= $r['officers'] ?></td>
                                                        <td><span class="status-badge status-<?= $r['status'] ?>"><?= $r['status'] ?></span>
                                                        </td>
                                                        <td style="text-align:right;">
                                                            <button type="button" onclick="chooseExport('<?= $r['projectId'] ?>')"
                                                                class="btn btn-w" title="Download Export Project"><i
                                                                    class="fas fa-download"></i> Export</button>
                                                            <button type="button" onclick="generateBlanko('<?= $r['projectId'] ?>')" class="btn btn-w" title="Buat QR Blanko (Massal)"><i class="fas fa-qrcode"></i> + Blanko</button>
                                                            <a href="?action=edit&table=projects&id=<?= $r['projectId'] ?>" class="btn btn-b"><i
                                                                    class="fas fa-edit"></i></a>
                                                            <button type="button" onclick="confirmDel('<?= $r['projectId'] ?>')"
                                                                class="btn btn-d"><i class="fas fa-trash"></i></button>
                                                        </td>
                                                    </tr>
                                                <?php endforeach; endif; ?>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </form>

                    <?php if ($table == 'geotags'): ?>
                        <div id="jsPagination" class="pagination"></div>
                    <?php elseif ($total_pages > 1): ?>
                        <div class="pagination">
                            <?php $qp = $_GET;
                            unset($qp['page']);
                            for ($i = 1; $i <= $total_pages; $i++): ?><a
                                    href="?<?= http_build_query(array_merge($qp, ['page' => $i])) ?>"
                                    class="<?= ($i == $page) ? 'active' : '' ?>"><?= $i ?></a><?php endfor; ?>
                        </div>
                    <?php endif; ?>

                    <form method="post" id="delForm"><input type="hidden" name="delete" value="1"><input type="hidden"
                            name="delete_id" id="delId"><input type="hidden" name="csrf_token"
                            value="<?= $_SESSION['csrf_token'] ?>"><?= $hidden_filters ?></form>

                <?php elseif ($action == 'users'):
                    $table = 'admin_users'; ?>
                    <div class="card" style="padding:0;overflow:hidden;">
                        <table>
                            <thead>
                                <tr>
                                    <th>ID</th>
                                    <th>Username</th>
                                    <th>Role</th>
                                    <th style="text-align:right;">Aksi</th>
                                </tr>
                            </thead>
                            <tbody><?php foreach ($list_data as $u): ?>
                                    <tr>
                                        <td>#<?= $u['id'] ?></td>
                                        <td><b><?= $u['username'] ?></b></td>
                                        <td><?= $u['role'] ?></td>
                                        <td style="text-align:right;"><a href="?action=edit&table=admin_users&id=<?= $u['id'] ?>"
                                                class="btn btn-b"><i class="fas fa-edit"></i></a></td>
                                    </tr><?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>

            <?php elseif ($action == 'groups'): ?>
                <?php 
                    $pub_cfg_file = __DIR__ . '/../public_group.json';
                    $pub_cfg = file_exists($pub_cfg_file) ? json_decode(file_get_contents($pub_cfg_file), true) : [];
                    $active_public_gid = $pub_cfg['groupId'] ?? 'all';
                    $pub_group_name = 'Semua Grup';
                    if ($active_public_gid !== 'all' && !empty($active_public_gid)) {
                        foreach ($project_groups as $pg_item) {
                            if ((string)$pg_item['id'] === (string)$active_public_gid) {
                                $pub_group_name = $pg_item['name'];
                                break;
                            }
                        }
                    }
                ?>
                <div class="header" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px;">
                    <div>
                        <h2 style="margin:0;">Kelola Grup Kegiatan</h2>
                        <small style="color:#555; display:inline-block; margin-top:4px;">
                            <i class="fas fa-globe" style="color:#2E7D32;"></i> Tampilan Dashboard Publik Terkunci Pada: 
                            <b style="color:#2E7D32; background:#e8f5e9; padding:2px 8px; border-radius:6px;"><?= htmlspecialchars($pub_group_name) ?></b>
                        </small>
                    </div>
                    <div style="display:flex; gap:10px; align-items:center;">
                        <?php if ($active_public_gid !== 'all' && !empty($active_public_gid)): ?>
                            <form method="post" style="display:inline;">
                                <input type="hidden" name="set_public_group" value="all">
                                <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                                <button type="submit" class="btn btn-b" style="padding:8px 12px; font-size:13px;" title="Reset agar dashboard publik menampilkan semua grup">
                                    <i class="fas fa-layer-group"></i> Set Publik: Semua Grup
                                </button>
                            </form>
                        <?php endif; ?>
                        <button type="button" class="btn btn-w" style="background:#0284C7;" onclick="openMassCreateProjectModal(0, '?action=groups')"><i class="fas fa-layer-group"></i> + Mass Create Project</button>
                        <button class="btn btn-p" onclick="document.getElementById('createGroupModal').style.display='flex'">+ Buat Grup Baru</button>
                    </div>
                </div>

                <div
                    style="display:grid; grid-template-columns:repeat(auto-fill,minmax(350px,1fr)); gap:20px; margin-top:20px;">
                    <?php if (empty($project_groups)): ?>
                        <div
                            style="grid-column:1/-1; padding:30px; text-align:center; background:#fff; border-radius:8px; color:#666;">
                            Belum ada Grup yang dibuat. Silakan buat grup baru untuk mengelompokkan Project.
                        </div>
                    <?php else: 
                        $pub_cfg_file = __DIR__ . '/../public_group.json';
                        $pub_cfg = file_exists($pub_cfg_file) ? json_decode(file_get_contents($pub_cfg_file), true) : [];
                        $active_public_gid = $pub_cfg['groupId'] ?? null;
                        foreach ($project_groups as $g): 
                            $is_public_group = ($active_public_gid !== null && (string)$active_public_gid === (string)$g['id']);
                            $g_projects = $g['projects'] ?? [];
                    ?>
                            <div class="card" style="padding:20px; <?= $is_public_group ? 'border: 2px solid #2E7D32;' : '' ?>">
                                <div
                                    style="display:flex; justify-content:space-between; align-items:flex-start; margin-bottom:15px; border-bottom:1px solid #eee; padding-bottom:10px;">
                                    <div>
                                        <h3 style="margin:0; color:#2E7D32; display:flex; align-items:center; gap:8px;">
                                            <?= htmlspecialchars($g['name']) ?>
                                            <?php if ($is_public_group): ?>
                                                <span style="font-size:11px; background:#e8f5e9; color:#2E7D32; padding:2px 8px; border-radius:12px; border:1px solid #c8e6c9;">
                                                    <i class="fas fa-globe"></i> Publik Aktif
                                                </span>
                                            <?php endif; ?>
                                        </h3>
                                        <small style="color:#888;"><?= htmlspecialchars($g['description']) ?></small>
                                    </div>
                                    <div style="display:flex; gap:5px; flex-wrap:wrap; justify-content:flex-end;">
                                        <form method="post" style="display:inline;">
                                            <input type="hidden" name="set_public_group" value="<?= $g['id'] ?>">
                                            <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                                            <button type="submit" class="btn <?= $is_public_group ? 'btn-p' : 'btn-b' ?>" style="padding:5px 10px;" title="Tampilkan grup ini di Dashboard Publik">
                                                <i class="fas fa-globe"></i> <?= $is_public_group ? 'Publik' : 'Set Publik' ?>
                                            </button>
                                        </form>
                                        <button type="button" class="btn btn-w" style="padding:5px 10px; background:#0284C7;"
                                            onclick="openMassCreateProjectModal(<?= (int)$g['id'] ?>, '?action=groups')"
                                            title="Mass Create Project ke Grup Ini"><i class="fas fa-plus-square"></i> + Mass Project</button>
                                        <?php $g_pids = array_column($g_projects, 'projectId'); ?>
                                        <button type="button" class="btn btn-w" style="padding:5px 10px;"
                                            onclick="generateBlankoByGroup(<?= (int)$g['id'] ?>, '<?= htmlspecialchars(addslashes($g['name'])) ?>', <?= !empty($g_pids) ? (int)$g_pids[0] : 0 ?>)"
                                            title="Generate & Cetak QR 4×4 cm untuk Grup Ini"><i class="fas fa-qrcode"></i> + QR 4×4</button>
                                        <button type="button" class="btn btn-b" style="padding:5px 10px;"
                                            onclick="openEditGroupModal(<?= $g['id'] ?>, '<?= htmlspecialchars(addslashes($g['name'])) ?>', '<?= htmlspecialchars(addslashes($g['description'] ?? '')) ?>', <?= htmlspecialchars(json_encode($g_pids)) ?>)"
                                            title="Edit Grup"><i class="fas fa-edit"></i></button>
                                        <form method="post"
                                            onsubmit="return confirm('Hapus grup ini? Project di dalamnya TIDAK akan terhapus.');">
                                            <input type="hidden" name="delete_group" value="<?= $g['id'] ?>">
                                            <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                                            <button class="btn btn-d" style="padding:5px 10px;" title="Hapus Grup"><i
                                                    class="fas fa-trash"></i></button>
                                        </form>
                                    </div>
                                </div>

                                <b style="font-size:13px; color:#555;">Project Terdaftar:</b>
                                <ul
                                    style="list-style:none; padding-left:15px; margin:0 0 10px 0; max-height:200px; overflow-y:auto; border:1px solid #eee; border-radius:4px; padding:10px; color:#444;">
                                    <?php if (empty($g['projects'])): ?>
                                        <li style="color:#999; list-style:none; margin-left:-20px;">Belum ada project di grup ini.</li>
                                    <?php else:
                                        foreach ($g['projects'] as $p): ?>
                                            <li style="margin-bottom:5px;">
                                                <form method="post" style="display:inline;"
                                                    onsubmit="return confirm('Keluarkan project ini dari grup?')">
                                                    <input type="hidden" name="remove_project_group" value="<?= $p['projectId'] ?>">
                                                    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                                                    <b>#<?= $p['projectId'] ?></b> - <?= htmlspecialchars($p['activityName']) ?>
                                                    <button type="submit" style="background:none; border:none; color:#d32f2f; cursor:pointer;"
                                                        title="Keluarkan dari grup"><i class="fas fa-times-circle"></i></button>
                                                </form>
                                            </li>
                                        <?php endforeach; endif; ?>
                                </ul>

                                <?php if (empty($unassigned_projects)): ?>
                                    <div
                                        style="margin-top:15px; padding:10px; background:#fbe9e7; color:#c62828; border-radius:4px; font-size:13px;">
                                        Semua project sudah masuk grup / tidak ada project tersisa.
                                    </div>
                                <?php else: ?>
                                    <form method="post" style="margin-top:15px;">
                                        <input type="hidden" name="add_project_group" value="<?= $g['id'] ?>">
                                        <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">

                                        <div
                                            style="max-height:150px; overflow-y:auto; border:1px solid #ddd; padding:10px; border-radius:4px; font-size:13px; margin-bottom:8px; background:#f9f9f9;">
                                            <div
                                                style="font-weight:bold; margin-bottom:8px; padding-bottom:5px; border-bottom:1px solid #ccc; position:sticky; top:-10px; background:#f9f9f9;">
                                                Pilih Project untuk ditambahkan:</div>
                                            <?php foreach ($unassigned_projects as $up): ?>
                                                <label style="display:block; margin-bottom:6px; cursor:pointer;">
                                                    <input type="checkbox" name="projectIds[]" value="<?= $up['projectId'] ?>">
                                                    <b>#<?= $up['projectId'] ?></b> - <?= htmlspecialchars($up['activityName']) ?>
                                                </label>
                                            <?php endforeach; ?>
                                        </div>

                                        <button class="btn btn-b" style="width:100%; padding:8px;"><i class="fas fa-plus"></i> Tambahkan
                                            Terpilih</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; endif; ?>
                </div>

                <!-- Modal Buat Grup -->
                <div id="createGroupModal"
                    style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.55); z-index:9999; justify-content:center; align-items:center; padding:16px;">
                    <div class="card" style="width:100%; max-width:460px; padding:0; border-radius:14px; overflow:hidden; margin:0;">
                        <div style="background:#f8fafc; border-bottom:1px solid #e2e8f0; padding:16px 20px; display:flex; justify-content:space-between; align-items:center;">
                            <h3 style="margin:0; font-size:16px; color:#0f172a;"><i class="fas fa-layer-group" style="color:#2E7D32;"></i> Buat Grup Baru</h3>
                            <button type="button" onclick="document.getElementById('createGroupModal').style.display='none'" style="background:none; border:none; font-size:18px; color:#64748b; cursor:pointer;">&times;</button>
                        </div>
                        <form method="post" style="padding:20px;">
                            <input type="hidden" name="create_group" value="1">
                            <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                            <div style="margin-bottom:14px;">
                                <label style="display:block; font-weight:600; font-size:13px; margin-bottom:6px;">Nama Grup / Kegiatan</label>
                                <input type="text" name="name" required style="width:100%; box-sizing:border-box;" placeholder="Misal: Penanaman Jabar">
                            </div>
                            <div style="margin-bottom:16px;">
                                <label style="display:block; font-weight:600; font-size:13px; margin-bottom:6px;">Deskripsi Singkat (Opsional)</label>
                                <input type="text" name="description" style="width:100%; box-sizing:border-box;">
                            </div>
                            <?php if (empty($unassigned_projects)): ?>
                                <div style="margin-bottom:18px; padding:10px 12px; background:#fef3c7; color:#92400e; border-radius:8px; font-size:13px;">
                                    Semua project sudah memiliki grup. Anda bisa membuat grup kosong terlebih dahulu.
                                </div>
                            <?php else: ?>
                                <div style="margin-bottom:18px;">
                                    <label style="display:block; font-weight:600; font-size:13px; margin-bottom:6px;">Pilih Project untuk dimasukkan ke Grup ini:</label>
                                    <div style="max-height:160px; overflow-y:auto; border:1px solid #cbd5e1; padding:10px; border-radius:8px; font-size:13px; background:#f8fafc;">
                                        <?php foreach ($unassigned_projects as $up): ?>
                                            <label style="display:flex; align-items:center; gap:8px; margin-bottom:6px; cursor:pointer;">
                                                <input type="checkbox" name="projectIds[]" value="<?= $up['projectId'] ?>">
                                                <span><b>#<?= $up['projectId'] ?></b> - <?= htmlspecialchars($up['activityName']) ?></span>
                                            </label>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            <?php endif; ?>
                            <div style="display:flex; justify-content:flex-end; gap:8px; padding-top:12px; border-top:1px solid #e2e8f0;">
                                <button type="button" class="btn btn-d" onclick="document.getElementById('createGroupModal').style.display='none'">Batal</button>
                                <button type="submit" class="btn btn-p"><i class="fas fa-save"></i> Simpan Grup</button>
                            </div>
                        </form>
                    </div>
                </div>

                <!-- Modal Edit Grup -->
                <div id="editGroupModal"
                    style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.55); z-index:9999; justify-content:center; align-items:center; padding:16px;">
                    <div class="card" style="width:100%; max-width:460px; padding:0; border-radius:14px; overflow:hidden; margin:0;">
                        <div style="background:#f8fafc; border-bottom:1px solid #e2e8f0; padding:16px 20px; display:flex; justify-content:space-between; align-items:center;">
                            <h3 style="margin:0; font-size:16px; color:#0f172a;"><i class="fas fa-edit" style="color:#0284C7;"></i> Edit Grup</h3>
                            <button type="button" onclick="document.getElementById('editGroupModal').style.display='none'" style="background:none; border:none; font-size:18px; color:#64748b; cursor:pointer;">&times;</button>
                        </div>
                        <form method="post" style="padding:20px;">
                            <input type="hidden" name="edit_group" id="editGroupId" value="">
                            <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                            <input type="hidden" name="update_projects" value="1">
                            <div style="margin-bottom:14px;">
                                <label style="display:block; font-weight:600; font-size:13px; margin-bottom:6px;">Nama Grup / Kegiatan</label>
                                <input type="text" name="name" id="editGroupName" required style="width:100%; box-sizing:border-box;">
                            </div>
                            <div style="margin-bottom:16px;">
                                <label style="display:block; font-weight:600; font-size:13px; margin-bottom:6px;">Deskripsi Singkat (Opsional)</label>
                                <input type="text" name="description" id="editGroupDesc" style="width:100%; box-sizing:border-box;">
                            </div>

                            <?php if (empty($unassigned_projects)): ?>
                                <div style="margin-bottom:18px; padding:10px 12px; background:#fef3c7; color:#92400e; border-radius:8px; font-size:13px;">
                                    Semua project sudah memiliki grup.
                                </div>
                            <?php else: ?>
                                <div style="margin-bottom:18px;">
                                    <label style="display:block; font-weight:600; font-size:13px; margin-bottom:6px;">Tambahkan Project ke Grup ini:</label>
                                    <div style="max-height:160px; overflow-y:auto; border:1px solid #cbd5e1; padding:10px; border-radius:8px; font-size:13px; background:#f8fafc;">
                                        <?php foreach ($unassigned_projects as $up): ?>
                                            <label style="display:flex; align-items:center; gap:8px; margin-bottom:6px; cursor:pointer;">
                                                <input type="checkbox" name="projectIds[]" value="<?= $up['projectId'] ?>"
                                                    id="edit_cb_<?= $up['projectId'] ?>" class="edit-group-checkbox">
                                                <span><b>#<?= $up['projectId'] ?></b> - <?= htmlspecialchars($up['activityName']) ?></span>
                                            </label>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            <?php endif; ?>

                            <div style="display:flex; justify-content:flex-end; gap:8px; padding-top:12px; border-top:1px solid #e2e8f0;">
                                <button type="button" class="btn btn-d" onclick="document.getElementById('editGroupModal').style.display='none'">Batal</button>
                                <button type="submit" class="btn btn-p"><i class="fas fa-save"></i> Update Grup</button>
                            </div>
                        </form>
                    </div>
                </div>

                <script>
                    function openEditGroupModal(id, name, desc, projectIds = []) {
                        document.getElementById('editGroupId').value = id;
                        document.getElementById('editGroupName').value = name;
                        document.getElementById('editGroupDesc').value = desc;

                        document.querySelectorAll('.edit-group-checkbox').forEach(cb => cb.checked = false);
                        if (projectIds && projectIds.length > 0) {
                            projectIds.forEach(pid => {
                                let cb = document.getElementById('edit_cb_' + pid);
                                if (cb) cb.checked = true;
                            });
                        }

                        document.getElementById('editGroupModal').style.display = 'flex';
                    }
                </script>

            <?php elseif ($action === 'gallery'): ?>
                <div class="header">
                    <h2>Galeri Foto
                        <?= !empty($_GET['groupId']) && $_GET['groupId'] != 'all' ? '<span style="color:#2E7D32;">- Grup Terpilih</span>' : '' ?>
                    </h2>
                </div>
                <form class="filter-bar">
                    <input type="hidden" name="action" value="gallery">
                    <select name="groupId" style="max-width:200px;" onchange="this.form.submit()">
                        <option value="all">Semua Grup</option>
                        <?php foreach ($project_groups as $p): ?>
                            <option value="<?= $p['id'] ?>" <?= ($_GET['groupId'] ?? '') == $p['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($p['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <input type="text" name="search" placeholder="Cari Jenis atau Lokasi..."
                        value="<?= htmlspecialchars($_GET['search'] ?? '') ?>" style="flex:1;">
                    <button class="btn btn-p">Cari</button>
                </form>
                <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:15px;">
                    <?php if (!empty($list_data)):
                        foreach ($list_data as $r):
                            $i = get_photo_url($r['photoPath'] ?? '', $photo_base_url);
                            if (!$i)
                                continue; ?>
                            <div class="card" style="padding:0;overflow:hidden;cursor:pointer;"
                                onclick='viewDetail(<?= json_encode($r) ?>)'>
                                <img src="<?= $i ?>" loading="lazy" style="width:100%;height:150px;object-fit:cover;background:#eee;">
                                <div style="padding:10px;"><b
                                        style="font-size:14px;"><?= $r['itemType'] ?></b><br><small><?= $r['locationName'] ?></small>
                                </div>
                            </div>
                        <?php endforeach; endif; ?>
                </div>

            <?php elseif ($action === 'edit' || $action === 'create'):
                $is_edit = ($action == 'edit');
                $d = $is_edit ? $pdo->query("SELECT * FROM `$table` WHERE `$pk`='{$_GET['id']}'")->fetch() : [];
                ?>
                <div class="header">
                    <h2><?= $is_edit ? 'Edit' : 'Tambah' ?> Data</h2>
                </div>
                <div class="card" style="max-width:800px;margin:0 auto;">
                    <form method="post">
                        <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">

                        <?= $hidden_filters ?>

                        <?php if ($table == 'geotags'): ?>
                            <input type="hidden" name="id" value="<?= $d['id'] ?? '' ?>">

                            <div style="margin-bottom:15px;">
                                <label style="font-weight:bold; color:#2E7D32;">Titik Koordinat</label>
                                <div id="mapPicker"
                                    style="height:300px; width:100%; border:1px solid #ccc; border-radius:8px; margin-top:5px;">
                                </div>
                                <small style="color:#666;">*Lokasi titik koordinat tidak dapat diubah (Read-only).</small>
                            </div>

                            <div style="display:grid;grid-template-columns:1fr 1fr;gap:15px;margin-bottom:15px;">
                                <div><label>Latitude</label><input type="text" name="latitude" id="inputLat"
                                        value="<?= $d['latitude'] ?? '' ?>" style="width:100%;background:#f5f5f5;" required
                                        readonly>
                                </div>
                                <div><label>Longitude</label><input type="text" name="longitude" id="inputLng"
                                        value="<?= $d['longitude'] ?? '' ?>" style="width:100%;background:#f5f5f5;" required
                                        readonly>
                                </div>
                            </div>

                            <div style="margin-bottom:15px;"><label>Project ID</label><input type="number" name="projectId"
                                    value="<?= $d['projectId'] ?? '' ?>" style="width:100%;"></div>

                            <div style="margin-bottom:15px;"><label>Tipe Item</label><select name="itemType" style="width:100%;"><?php foreach ($tree_types as $t) {
                                $sel = ($d['itemType'] ?? '') == $t ? 'selected' : '';
                                echo "<option value='$t' $sel>$t</option>";
                            } ?></select>
                            </div>
                            <div style="margin-bottom:15px;"><label>Lokasi</label><select name="locationName" style="width:100%;"><?php foreach ($locations_list as $l) {
                                $sel = ($d['locationName'] ?? '') == $l ? 'selected' : '';
                                echo "<option value='$l' $sel>$l</option>";
                            } ?></select>
                            </div>
                            <div style="margin-bottom:15px;"><label>Kondisi</label><select name="condition" style="width:100%;">
                                    <option value="Hidup" <?= ($d['condition'] ?? '') == 'Hidup' ? 'selected' : '' ?>>Hidup</option>
                                    <option value="Mati" <?= ($d['condition'] ?? '') == 'Mati' ? 'selected' : '' ?>>Mati</option>
                                    <option value="Merana" <?= ($d['condition'] ?? '') == 'Merana' ? 'selected' : '' ?>>Merana</option>
                                </select></div>
                            <div style="margin-bottom:15px;"><label>Detail</label><input type="text" name="details"
                                    value="<?= $d['details'] ?? '' ?>" style="width:100%;"></div>
                            <div style="margin-bottom:15px;"><label>Synced?</label><select name="isSynced" style="width:100%;">
                                    <option value="1" <?= ($d['isSynced'] ?? 0) == 1 ? 'selected' : '' ?>>Ya</option>
                                    <option value="0" <?= ($d['isSynced'] ?? 0) == 0 ? 'selected' : '' ?>>Tidak</option>
                                </select></div>

                            <script>
                                document.addEventListener("DOMContentLoaded", function () {
                                    var lat = parseFloat(document.getElementById('inputLat').value) || -6.9; // Default Jabar
                                    var lng = parseFloat(document.getElementById('inputLng').value) || 107.6;

                                    var mapP = L.map('mapPicker').setView([lat, lng], 15);

                                    var streetsP = L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { attribution: '&copy; OpenStreetMap' }).addTo(mapP);
                                    var satP = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', { attribution: '&copy; Esri' });

                                    var baseMapsP = { "Peta Jalan": streetsP, "Satelit": satP };
                                    var overlayMapsP = {};

                                    <?php if (file_exists($kml_file_path)): ?>
                                        var kmlLayerP = omnivore.kml('<?= $kml_url_path ?>?t=<?= time() ?>').on('ready', function () {
                                            this.addTo(mapP); 
                                                                                                                                                                                                                                <?php if (!$is_edit): ?> mapP.fitBounds(this.getBounds()); <?php endif; ?>
                                        });
                                        overlayMapsP["Batas Area (KML)"] = kmlLayerP;
                                    <?php endif; ?>

                                    L.control.layers(baseMapsP, overlayMapsP).addTo(mapP);
                                    var markerP = L.marker([lat, lng]).addTo(mapP);

                                    setTimeout(function () { mapP.invalidateSize(); }, 500);
                                });
                            </script>

                        <?php elseif ($table == 'admin_users'): ?>
                            <input type="text" name="username" value="<?= $d['username'] ?? '' ?>" required
                                style="width:100%;margin-bottom:15px;" placeholder="Username">
                            <input type="password" name="password" style="width:100%;margin-bottom:15px;"
                                placeholder="Password Baru (Kosongkan jika tetap)">
                            <select name="role" style="width:100%;">
                                <option value="Admin" <?= ($d['role'] ?? '') == 'Admin' ? 'selected' : '' ?>>Admin</option>
                                <option value="Viewer" <?= ($d['role'] ?? '') == 'Viewer' ? 'selected' : '' ?>>Viewer</option>
                            </select>
                        <?php else: /* Projects */ ?>
                            <?php if ($action == 'create'): ?>
                            <div style="background:#EFF6FF; border:1px solid #BFDBFE; border-radius:10px; padding:12px 15px; margin-bottom:18px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
                                <div style="font-size:13px; color:#1E40AF;">
                                    <i class="fas fa-layer-group"></i> <b>Ingin membuat banyak Project sekaligus?</b> Gunakan fitur Mass Create Project (Tabel Multi-Baris / Auto-Isi Semua Lokasi SANTI / Generator / Paste Excel).
                                </div>
                                <button type="button" class="btn btn-b" onclick="openMassCreateProjectModal('<?= htmlspecialchars($global_group_filter ?: '') ?>')" style="padding:7px 14px; font-size:12.5px;">
                                    <i class="fas fa-layer-group"></i> Buka Mass Create Project
                                </button>
                            </div>
                            <?php endif; ?>
                            <?php
                            $projCreateNextPid = 101;
                            $projCreateDefaultGid = '';
                            if ($action == 'create') {
                                try {
                                    $maxPidSingle = (int)$pdo->query("SELECT COALESCE(MAX(projectId), 100) FROM projects")->fetchColumn();
                                    $projCreateNextPid = max(101, $maxPidSingle + 1);
                                } catch (Exception $e) {}
                                $pubCfgFileC = __DIR__ . '/../public_group.json';
                                if (file_exists($pubCfgFileC)) {
                                    $pubCfgC = json_decode(file_get_contents($pubCfgFileC), true);
                                    if (!empty($pubCfgC['groupId']) && $pubCfgC['groupId'] !== 'all') {
                                        $projCreateDefaultGid = (string)$pubCfgC['groupId'];
                                    }
                                }
                            }
                            $selectedFormGid = $d['groupId'] ?? $projCreateDefaultGid;
                            ?>
                            <div style="margin-bottom:15px;">
                                <label>Grup Kegiatan (Group Project)</label>
                                <select name="groupId" id="projGroupSelect" style="width:100%;" onchange="filterProjectLocOptions(this.value)">
                                    <option value="">-- Tidak ada grup (Unassigned) --</option>
                                    <?php
                                    $groups_sel = $pdo->query("SELECT id, name FROM project_groups ORDER BY name ASC")->fetchAll();
                                    foreach ($groups_sel as $gs) {
                                        $sel = ((string)$selectedFormGid === (string)$gs['id']) ? 'selected' : '';
                                        echo "<option value='{$gs['id']}' $sel>{$gs['name']}</option>";
                                    }
                                    ?>
                                </select>
                            </div>

                            <div style="margin-bottom:15px;">
                                <label>ID Project</label>
                                <input type="number" name="projectId" value="<?= ($action == 'create') ? $projCreateNextPid : ($d['projectId'] ?? '') ?>" required <?= ($action == 'edit') ? 'readonly style="width:100%; background:#f1f5f9;"' : 'style="width:100%;"' ?>
                                    placeholder="ID Project (mis. <?= $projCreateNextPid ?>)">
                                <?php if ($action == 'create'): ?>
                                    <small style="color:#0284C7; font-size:11.5px;">* Otomatis disarankan ID aman berikutnya (#<?= $projCreateNextPid ?>). Jika ID sudah terpakai, sistem otomatis memakai ID kosong berikutnya.</small>
                                <?php endif; ?>
                            </div>

                            <div style="margin-bottom:15px;">
                                <label>Nama Kegiatan</label>
                                <input type="text" name="activityName" value="<?= $d['activityName'] ?? '' ?>" required
                                    style="width:100%;" placeholder="Nama Kegiatan">
                            </div>

                            <?php
                            $locByGroupMap = [0 => $locations_list];
                            try {
                                $stAllLoc = $pdo->query("SELECT groupId, name FROM santi_metadata WHERE type = 'locations' ORDER BY id ASC");
                                while ($lr = $stAllLoc->fetch(PDO::FETCH_ASSOC)) {
                                    $gidKey = (int)$lr['groupId'];
                                    if (!isset($locByGroupMap[$gidKey])) $locByGroupMap[$gidKey] = [];
                                    $locByGroupMap[$gidKey][] = $lr['name'];
                                }
                            } catch (Exception $e) {}
                            ?>
                            <div style="margin-bottom:15px;">
                                <label>Lokasi Penanaman (Terkunci untuk Project ID Ini)</label>
                                <input type="text" name="locationName" id="projLocInput" list="projLocDatalist" value="<?= htmlspecialchars($d['locationName'] ?? '') ?>" required
                                    style="width:100%;" placeholder="Pilih atau ketik Lokasi Penanaman">
                                <datalist id="projLocDatalist">
                                    <?php foreach ($locations_list as $lOpt): ?>
                                        <option value="<?= htmlspecialchars($lOpt) ?>"></option>
                                    <?php endforeach; ?>
                                </datalist>
                                <small style="color:#2E7D32; font-size:11.5px;">* Lokasi ini otomatis mengunci lokasi penanaman di aplikasi petugas yang memakai Project ID ini.</small>
                            </div>
                            <script>
                                var locByGroupMap = <?= json_encode($locByGroupMap) ?>;
                                function filterProjectLocOptions(gid) {
                                    var dl = document.getElementById('projLocDatalist');
                                    if (!dl) return;
                                    var list = (gid && locByGroupMap[gid] && locByGroupMap[gid].length) ? locByGroupMap[gid] : (locByGroupMap[0] || []);
                                    dl.innerHTML = list.map(function(item) {
                                        var div = document.createElement('div');
                                        div.textContent = item;
                                        return '<option value="' + div.innerHTML.replace(/"/g, '&quot;') + '"></option>';
                                    }).join('');
                                }
                                document.addEventListener('DOMContentLoaded', function() {
                                    var sel = document.getElementById('projGroupSelect');
                                    if (sel && sel.value) filterProjectLocOptions(sel.value);
                                });
                            </script>

                            <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px; margin-bottom:15px;">
                                <div>
                                    <label>Luas Areal PE (Ha) — Header Tally Sheet</label>
                                    <input type="text" name="areaHa" value="<?= htmlspecialchars($d['areaHa'] ?? '') ?>"
                                        style="width:100%; box-sizing:border-box;" placeholder="Misal: 25,5 Ha">
                                </div>
                                <div>
                                    <label>Desa / Kecamatan — Header Tally Sheet</label>
                                    <input type="text" name="desaKecamatan" value="<?= htmlspecialchars($d['desaKecamatan'] ?? '') ?>"
                                        style="width:100%; box-sizing:border-box;" placeholder="Misal: Cibeureum / Cilimus">
                                </div>
                            </div>

                            <div style="margin-bottom:15px;">
                                <label>Nama Petugas (Otomatis Mengisi Data Pohon Project Ini)</label>
                                <input type="text" name="officers" value="<?= $d['officers'] ?? '' ?>" required
                                    style="width:100%;" placeholder="Nama Petugas">
                            </div>

                            <div style="margin-bottom:15px;">
                                <label>Status</label>
                                <select name="status" style="width:100%;">
                                    <option value="Active" <?= ($d['status'] ?? '') == 'Active' ? 'selected' : '' ?>>Active</option>
                                    <option value="Completed" <?= ($d['status'] ?? '') == 'Completed' ? 'selected' : '' ?>>Completed
                                    </option>
                                </select>
                            </div>
                        <?php endif; ?>

                        <button name="<?= $is_edit ? 'update' : 'create' ?>" class="btn btn-p" style="margin-top:20px;">Simpan
                            Data</button>
                    </form>
                </div>
            <?php endif; ?>
        </main>


        <script>
            /**
             * ==========================================
             * BAGIAN 1: FUNGSI GLOBAL & HELPER
             * ==========================================
             */

            function toggle(s) {
                var c = document.querySelectorAll('input[name="selected_ids[]"]');
                for (var i = 0; i < c.length; i++) c[i].checked = s.checked;
            }

            function showModal(s) {
                document.getElementById('imgModal').style.display = "flex";
                document.getElementById('modalImg').src = s;
            }

            function switchTable(id) {
                document.querySelectorAll('.monitor-table').forEach(el => el.style.display = 'none');
                if (document.getElementById(id)) document.getElementById(id).style.display = 'block';
            }

            // ---------------------------------------------------------
            // LOGIKA EXPORT (DIPINDAH KE DATA PROJECTS)
            // ---------------------------------------------------------
            function getScopeKey(projectId) {
                if (projectId !== 'all') return 'p' + projectId;
                const form = document.getElementById('filterForm');
                if (!form) return 'all';
                const fd = new FormData(form);
                let active = [];
                ['search','condition','groupId','locationName','itemType','has_photo','start_date','end_date','is_duplicate'].forEach(k => {
                    let v = fd.get(k);
                    if (v && v !== 'all') active.push(k);
                });
                if (active.length === 0) return 'all';
                if (active.includes('projectId')) {
                    let others = active.filter(k => k !== 'projectId' && k !== 'groupId');
                    return others.length ? null : 'p' + fd.get('projectId');
                }
                if (active.length === 1 && active[0] === 'groupId') return 'g' + fd.get('groupId');
                return null;
            }
            function getTypeKey(type) {
                if (type.startsWith('download_zip')) return 'zip';
                return type.toLowerCase().replace(/[^a-z0-9_]/g, '') || 'csv';
            }

            async function checkCheckpointPrompt(type, projectId) {
                let scope = getScopeKey(projectId);
                let typeKey = getTypeKey(type);
                if (!scope) return null; // Tidak support checkpoint untuk filter kompleks ini
                let lastId = localStorage.getItem('checkpoint_' + scope + '_' + typeKey);
                if (lastId) {
                    const res = await Swal.fire({
                        title: 'Lanjutkan Download?',
                        html: `Anda sebelumnya sudah mendownload data (sampai ID: <b>${lastId}</b>).<br><br>Pilih <b>Lanjutkan</b> untuk mendownload data baru saja, atau <b>Ulangi</b> untuk mendownload dari awal.`,
                        icon: 'info',
                        showDenyButton: true,
                        showCancelButton: true,
                        confirmButtonText: 'Lanjutkan',
                        denyButtonText: 'Ulangi dari Awal',
                        cancelButtonText: 'Batal'
                    });
                    if (res.isConfirmed) {
                        return lastId; // since_id
                    } else if (res.isDenied) {
                        localStorage.removeItem('checkpoint_' + scope + '_' + typeKey);
                        return null;
                    } else {
                        return 'CANCEL';
                    }
                }
                return null;
            }

            // ---------------------------------------------------------
            // LOGIKA DOWNLOAD SEMUA DATA (GLOBAL EXPORT)
            // ---------------------------------------------------------
            async function chooseExportAll() {
                const typeChoice = await Swal.fire({
                    title: `Export SELURUH Data Geotag`,
                    text: 'Ini akan mengunduh semua data di database tanpa filter. Pilih format:',
                    input: 'select',
                    inputOptions: {
                        'csv': 'CSV (Data Tabel Excel)',
                        'download_zip': 'ZIP (Kumpulan Foto - Stabil/JSZip)',
                        'download_zip_fflate': 'ZIP (Cepat In-Memory/fflate)',
                        'download_zip_stream': 'ZIP (Tercepat Streaming/Disk)',
                        'kml': 'KML (Peta Google Earth)',
                        'geojson': 'GeoJSON (Peta GIS Modern)',
                        'pdf': 'PDF (Laporan dengan Foto)'
                    },
                    inputPlaceholder: '-- Pilih Format --',
                    showCancelButton: true,
                    confirmButtonText: 'Lanjut <i class="fas fa-arrow-right"></i>',
                    cancelButtonText: 'Batal'
                });

                if (typeChoice.isConfirmed && typeChoice.value) {
                    const type = typeChoice.value;
                    triggerDownloadAll(type);
                }
            }

            async function triggerDownloadAll(type) {
                let titleType = type.startsWith('download_zip') ? 'ZIP' : (type === 'csv' ? 'CSV' : (type === 'pdf' ? 'PDF' : (type === 'geojson' ? 'GeoJSON' : 'KML')));

                const choice = await Swal.fire({
                    title: `Metode Download ALL ${titleType}`,
                    icon: 'warning',
                    html: `
            <div style="text-align:left; font-size:14px; line-height:1.5;">
                <p><b>PERHATIAN:</b> Anda akan mengunduh seluruh data base.</p>
                <p><b>1. Server Side</b><br>
                Proses background. (Tidak tersedia untuk PDF & ZIP karena butuh injeksi EXIF).</p>
                <p><b>2. Client Side (Laptop)</b><br>
                Browser yang memproses. Bisa lag jika data >10.000. <b>(Satu-satunya opsi untuk menjaga Metadata EXIF GPS pada ZIP)</b>.</p>
            </div>
        `,
                    showDenyButton: true,
                    showCancelButton: true,
                    confirmButtonText: (type === 'pdf' || type === 'shp' || type === 'geojson' || type.startsWith('download_zip')) ? 'Tidak Tersedia' : '<i class="fas fa-server"></i> Server Side',
                    confirmButtonColor: (type === 'pdf' || type === 'shp' || type === 'geojson' || type.startsWith('download_zip')) ? '#ccc' : '#2E7D32',
                    denyButtonText: '<i class="fas fa-laptop"></i> Client Side',
                    denyButtonColor: '#1976d2',
                    cancelButtonText: 'Batal',
                    didOpen: () => {
                        if (type === 'pdf' || type === 'shp' || type === 'geojson' || type.startsWith('download_zip')) {
                            Swal.getConfirmButton().disabled = true;
                            Swal.getConfirmButton().style.cursor = 'not-allowed';
                        }
                    }
                });

                let since_id = await checkCheckpointPrompt(type, 'all');
                if (since_id === 'CANCEL') return;

                // Trik Cerdas: Kita gunakan fungsi bawaan tapi lempar parameter 'all'
                if (choice.isConfirmed && type !== 'pdf' && type !== 'shp' && type !== 'geojson' && !type.startsWith('download_zip')) {
                    processServerExport(type, 'all', since_id);
                } else if (choice.isDenied) {
                    processClientExport(type, 'all', since_id);
                }
            }
            async function chooseExport(projectId) {
                const typeChoice = await Swal.fire({
                    title: `Export Project #${projectId}`,
                    text: 'Pilih format file export:',
                    input: 'select',
                    inputOptions: {
                        'csv': 'CSV (Data Tabel Excel)',
                        'download_zip': 'ZIP (Kumpulan Foto - Stabil/JSZip)',
                        'download_zip_fflate': 'ZIP (Cepat In-Memory/fflate)',
                        'download_zip_stream': 'ZIP (Tercepat Streaming/Disk)',
                        'kml': 'KML (Peta Google Earth)',
                        'geojson': 'GeoJSON (Peta GIS Modern)',
                        'pdf': 'PDF (Laporan dengan Foto)'
                    },
                    inputPlaceholder: '-- Pilih Format --',
                    showCancelButton: true,
                    confirmButtonText: 'Lanjut <i class="fas fa-arrow-right"></i>',
                    cancelButtonText: 'Batal'
                });

                if (typeChoice.isConfirmed && typeChoice.value) {
                    const type = typeChoice.value;
                    triggerDownload(type, projectId);
                }
            }

            async function triggerDownload(type, projectId) {
                let titleType = type.startsWith('download_zip') ? 'ZIP' : (type === 'csv' ? 'CSV' : (type === 'pdf' ? 'PDF' : (type === 'geojson' ? 'GeoJSON' : 'KML')));

                const choice = await Swal.fire({
                    title: `Metode Download ${titleType}`,
                    icon: 'question',
                    html: `
            <div style="text-align:left; font-size:14px; line-height:1.5;">
                <p><b>1. Server Side</b><br>
                Proses cepat & ringan. (Tidak tersedia untuk PDF & ZIP karena butuh injeksi EXIF).</p>
                <p><b>2. Client Side (Laptop)</b><br>
                Proses di Browser (Ada progress bar). Wajib untuk menjaga Metadata EXIF GPS pada file ZIP.</p>
            </div>
        `,
                    showDenyButton: true,
                    showCancelButton: true,
                    confirmButtonText: (type === 'pdf' || type === 'geojson' || type.startsWith('download_zip')) ? 'Tidak Tersedia' : '<i class="fas fa-server"></i> Server Side',
                    confirmButtonColor: (type === 'pdf' || type === 'geojson' || type.startsWith('download_zip')) ? '#ccc' : '#2E7D32',
                    denyButtonText: '<i class="fas fa-laptop"></i> Client Side',
                    denyButtonColor: '#1976d2',
                    cancelButtonText: 'Batal',
                    didOpen: () => {
                        if (type === 'pdf' || type === 'geojson' || type.startsWith('download_zip')) {
                            Swal.getConfirmButton().disabled = true;
                            Swal.getConfirmButton().style.cursor = 'not-allowed';
                        }
                    }
                });

                let since_id = await checkCheckpointPrompt(type, projectId);
                if (since_id === 'CANCEL') return;

                if (choice.isConfirmed && type !== 'pdf' && type !== 'geojson' && !type.startsWith('download_zip')) {
                    processServerExport(type, projectId, since_id);
                } else if (choice.isDenied) {
                    processClientExport(type, projectId, since_id);
                }
            }

            // ---------------------------------------------------------
            // Opsi 1: Server Side 
            // ---------------------------------------------------------
            function processServerExport(type, projectId, since_id = null) {
                const params = new URLSearchParams();

                // Ambil semua filter aktif dari form (jika ada dan sedang export global)
                const form = document.getElementById('filterForm');
                if (form && projectId === 'all') {
                    const formData = new FormData(form);
                    for (let [k, v] of formData.entries()) {
                        params.set(k, v);
                    }
                }

                params.set('projectId', projectId);
                params.set('action', 'export_full');
                params.set('type', type);
                if (since_id) params.set('since_id', since_id);

                const downloadUrl = 'actions.php?' + params.toString();

                Swal.fire({
                    title: 'Mengunduh Data...',
                    html: `
            <div style="margin-bottom: 15px; font-size: 14px; color: #555;">Menyiapkan file Project #${projectId} via <b>SERVER</b></div>
            <div style="background:#e0e0e0; border-radius:10px; overflow:hidden; height:24px; width:100%; border: 1px solid #ccc; position: relative;">
                <div id="dl-progress" style="background: linear-gradient(90deg, #4caf50, #2E7D32); width: 0%; height: 100%; transition: width 0.2s ease;"></div>
                <div id="dl-text" style="position: absolute; top: 0; left: 0; width: 100%; text-align: center; color: white; font-weight: bold; font-size: 13px; line-height: 24px; text-shadow: 1px 1px 2px rgba(0,0,0,0.6);">Menghubungkan...</div>
            </div>
        `,
                    allowOutsideClick: false,
                    showConfirmButton: false
                });

                const xhr = new XMLHttpRequest();
                xhr.open('GET', downloadUrl, true);
                xhr.responseType = 'blob';

                xhr.onprogress = function (e) {
                    const bar = document.getElementById('dl-progress');
                    const txt = document.getElementById('dl-text');

                    if (e.lengthComputable) {
                        const percentComplete = Math.round((e.loaded / e.total) * 100);
                        if (bar) bar.style.width = percentComplete + '%';
                        if (txt) txt.innerHTML = percentComplete + '%';
                    } else {
                        const mbLoaded = (e.loaded / (1024 * 1024)).toFixed(2);
                        if (bar) { bar.style.width = '100%'; bar.style.backgroundImage = 'repeating-linear-gradient(45deg, #2E7D32, #2E7D32 10px, #4caf50 10px, #4caf50 20px)'; }
                        if (txt) txt.innerHTML = mbLoaded + ' MB terunduh...';
                    }
                };

                xhr.onload = function () {
                    if (this.status === 200) {
                        const contentType = xhr.getResponseHeader('Content-Type');
                        if (contentType && contentType.includes('text/html')) {
                            Swal.fire('Data Kosong / Error', 'Tidak ada foto/data yang valid untuk diexport pada Project ini menggunakan server.', 'error');
                            return;
                        }

                        const bar = document.getElementById('dl-progress');
                        const txt = document.getElementById('dl-text');
                        if (bar) { bar.style.width = '100%'; bar.style.backgroundImage = 'linear-gradient(90deg, #4caf50, #2E7D32)'; }
                        if (txt) txt.innerHTML = '100% (Selesai)';
                        
                        let sScope = xhr.getResponseHeader('X-Export-Scope');
                        let sType = xhr.getResponseHeader('X-Export-Type');
                        let sLastId = xhr.getResponseHeader('X-Export-Last-Id');
                        if (sScope && sScope !== 'none' && sType && sLastId && sLastId != '0') {
                            localStorage.setItem('checkpoint_' + sScope + '_' + sType, sLastId);
                        }

                        let filename = `Export_Proj_${projectId}_${type}_${new Date().getTime()}.${(type === 'download_zip' ? 'zip' : type)}`;
                        const disposition = xhr.getResponseHeader('Content-Disposition');
                        if (disposition && disposition.indexOf('attachment') !== -1) {
                            const matches = /filename[^;=\n]*=((['"]).*?\2|[^;\n]*)/.exec(disposition);
                            if (matches != null && matches[1]) filename = matches[1].replace(/['"]/g, '');
                        }

                        const blob = this.response;
                        const windowUrl = window.URL || window.webkitURL;
                        const downloadUrlBlob = windowUrl.createObjectURL(blob);

                        const a = document.createElement("a");
                        a.href = downloadUrlBlob;
                        a.download = filename;
                        document.body.appendChild(a);
                        a.click();

                        setTimeout(function () {
                            windowUrl.revokeObjectURL(downloadUrlBlob);
                            document.body.removeChild(a);
                            Swal.close();
                        }, 500);
                    } else {
                        Swal.fire('Error', 'Gagal mengunduh file. Status Server: ' + this.status, 'error');
                    }
                };

                xhr.onerror = function () { Swal.fire('Error Jaringan', 'Koneksi terputus saat mengunduh data.', 'error'); };
                xhr.send();
            }

            // ---------------------------------------------------------
            // Opsi 2: Client Side 
            // ---------------------------------------------------------
            async function processClientExport(type, projectId, since_id = null) {
                const params = new URLSearchParams();

                // Ambil semua filter aktif dari form (jika ada dan sedang export global)
                const form = document.getElementById('filterForm');
                if (form && projectId === 'all') {
                    const formData = new FormData(form);
                    for (let [k, v] of formData.entries()) {
                        params.set(k, v);
                    }
                }

                params.set('projectId', projectId);
                params.set('ajax_export', '1');
                if (since_id) params.set('since_id', since_id);

                Swal.fire({ title: 'Mengambil Data Project...', didOpen: () => Swal.showLoading() });

                try {
                    const response = await fetch('index.php?' + params.toString());
                    const text = await response.text();

                    let result;
                    try {
                        result = JSON.parse(text);
                    } catch (e) {
                        console.error("Response bukan JSON:", text);
                        throw new Error("Format respon server tidak valid.");
                    }

                    if (result.status !== 'success') {
                        throw new Error(result.message || "Gagal mengambil data dari server.");
                    }
                    if (!result.data || result.data.length === 0) {
                        throw new Error(`Tidak ada data ditemukan untuk Project #${projectId}.`);
                    }

                    const data = result.data;
                    
                    if (result.scope && result.scope !== 'none' && result.type && result.last_id && result.last_id != '0') {
                        localStorage.setItem('checkpoint_' + result.scope + '_' + result.type, result.last_id);
                    }

                    if (type === 'download_zip') await generateZipClient(data, projectId);
                    else if (type === 'download_zip_fflate') await generateZipClientFflate(data, projectId);
                    else if (type === 'download_zip_stream') await generateZipClientStream(data, projectId);
                    else if (type === 'csv') generateCSVClient(data, projectId);
                    else if (type === 'kml') generateKMLClient(data, projectId);
                    else if (type === 'geojson') await generateGeoJSONClient(data, projectId); // <--- Rute baru
                    else if (type === 'pdf') await generatePDFClient(data, projectId);

                } catch (error) {
                    Swal.fire('Gagal', error.message, 'error');
                }
            }

            // ---------------------------------------------------------
            // GENERATOR GEOJSON (PENGGANTI SHP YANG JAUH LEBIH BAIK)
            // ---------------------------------------------------------
            async function generateGeoJSONClient(data, projectId) {
                // Meminta user memilih atribut mana saja yang akan dimasukkan ke dalam properti GeoJSON
                const { value: selectedFields } = await Swal.fire({
                    title: 'Pilih Atribut GeoJSON',
                    html: `
            <div style="text-align:left; font-size:14px; margin-bottom:15px; color:#555;">Pilih kolom data yang ingin dimasukkan ke dalam file GeoJSON:</div>
            <div style="text-align:left; display:grid; grid-template-columns:1fr 1fr; gap:12px;">
                <label style="cursor:pointer;"><input type="checkbox" id="field_ID" checked> ID Geotag</label>
                <label style="cursor:pointer;"><input type="checkbox" id="field_ProjectID" checked> ID Project</label>
                <label style="cursor:pointer;"><input type="checkbox" id="field_Petugas" checked> Nama Petugas</label>
                <label style="cursor:pointer;"><input type="checkbox" id="field_Lokasi" checked> Lokasi</label>
                <label style="cursor:pointer;"><input type="checkbox" id="field_Jenis" checked> Jenis Pohon</label>
                <label style="cursor:pointer;"><input type="checkbox" id="field_Kondisi" checked> Kondisi</label>
                <label style="cursor:pointer;"><input type="checkbox" id="field_Waktu" checked> Waktu (Timestamp)</label>
                <label style="cursor:pointer;"><input type="checkbox" id="field_Foto" checked> URL Foto</label>
            </div>
        `,
                    focusConfirm: false,
                    showCancelButton: true,
                    confirmButtonText: '<i class="fas fa-download"></i> Export Sekarang',
                    confirmButtonColor: '#2E7D32',
                    cancelButtonText: 'Batal',
                    preConfirm: () => {
                        return {
                            ID: document.getElementById('field_ID').checked,
                            ProjectID: document.getElementById('field_ProjectID').checked,
                            Petugas: document.getElementById('field_Petugas').checked,
                            Lokasi: document.getElementById('field_Lokasi').checked,
                            Jenis: document.getElementById('field_Jenis').checked,
                            Kondisi: document.getElementById('field_Kondisi').checked,
                            Waktu: document.getElementById('field_Waktu').checked,
                            Foto: document.getElementById('field_Foto').checked
                        }
                    }
                });

                if (!selectedFields) return; // User membatalkan export

                Swal.fire({ title: 'Menyiapkan GeoJSON...', allowOutsideClick: false, didOpen: () => Swal.showLoading() });

                let features = [];

                // Susun data koordinat dan properti dinamis berdasarkan pilihan user
                data.forEach(r => {
                    let lat = parseFloat(r.latitude);
                    let lng = parseFloat(r.longitude);

                    if (!isNaN(lat) && !isNaN(lng)) {
                        let props = {};
                        if (selectedFields.ID) props.ID = r.id;
                        if (selectedFields.ProjectID) props.ProjectID = r.projectId;
                        if (selectedFields.Petugas) props.Petugas = r.officers || '-';
                        if (selectedFields.Lokasi) props.Lokasi = r.locationName || '-';
                        if (selectedFields.Jenis) props.Jenis = r.itemType || '-';
                        if (selectedFields.Kondisi) props.Kondisi = r.condition || '-';
                        if (selectedFields.Waktu) props.Waktu = r.timestamp || '-';
                        if (selectedFields.Foto) props.Foto = r.full_photo_url || 'Tidak ada foto';

                        features.push({
                            type: "Feature",
                            geometry: {
                                type: "Point",
                                coordinates: [lng, lat]
                            },
                            properties: props
                        });
                    }
                });

                if (features.length === 0) {
                    Swal.fire('Informasi', 'Tidak ada data valid dengan koordinat.', 'info');
                    return;
                }

                // Bungkus ke format standar GeoJSON
                let geojson = {
                    type: "FeatureCollection",
                    name: `Export_Proj_${projectId}`,
                    features: features
                };

                try {
                    // Ubah objek Javascript menjadi teks JSON murni
                    const jsonString = JSON.stringify(geojson, null, 2);

                    // Buat file Blob dan langsung download!
                    const blob = new Blob([jsonString], { type: "application/geo+json" });
                    saveAs(blob, `Export_Proj_${projectId}.geojson`);

                    Swal.fire('Selesai', 'File GeoJSON berhasil diunduh! File ini bisa langsung dimasukkan ke QGIS atau ArcGIS.', 'success');
                } catch (error) {
                    console.error("GeoJSON Export Error:", error);
                    Swal.fire('Gagal', 'Sistem gagal menyusun GeoJSON.', 'error');
                }
            }
            // ---------------------------------------------------------
            // GENERATOR PDF
            // ---------------------------------------------------------
            async function generatePDFClient(data, projectId) {
                const { jsPDF } = window.jspdf;
                const doc = new jsPDF('l', 'mm', 'a4');

                const total = data.length;
                let processed = 0;

                Swal.fire({
                    title: 'Menyiapkan PDF',
                    html: `Memuat gambar: <b id="pdf-c">0</b> / ${total}<br><div style="background:#ddd;height:10px;margin-top:5px;"><div id="pdf-b" style="background:#d32f2f;height:100%;width:0%"></div></div>`,
                    showConfirmButton: false, allowOutsideClick: false
                });

                for (let i = 0; i < data.length; i++) {
                    const row = data[i];
                    try {
                        if (row.full_photo_url) {
                            const blob = await fetch(row.full_photo_url, { mode: 'cors' }).then(r => r.blob());
                            row.base64Img = await new Promise((resolve) => {
                                const reader = new FileReader();
                                reader.onloadend = () => resolve(reader.result);
                                reader.readAsDataURL(blob);
                            });
                        }
                    } catch (e) { console.warn('Skip img', e); }
                    processed++;
                    document.getElementById('pdf-c').innerText = processed;
                    document.getElementById('pdf-b').style.width = Math.round((processed / total) * 100) + '%';
                }

                Swal.update({ html: 'Menyusun Halaman PDF...' });

                const pageWidth = doc.internal.pageSize.getWidth();
                doc.setFontSize(18);
                doc.setTextColor(46, 125, 50);
                doc.text(`LAPORAN MONITORING SEEDLOC - PROJECT #${projectId}`, pageWidth / 2, 15, { align: 'center' });

                doc.setFontSize(10);
                doc.setTextColor(100);
                doc.text(`Dicetak pada: ${new Date().toLocaleString('id-ID')}`, pageWidth / 2, 22, { align: 'center' });

                doc.setDrawColor(46, 125, 50);
                doc.setLineWidth(1);
                doc.line(10, 25, pageWidth - 10, 25);

                const resultData = data;

                doc.autoTable({
                    startY: 30,
                    pageBreak: 'auto',
                    rowPageBreak: 'avoid',
                    margin: { top: 30, bottom: 20 },
                    head: [['No', 'Foto', 'Lokasi Project', 'Jenis Pohon', 'Kondisi', 'Koordinat', 'Petugas']],
                    body: data.map((r, index) => [
                        index + 1,
                        '',
                        r.locationName,
                        r.itemType,
                        r.condition,
                        `${r.latitude}, \n${r.longitude}`,
                        r.officers || '-'
                    ]),
                    theme: 'grid',
                    headStyles: { fillColor: [46, 125, 50], textColor: [255, 255, 255], halign: 'center', fontSize: 10 },
                    bodyStyles: { valign: 'middle', fontSize: 9 },
                    columnStyles: {
                        0: { cellWidth: 10, halign: 'center' },
                        1: { cellWidth: 20, minCellHeight: 25 },
                        2: { cellWidth: 40 },
                        3: { cellWidth: 35 },
                        4: { cellWidth: 25, halign: 'center' },
                        5: { cellWidth: 40, halign: 'center' },
                        6: { cellWidth: 'auto' }
                    },
                    didDrawCell: function (dataHook) {
                        if (dataHook.column.index === 1 && dataHook.cell.section === 'body') {
                            const rowIndex = dataHook.row.index;
                            if (resultData[rowIndex] && resultData[rowIndex].base64Img) {
                                const imgData = resultData[rowIndex].base64Img;
                                doc.addImage(imgData, 'JPEG', dataHook.cell.x + 2, dataHook.cell.y + 2, 15, 20);
                            }
                        }
                    }
                });

                doc.save(`Laporan_Project_${projectId}_${new Date().toISOString().slice(0, 10)}.pdf`);
                Swal.fire('Selesai', 'PDF Berhasil dibuat!', 'success');
            }

            // ---------------------------------------------------------
            // GENERATOR LAINNYA (CSV, KML, ZIP)
            // ---------------------------------------------------------
            async function openTallySheetExportModal() {
                const { value: formVals } = await Swal.fire({
                    title: 'Ekspor Format Tally Sheet',
                    html: `
                        <div style="text-align:left; font-size:13px;">
                            <label style="font-weight:700; display:block; margin-bottom:6px;">Pilih Jenis Tally Sheet:</label>
                            <select id="tsType" style="width:100%; padding:9px; border:1px solid #cbd5e1; border-radius:8px; margin-bottom:12px;">
                                <option value="1">Tally Sheet 1 — Pemantauan Tanaman</option>
                                <option value="2">Tally Sheet 2 — Tumbuhan Regenerasi Alam</option>
                                <option value="3">Tally Sheet 3 — Pemantauan Satwa yang Hadir</option>
                            </select>
                            <label style="font-weight:700; display:block; margin-bottom:6px;">Format Output:</label>
                            <select id="tsFormat" style="width:100%; padding:9px; border:1px solid #cbd5e1; border-radius:8px;">
                                <option value="pdf">PDF (Siap Cetak Resmi)</option>
                                <option value="csv">CSV / Excel</option>
                            </select>
                        </div>
                    `,
                    showCancelButton: true,
                    confirmButtonText: 'Buat Tally Sheet',
                    confirmButtonColor: '#0f766e',
                    cancelButtonText: 'Batal',
                    preConfirm: () => ({
                        tsType: document.getElementById('tsType').value,
                        tsFormat: document.getElementById('tsFormat').value
                    })
                });
                if (!formVals) return;

                Swal.fire({ title: 'Menyusun Tally Sheet ' + formVals.tsType + '...', allowOutsideClick: false, didOpen: () => Swal.showLoading() });
                try {
                    const form = document.getElementById('filterForm');
                    const params = new URLSearchParams(new FormData(form));
                    params.set('ajax_export', '1');
                    params.set('type', formVals.tsFormat);
                    const res = await fetch('?' + params.toString());
                    const json = await res.json();
                    if (json.status !== 'success' || !Array.isArray(json.data) || json.data.length === 0) {
                        Swal.fire('Kosong', 'Tidak ada data pada filter aktif.', 'info');
                        return;
                    }

                    const allRows = json.data;
                    let filtered = [];
                    if (formVals.tsType === '1') {
                        filtered = allRows.filter(r => {
                            const st = (r.subType || '').toLowerCase();
                            return st !== 'regenerasi alam' && st !== 'satwa';
                        });
                    } else if (formVals.tsType === '2') {
                        filtered = allRows.filter(r => (r.subType || '').toLowerCase() === 'regenerasi alam');
                    } else {
                        filtered = allRows.filter(r => (r.subType || '').toLowerCase() === 'satwa');
                    }
                    if (filtered.length === 0) {
                        Swal.fire('Kosong', 'Tidak ada data yang cocok untuk Tally Sheet ' + formVals.tsType + ' pada filter aktif.', 'info');
                        return;
                    }

                    const firstRow = filtered[0] || {};
                    const namaLokasiPE = firstRow.locationName || '-';
                    const luasArealPE = firstRow.areaHa || '-';
                    const desaKec = firstRow.desaKecamatan || '-';
                    const tglPantau = new Date().toLocaleDateString('id-ID');

                    const parseSatwaDetails = (det) => {
                        const s = String(det || '');
                        const fMatch = s.match(/Frekuensi:\s*([^|]+)/i);
                        const pMatch = s.match(/Perjumpaan:\s*([^|]+)/i);
                        return {
                            frek: fMatch ? fMatch[1].trim() : '-',
                            perj: pMatch ? pMatch[1].trim() : (s || '-')
                        };
                    };

                    if (formVals.tsFormat === 'csv') {
                        const esc = (v) => `"${String(v ?? '').replace(/"/g, '""')}"`;
                        let csv = '\uFEFF';
                        csv += `"Nama Lokasi PE",${esc(namaLokasiPE)}\n`;
                        csv += `"Luas Areal PE",${esc(luasArealPE)}\n`;
                        csv += `"Desa / Kecamatan",${esc(desaKec)}\n`;
                        csv += `"Tanggal Pemantauan",${esc(tglPantau)}\n\n`;

                        if (formVals.tsType === '1') {
                            csv += "No Jalur,No,Nama Jenis Tanaman,Tinggi (cm),Hidup/Baik,Merana,Mati,Keterangan\n";
                            filtered.forEach((r, i) => {
                                const c = (r.condition || '').toLowerCase();
                                csv += [
                                    esc(r.plotNumber || '-'), i + 1, esc(r.itemType || '-'),
                                    esc(r.heightCm ?? ''),
                                    (c === 'hidup' || c === 'baik') ? '"v"' : '""',
                                    (c === 'merana') ? '"v"' : '""',
                                    (c === 'mati') ? '"v"' : '""',
                                    esc(r.details || '')
                                ].join(',') + '\n';
                            });
                        } else if (formVals.tsType === '2') {
                            csv += "No Jalur,No,Nama Jenis Tanaman,Semai,Pancang,Tiang,Pohon,Keterangan\n";
                            filtered.forEach((r, i) => {
                                const c = (r.condition || '').toLowerCase();
                                csv += [
                                    esc(r.plotNumber || '-'), i + 1, esc(r.itemType || '-'),
                                    (c === 'semai') ? '"v"' : '""',
                                    (c === 'pancang') ? '"v"' : '""',
                                    (c === 'tiang') ? '"v"' : '""',
                                    (c === 'pohon') ? '"v"' : '""',
                                    esc(r.details || '')
                                ].join(',') + '\n';
                            });
                        } else {
                            csv += "No,Jenis Satwa,Jumlah,Frekuensi Kehadiran,Umur,Keterangan Perjumpaan\n";
                            filtered.forEach((r, i) => {
                                const sd = parseSatwaDetails(r.details);
                                csv += [
                                    i + 1, esc(r.itemType || '-'), esc(r.countQty ?? ''),
                                    esc(sd.frek), esc(r.condition || '-'), esc(sd.perj)
                                ].join(',') + '\n';
                            });
                        }
                        const blob = new Blob([csv], { type: 'text/csv;charset=utf-8' });
                        saveAs(blob, `Tally_Sheet_${formVals.tsType}_${new Date().toISOString().slice(0, 10)}.csv`);
                        Swal.fire('Berhasil', 'Tally Sheet ' + formVals.tsType + ' (CSV) berhasil diunduh!', 'success');
                        return;
                    }

                    // PDF Output
                    const { jsPDF } = window.jspdf;
                    const doc = new jsPDF({ orientation: 'portrait', unit: 'mm', format: 'a4' });
                    const titles = {
                        '1': 'Tally Sheet 1 — PEMANTAUAN TANAMAN HASIL PEMULIHAN EKOSISTEM',
                        '2': 'Tally Sheet 2 — PEMANTAUAN TUMBUHAN HASIL REGENERASI ALAM',
                        '3': 'Tally Sheet 3 — PEMANTAUAN SATWA YANG HADIR'
                    };
                    doc.setFontSize(12);
                    doc.setTextColor(15, 23, 42);
                    doc.text(titles[formVals.tsType], 14, 15);
                    doc.setFontSize(9.5);
                    doc.text(`Nama Lokasi PE   : ${namaLokasiPE}`, 14, 23);
                    doc.text(`Luas Areal PE    : ${luasArealPE}`, 14, 28);
                    doc.text(`Desa / Kecamatan : ${desaKec}`, 14, 33);
                    doc.text(`Tanggal          : ${tglPantau}`, 14, 38);

                    let head = [], body = [];
                    if (formVals.tsType === '1') {
                        head = [['No Jalur', 'No', 'Nama Jenis Tanaman', 'Tinggi (cm)', 'Hidup', 'Merana', 'Mati', 'Keterangan']];
                        body = filtered.map((r, i) => {
                            const c = (r.condition || '').toLowerCase();
                            return [
                                r.plotNumber || '-', i + 1, r.itemType || '-',
                                r.heightCm != null && r.heightCm !== '' ? r.heightCm : '-',
                                (c === 'hidup' || c === 'baik') ? 'v' : '',
                                (c === 'merana') ? 'v' : '',
                                (c === 'mati') ? 'v' : '',
                                r.details || ''
                            ];
                        });
                    } else if (formVals.tsType === '2') {
                        head = [['No Jalur', 'No', 'Nama Jenis Tanaman', 'Semai', 'Pancang', 'Tiang', 'Pohon', 'Keterangan']];
                        body = filtered.map((r, i) => {
                            const c = (r.condition || '').toLowerCase();
                            return [
                                r.plotNumber || '-', i + 1, r.itemType || '-',
                                (c === 'semai') ? 'v' : '',
                                (c === 'pancang') ? 'v' : '',
                                (c === 'tiang') ? 'v' : '',
                                (c === 'pohon') ? 'v' : '',
                                r.details || ''
                            ];
                        });
                    } else {
                        head = [['No', 'Jenis Satwa', 'Jumlah', 'Frekuensi Kehadiran', 'Umur', 'Keterangan Perjumpaan']];
                        body = filtered.map((r, i) => {
                            const sd = parseSatwaDetails(r.details);
                            return [
                                i + 1, r.itemType || '-', r.countQty ?? '-',
                                sd.frek, r.condition || '-', sd.perj
                            ];
                        });
                    }

                    doc.autoTable({
                        startY: 43,
                        head: head,
                        body: body,
                        styles: { fontSize: 8, cellPadding: 2, lineColor: [203, 213, 225], lineWidth: 0.2 },
                        headStyles: { fillColor: [226, 232, 240], textColor: [15, 23, 42], fontStyle: 'bold' }
                    });
                    doc.save(`Tally_Sheet_${formVals.tsType}_${new Date().toISOString().slice(0, 10)}.pdf`);
                    Swal.fire('Berhasil', `Tally Sheet ${formVals.tsType} (${body.length} baris) berhasil diunduh!`, 'success');
                } catch (err) {
                    Swal.fire('Gagal', err.message || String(err), 'error');
                }
            }

            async function generateBeritaAcaraPDF() {
                Swal.fire({ title: 'Menyusun Berita Acara PDF...', text: 'Mengambil data sesuai filter & mode aktif', allowOutsideClick: false, didOpen: () => Swal.showLoading() });
                try {
                    const form = document.getElementById('filterForm');
                    const params = new URLSearchParams(new FormData(form));
                    params.set('ajax_export', '1');
                    params.set('type', 'pdf');
                    const res = await fetch('?' + params.toString());
                    const json = await res.json();
                    if (json.status !== 'success' || !Array.isArray(json.data) || json.data.length === 0) {
                        Swal.fire('Kosong', 'Tidak ada data pada filter aktif untuk dicetak.', 'info');
                        return;
                    }

                    const rows = json.data;
                    const { jsPDF } = window.jspdf;
                    const doc = new jsPDF({ orientation: 'landscape', unit: 'mm', format: 'a4' });

                    const modeSelect = document.getElementById('entryTypeFilter');
                    const modeLabel = modeSelect ? modeSelect.options[modeSelect.selectedIndex].text : 'Semua Mode';
                    const groupSelect = document.querySelector('#filterForm select[name="groupId"]');
                    const groupLabel = groupSelect ? groupSelect.options[groupSelect.selectedIndex].text : 'Semua Grup';

                    let cHidup = 0, cMerana = 0, cMati = 0;
                    const plotStats = {};
                    rows.forEach(r => {
                        const c = (r.condition || '').toLowerCase();
                        if (c === 'hidup' || c === 'baik') cHidup++;
                        else if (c === 'merana' || c === 'rusak' || c === 'cukup') cMerana++;
                        else if (c === 'mati' || c === 'buruk') cMati++;
                        const pKey = (r.plotNumber && r.plotNumber.trim() !== '') ? r.plotNumber.trim() : 'Tanpa Plot';
                        if (!plotStats[pKey]) plotStats[pKey] = { total: 0, hidup: 0 };
                        plotStats[pKey].total++;
                        if (c === 'hidup' || c === 'baik') plotStats[pKey].hidup++;
                    });

                    doc.setFontSize(15);
                    doc.setTextColor(27, 94, 32);
                    doc.text('BERITA ACARA & LAPORAN LAPANGAN PEMULIHAN EKOSISTEM (SEEDLOC)', 14, 15);
                    doc.setFontSize(9.5);
                    doc.setTextColor(71, 85, 105);
                    doc.text(`Grup: ${groupLabel}   |   Mode: ${modeLabel}   |   Tanggal Cetak: ${new Date().toLocaleString('id-ID')}`, 14, 21);
                    doc.text(`Total Rekaman: ${rows.length}   |   Hidup: ${cHidup}   |   Merana: ${cMerana}   |   Mati: ${cMati}`, 14, 26);

                    const bodyRows = rows.slice(0, 500).map((r, i) => [
                        i + 1,
                        r.entry_type || r.activityMode || 'Penanaman',
                        r.plotNumber || '-',
                        r.subType || '-',
                        r.qrId ? ('#' + r.qrId) : '-',
                        r.itemType || '-',
                        r.locationName || '-',
                        r.heightCm != null && r.heightCm !== '' ? r.heightCm + ' cm' : '-',
                        r.diameterCm != null && r.diameterCm !== '' ? r.diameterCm + ' mm' : '-',
                        r.condition || '-',
                        (r.timestamp || '').slice(0, 16).replace('T', ' ')
                    ]);

                    doc.autoTable({
                        startY: 31,
                        head: [['No', 'Mode', 'Plot', 'Sub/Fase', 'QR', 'Jenis / Spesies', 'Lokasi', 'Tinggi', 'Diam.', 'Kondisi', 'Waktu']],
                        body: bodyRows,
                        styles: { fontSize: 7.5, cellPadding: 2 },
                        headStyles: { fillColor: [46, 125, 50], textColor: 255 }
                    });

                    doc.save(`Berita_Acara_SeedLoc_${new Date().toISOString().slice(0, 10)}.pdf`);
                    Swal.fire('Berhasil', `Berita Acara PDF (${bodyRows.length} baris) berhasil diunduh!`, 'success');
                } catch (err) {
                    Swal.fire('Gagal', err.message || String(err), 'error');
                }
            }

            function generateCSVClient(data, projectId) {
                let csvContent = "\uFEFFID,Mode Kegiatan,No. Plot,Sub-Tipe / Fase,QR Code,ID Bibit Asal,ProjectID,Petugas,Latitude,Longitude,Lokasi,Tinggi (cm),Diameter (mm),Jumlah,Waktu,Jenis Pohon/Objek,Kondisi,Keterangan,URL Foto\n";
                data.forEach(r => {
                    const clean = (text) => `"${(text || '').toString().replace(/"/g, '""')}"`;
                    let isMon = (r.source_table === 'monitoring' || r.entry_type === 'Monitoring' || r.entry_type === 'Pemantauan');
                    let dispId = r.display_id || (isMon ? `M-${r.raw_id || r.id}` : `G-${r.raw_id || r.id}`);
                    let modeLabel = r.entry_type || (r.activityMode === 'pemantauan' ? 'Pemantauan' : (r.activityMode === 'penilaian' ? 'Penilaian' : (isMon ? 'Pemantauan' : 'Penanaman')));
                    let plotNo = r.plotNumber || '-';
                    let subType = r.subType || '-';
                    let qrCode = r.qrId ? '#' + r.qrId : '-';
                    let parentId = r.geotag_id ? '#' + r.geotag_id : '#' + (r.raw_id || r.id);

                    let row = [
                        clean(dispId),
                        clean(modeLabel),
                        clean(plotNo),
                        clean(subType),
                        clean(qrCode),
                        clean(parentId),
                        clean(r.projectId),
                        clean(r.officers || '-'),
                        clean(r.latitude),
                        clean(r.longitude),
                        clean(r.locationName),
                        clean(r.heightCm ?? ''),
                        clean(r.diameterCm ?? ''),
                        clean(r.countQty ?? ''),
                        clean(r.timestamp),
                        clean(r.itemType),
                        clean(r.condition),
                        clean(r.details),
                        clean(r.full_photo_url)
                    ].join(",");
                    csvContent += row + "\n";
                });
                const blob = new Blob([csvContent], { type: "text/csv;charset=utf-8" });
                saveAs(blob, `Export_Geotags_${projectId}_${new Date().toISOString().slice(0, 10)}.csv`);
                Swal.fire('Selesai', 'File CSV (3 Mode) berhasil dibuat!', 'success');
            }

            function generateKMLClient(data, projectId) {
                let kml = '<' + '?xml version="1.0" encoding="UTF-8"?>\n' +
                    '<kml xmlns="http://www.opengis.net/kml/2.2">\n' +
                    '<Document>\n' +
                    `<name>Export Project ${projectId}</name>\n`;
                data.forEach(r => {
                    let isMon = (r.source_table === 'monitoring' || r.entry_type === 'Monitoring');
                    let dispId = r.display_id || (isMon ? `M-${r.raw_id || r.id}` : `G-${r.raw_id || r.id}`);
                    let entryType = r.entry_type || (isMon ? 'Monitoring' : 'Tanam Awal');
                    let qrInfo = r.qrId ? `QR: #${r.qrId}\n` : '';
                    let parentInfo = r.geotag_id ? `Bibit Asal: #${r.geotag_id}\n` : '';
                    let desc = `Tipe Entri: ${entryType}\n${qrInfo}${parentInfo}Jenis: ${r.itemType}\nKondisi: ${r.condition}\nPetugas: ${r.officers || '-'}\nWaktu: ${r.timestamp}\nKeterangan: ${r.details || '-'}`.replace(/&/g, '&amp;');
                    kml += `<Placemark><name>#${dispId} [${entryType}] - ${r.itemType}</name><description>${desc}</description><Point><coordinates>${r.longitude},${r.latitude}</coordinates></Point></Placemark>\n`;
                });
                kml += `</Document></kml>`;
                const blob = new Blob([kml], { type: "application/vnd.google-earth.kml+xml" });
                saveAs(blob, `Export_Proj_${projectId}.kml`);
                Swal.fire('Selesai', 'File KML dibuat.', 'success');
            }

        // ---------------------------------------------------------
        // FUNGSI INJEKSI EXIF GPS (CLIENT-SIDE)
        // ---------------------------------------------------------
        function getDms(val) {
            let valDeg = Math.abs(val);
            let d = Math.floor(valDeg);
            let m = Math.floor((valDeg - d) * 60);
            let s = Math.round((valDeg - d - m / 60) * 3600 * 100);
            return [[d, 1], [m, 1], [s, 100]];
        }

        async function injectGPS(blob, lat, lng) {
            if (!lat || !lng || typeof piexif === 'undefined') return blob;
            return new Promise((resolve) => {
                const reader = new FileReader();
                reader.onload = function(e) {
                    let dataUrl = e.target.result;
                    if (!dataUrl.startsWith('data:image/jpeg')) {
                        resolve(blob);
                        return;
                    }
                    try {
                        let exifObj = {"0th":{}, "Exif":{}, "GPS":{}};
                        
                        // Set text metadata (Judul/Keterangan) agar teks "108.xxx, -6.xxx" bisa dikopas/dibaca jelas
                        exifObj["0th"][piexif.ImageIFD.ImageDescription] = `${lng}, ${lat}`;
                        exifObj["0th"][piexif.ImageIFD.Software] = `SeedLoc Export`;

                        // Set standard EXIF GPS Tags (Wajib format DMS [Derajat, Menit, Detik])
                        exifObj["GPS"][piexif.GPSIFD.GPSLatitudeRef] = lat < 0 ? 'S' : 'N';
                        exifObj["GPS"][piexif.GPSIFD.GPSLatitude] = getDms(lat);
                        exifObj["GPS"][piexif.GPSIFD.GPSLongitudeRef] = lng < 0 ? 'W' : 'E';
                        exifObj["GPS"][piexif.GPSIFD.GPSLongitude] = getDms(lng);
                        exifObj["GPS"][piexif.GPSIFD.GPSVersionID] = [2, 2, 0, 0];

                        let exifbytes = piexif.dump(exifObj);
                        let newDataUrl = piexif.insert(exifbytes, dataUrl);
                        
                        fetch(newDataUrl).then(r => r.blob()).then(resolve).catch(() => resolve(blob));
                    } catch(ex) {
                        console.warn('Piexif error:', ex);
                        resolve(blob);
                    }
                };
                reader.onerror = () => resolve(blob);
                reader.readAsDataURL(blob);
            });
        }

        // ---------------------------------------------------------
        // GENERATOR ZIP (CLIENT SIDE - MULTIPART & RESUMEABLE)
        // ---------------------------------------------------------
        async function promptZipSettings(total) {
            const { value: chunkSizeInput, isConfirmed: sizeConfirmed } = await Swal.fire({
                title: 'Pengaturan Part ZIP',
                html: `Total ada <b>${total} foto</b>.<br>Tentukan maksimal foto per file ZIP (agar tidak memberatkan sistem saat mendownload):`,
                input: 'number',
                inputValue: total < 500 ? total : 500,
                inputAttributes: { min: 10, max: total, step: 10 },
                showCancelButton: true,
                confirmButtonText: 'Lanjut <i class="fas fa-arrow-right"></i>',
                cancelButtonText: 'Batal'
            });

            if (!sizeConfirmed) return null;

            let CHUNK_SIZE = parseInt(chunkSizeInput) || 500;
            if (CHUNK_SIZE < 1) CHUNK_SIZE = 1;

            const totalParts = Math.ceil(total / CHUNK_SIZE);
            let startPart = 1;

            if (totalParts > 1) {
                const { value: selectedPart, isConfirmed } = await Swal.fire({
                    title: 'Download Skala Besar',
                    icon: 'info',
                    html: `Data akan dipecah menjadi <b>${totalParts} file ZIP terpisah</b> (Maksimal ${CHUNK_SIZE} foto per part).<br><br><i>Anda bisa melanjutkan download dari part tertentu jika sebelumnya terputus.</i>`,
                    input: 'number',
                    inputLabel: `Mulai download dari Part (1 - ${totalParts}):`,
                    inputValue: 1,
                    inputAttributes: { min: 1, max: totalParts, step: 1 },
                    showCancelButton: true,
                    confirmButtonText: 'Mulai Download',
                    cancelButtonText: 'Batal'
                });

                if (!isConfirmed) return null;
                startPart = parseInt(selectedPart) || 1;
                if (startPart < 1) startPart = 1;
                if (startPart > totalParts) startPart = totalParts;
            }

            return { CHUNK_SIZE, totalParts, startPart };
        }

        async function generateZipClient(data, projectId) {
            const validPhotos = data.filter(r => r.full_photo_url);
            const total = validPhotos.length;

            if (total === 0) {
                Swal.fire('Informasi', 'Tidak ada foto pada project ini yang bisa di-download.', 'info');
                return;
            }

            const settings = await promptZipSettings(total);
            if (!settings) return;
            const { CHUNK_SIZE, totalParts, startPart } = settings;

            let totalDownloaded = 0;

            Swal.fire({
                title: 'Download Foto',
                html: `Memproses Part <b id="zip-part">${startPart}</b> dari ${totalParts}<br>
                            Progres Part Ini: <b id="zip-c">0</b> / <span id="zip-t">0</span><br>
                            <div style="background:#ddd;height:10px;margin-top:5px;border-radius:5px;overflow:hidden;">
                                <div id="zip-b" style="background:#2E7D32;height:100%;width:0%;transition:width 0.2s;"></div>
                            </div>`,
                showConfirmButton: false,
                allowOutsideClick: false
            });

            for (let i = (startPart - 1); i < totalParts; i++) {
                document.getElementById('zip-part').innerText = (i + 1);

                let start = i * CHUNK_SIZE;
                let end = start + CHUNK_SIZE;
                let chunk = validPhotos.slice(start, end);
                let chunkTotal = chunk.length;

                document.getElementById('zip-t').innerText = chunkTotal;
                document.getElementById('zip-c').innerText = "0";
                document.getElementById('zip-b').style.width = "0%";

                let zip = new JSZip();
                let countInPart = 0;

                // Proses foto dalam part ini
                for (const r of chunk) {
                    try {
                        const blob = await fetch(r.full_photo_url, { mode: 'cors' }).then(res => res.ok ? res.blob() : null);
                        if (blob) {
                            const finalBlob = await injectGPS(blob, parseFloat(r.latitude), parseFloat(r.longitude));
                            let cleanType = (r.itemType || 'Pohon').replace(/[^a-zA-Z0-9]/g, '_').replace(/_+/g, '_');
                            let cleanDetails = (r.raw && r.raw.details) ? r.raw.details.replace(/[^a-zA-Z0-9]/g, '_').replace(/_+/g, '_') : '';
                            let filename = cleanDetails ? `${cleanType}__${cleanDetails}__${r.id}.jpg` : `${cleanType}__${r.id}.jpg`;
                            zip.file(filename, finalBlob);

                            countInPart++;
                            totalDownloaded++;

                            document.getElementById('zip-c').innerText = countInPart;
                            document.getElementById('zip-b').style.width = Math.round((countInPart / chunkTotal) * 100) + '%';
                        }
                    } catch (e) {
                        console.warn(`Gagal memuat foto ID: ${r.id}`);
                    }
                }



                // Generate dan Simpan ZIP untuk Part ini
                if (countInPart > 0) {
                    document.getElementById('zip-c').innerHTML = "<b>Menyusun File ZIP...</b>";
                    const content = await zip.generateAsync({ type: "blob" });

                    let partLabel = totalParts > 1 ? `_Part_${i + 1}` : '';
                    saveAs(content, `${partLabel}_${projectId}_Photos.zip`);

                    // Beri jeda 2 detik agar memori bisa bersih (Garbage Collection)
                    if (i < totalParts - 1) {
                        await new Promise(resolve => setTimeout(resolve, 2000));
                    }
                }
            }

            // Selesai
            if (totalDownloaded === 0) {
                Swal.fire('Gagal', 'Semua foto gagal diunduh pada part ini (terjadi kendala akses).', 'error');
            } else {
                Swal.fire('Selesai', `${totalDownloaded} foto berhasil diunduh dari Part ${startPart} hingga ${totalParts}.`, 'success');
            }
        }
        // ---------------------------------------------------------
        // GENERATOR ZIP FFLATE (IN-MEMORY FAST)
        // ---------------------------------------------------------
        async function generateZipClientFflate(data, projectId) {
            const validPhotos = data.filter(r => r.full_photo_url);
            const total = validPhotos.length;
            if (total === 0) return Swal.fire('Informasi', 'Tidak ada foto pada project ini yang bisa di-download.', 'info');

            const settings = await promptZipSettings(total);
            if (!settings) return;
            const { CHUNK_SIZE, totalParts, startPart } = settings;

            let totalDownloaded = 0;

            Swal.fire({
                title: 'Download Foto (fflate)',
                html: `Memproses Part <b id="zip-part">${startPart}</b> dari ${totalParts}<br>
                            Progres Part Ini: <b id="zip-c">0</b> / <span id="zip-t">0</span><br>
                            <div style="background:#ddd;height:10px;margin-top:5px;border-radius:5px;overflow:hidden;">
                                <div id="zip-b" style="background:#2E7D32;height:100%;width:0%;transition:width 0.2s;"></div>
                            </div>`,
                showConfirmButton: false,
                allowOutsideClick: false
            });

            for (let i = (startPart - 1); i < totalParts; i++) {
                document.getElementById('zip-part').innerText = (i + 1);
                let start = i * CHUNK_SIZE;
                let end = start + CHUNK_SIZE;
                let chunk = validPhotos.slice(start, end);
                let chunkTotal = chunk.length;

                document.getElementById('zip-t').innerText = chunkTotal;
                document.getElementById('zip-c').innerText = "0";
                document.getElementById('zip-b').style.width = "0%";

                const zipData = {};
                let countInPart = 0;

                const CONCURRENCY = 15;
                for (let j = 0; j < chunkTotal; j += CONCURRENCY) {
                    const subchunk = chunk.slice(j, j + CONCURRENCY);
                    await Promise.all(subchunk.map(async (r) => {
                        try {
                            const res = await fetch(r.full_photo_url, { mode: 'cors' });
                            if (res.ok) {
                                const blob = await res.blob();
                                const finalBlob = await injectGPS(blob, parseFloat(r.latitude), parseFloat(r.longitude));
                                const buffer = await finalBlob.arrayBuffer();
                                let cleanType = (r.itemType || 'Pohon').replace(/[^a-zA-Z0-9]/g, '_').replace(/_+/g, '_');
                                let cleanDetails = (r.raw && r.raw.details) ? r.raw.details.replace(/[^a-zA-Z0-9]/g, '_').replace(/_+/g, '_') : '';
                                let filename = cleanDetails ? `${cleanType}__${cleanDetails}__${r.id}.jpg` : `${cleanType}__${r.id}.jpg`;
                                zipData[filename] = new Uint8Array(buffer);
                                countInPart++;
                                totalDownloaded++;
                                document.getElementById('zip-c').innerText = countInPart;
                                document.getElementById('zip-b').style.width = Math.round((countInPart / chunkTotal) * 100) + '%';
                            }
                        } catch (e) { console.warn('Failed', r.id); }
                    }));
                }

                if (countInPart > 0) {
                    document.getElementById('zip-c').innerHTML = "<b>Menyusun File ZIP dengan fflate...</b>";
                    await new Promise(resolve => setTimeout(resolve, 100)); // UI delay
                    try {
                        const zipped = fflate.zipSync(zipData);
                        const blob = new Blob([zipped], { type: 'application/zip' });
                        let partLabel = totalParts > 1 ? `_Part_${i + 1}` : '';
                        saveAs(blob, `${partLabel}_${projectId}_Photos_fflate.zip`);
                    } catch (err) {
                        console.error(err);
                        Swal.fire('Error', 'Memori tidak cukup atau error kompresi pada part ' + (i + 1), 'error');
                        return;
                    }
                    if (i < totalParts - 1) await new Promise(resolve => setTimeout(resolve, 2000));
                }
            }

            if (totalDownloaded === 0) {
                Swal.fire('Gagal', 'Semua foto gagal diunduh.', 'error');
            } else {
                Swal.fire('Selesai', `${totalDownloaded} foto berhasil diunduh dari Part ${startPart} hingga ${totalParts}.`, 'success');
            }
        }

        // ---------------------------------------------------------
        // GENERATOR ZIP STREAMING (CLIENT-ZIP) - TERCEPAT (DIRECT TO DISK)
        // ---------------------------------------------------------
        async function generateZipClientStream(data, projectId) {
            const validPhotos = data.filter(r => r.full_photo_url);
            const total = validPhotos.length;
            if (total === 0) return Swal.fire('Informasi', 'Tidak ada foto pada project ini yang bisa di-download.', 'info');

            const settings = await promptZipSettings(total);
            if (!settings) return;
            const { CHUNK_SIZE, totalParts, startPart } = settings;

            let totalDownloaded = 0;

            Swal.fire({
                title: 'Download Foto (Streaming)',
                html: `Menyiapkan koneksi ke disk...<br>Memproses Part <b id="zip-part">${startPart}</b> dari ${totalParts}<br>
                            Progres Part Ini: <b id="zip-c">0</b> / <span id="zip-t">0</span><br>
                            <div style="background:#ddd;height:10px;margin-top:5px;border-radius:5px;overflow:hidden;">
                                <div id="zip-b" style="background:#2E7D32;height:100%;width:0%;transition:width 0.2s;"></div>
                            </div>
                            <p style="font-size:12px; margin-top:10px; color:#666;">Jika muncul pop-up izin browser untuk menyimpan file, mohon izinkan.</p>`,
                showConfirmButton: false,
                allowOutsideClick: false
            });

            try {
                // Dynamically import client-zip dari ESM jsdelivr
                const { downloadZip } = await import('https://cdn.jsdelivr.net/npm/client-zip/index.js');

                for (let i = (startPart - 1); i < totalParts; i++) {
                    document.getElementById('zip-part').innerText = (i + 1);
                    let start = i * CHUNK_SIZE;
                    let end = start + CHUNK_SIZE;
                    let chunk = validPhotos.slice(start, end);
                    let chunkTotal = chunk.length;

                    document.getElementById('zip-t').innerText = chunkTotal;
                    document.getElementById('zip-c').innerText = "0";
                    document.getElementById('zip-b').style.width = "0%";

                    let countInPart = 0;

                    async function* getFiles() {
                        for (const r of chunk) {
                            try {
                                const res = await fetch(r.full_photo_url, { mode: 'cors' });
                                if (res.ok) {
                                    countInPart++;
                                    totalDownloaded++;
                                    document.getElementById('zip-c').innerText = countInPart;
                                    document.getElementById('zip-b').style.width = Math.round((countInPart / chunkTotal) * 100) + '%';

                                    let cleanType = (r.itemType || 'Pohon').replace(/[^a-zA-Z0-9]/g, '_').replace(/_+/g, '_');
                                    let cleanDetails = (r.raw && r.raw.details) ? r.raw.details.replace(/[^a-zA-Z0-9]/g, '_').replace(/_+/g, '_') : '';
                                    let filename = cleanDetails ? `${cleanType}__${cleanDetails}__${r.id}.jpg` : `${cleanType}__${r.id}.jpg`;
                                    
                                    const blob = await res.blob();
                                    const finalBlob = await injectGPS(blob, parseFloat(r.latitude), parseFloat(r.longitude));
                                    yield { name: filename, lastModified: new Date(r.timestamp), input: finalBlob };
                                }
                            } catch (e) { console.warn('Failed to fetch', r.id); }
                        }
                    }

                    let partLabel = totalParts > 1 ? `Part_${i + 1}` : '';
                    let zipName = `${partLabel}_${projectId}_Photos_Stream.zip`;

                    if (window.showSaveFilePicker) {
                        try {
                            const fileHandle = await window.showSaveFilePicker({
                                suggestedName: zipName,
                                types: [{ description: 'ZIP Archive', accept: { 'application/zip': ['.zip'] } }]
                            });
                            const writable = await fileHandle.createWritable();
                            await downloadZip(getFiles()).body.pipeTo(writable);
                        } catch (e) {
                            if (e.name === 'AbortError') {
                                Swal.fire('Dibatalkan', 'Penyimpanan dibatalkan oleh pengguna.', 'info');
                                return; // Stop the loop and return
                            } else {
                                throw e;
                            }
                        }
                    } else {
                        const blob = await downloadZip(getFiles()).blob();
                        saveAs(blob, zipName);
                    }

                    if (i < totalParts - 1) await new Promise(resolve => setTimeout(resolve, 2000));
                }

                if (totalDownloaded === 0) {
                    Swal.fire('Gagal', 'Semua foto gagal diunduh pada part ini (terjadi kendala akses).', 'error');
                } else {
                    Swal.fire('Selesai', `${totalDownloaded} foto berhasil diunduh dari Part ${startPart} hingga ${totalParts}.`, 'success');
                }

            } catch (err) {
                console.error(err);
                Swal.fire('Error', 'Gagal memuat modul client-zip atau proses terhenti: ' + err.message, 'error');
            }
        }
        // ---------------------------------------------------------

        // INITIAL LOAD & EVENTS (GEOTAGS DATA)
        // ---------------------------------------------------------

        function loadGeotagsData(page) {
            const form = document.getElementById('filterForm');
            const formData = new FormData(form);
            const params = new URLSearchParams(formData);
            params.append('page', page);
            window.history.pushState(null, '', '?' + params.toString());

            let timerInterval;
            Swal.fire({
                title: 'Memuat Data...',
                html: 'Mengambil data.<br><b style="font-size:24px;color:#2E7D32;">0%</b>',
                allowOutsideClick: false,
                didOpen: () => {
                    Swal.showLoading();
                    const b = Swal.getHtmlContainer().querySelector('b');
                    let progress = 0;
                    timerInterval = setInterval(() => {
                        if (progress < 90) progress += Math.floor(Math.random() * 5) + 1;
                        if (b) b.textContent = progress + '%';
                    }, 300);
                },
                willClose: () => clearInterval(timerInterval)
            });

            fetch('load_geotags.php?' + params.toString())
                .then(async r => {
                    let res = null;
                    try {
                        res = await r.json();
                    } catch (parseErr) {
                        const rawText = await r.text().catch(() => '');
                        throw new Error(rawText ? rawText.substring(0, 300) : ('HTTP Error ' + r.status));
                    }
                    if (!r.ok || res.status === 'error') {
                        throw new Error(res.message || ('Server error: HTTP ' + r.status));
                    }
                    return res;
                })
                .then(res => {
                    const b = Swal.getHtmlContainer() ? Swal.getHtmlContainer().querySelector('b') : null;
                    if (b) b.textContent = '100%';
                    setTimeout(() => { 
                        Swal.close(); 
                        renderRecapBar(res.recap);
                        renderTable(res.data); 
                        renderPagination(res.pagination); 
                    }, 200);
                })
                .catch(err => {
                    Swal.fire({
                        icon: 'error',
                        title: 'Gagal Memuat Data',
                        html: '<div style="text-align:left; font-size:13px; max-height:220px; overflow-y:auto; background:#fef2f2; color:#991b1b; padding:12px; border-radius:8px; font-family:monospace; line-height:1.5;">' + 
                              (err.message || 'Terjadi gangguan koneksi atau query server.') + 
                              '</div>'
                    });
                });
        }

        function renderRecapBar(recap) {
            const bar = document.getElementById('geotagsRecapBar');
            const sumEl = document.getElementById('recapSummaryBadges');
            const locEl = document.getElementById('recapLocationChips');
            if (!bar || !sumEl || !locEl) return;
            if (!recap) { bar.style.display = 'none'; return; }

            bar.style.display = 'block';
            const fmt = (n) => Number(n || 0).toLocaleString('id-ID');
            sumEl.innerHTML = ''
                + '<span style="background:#0f172a; color:#fff; padding:4px 10px; border-radius:8px; font-size:12.5px; font-weight:700;"><i class="fas fa-database"></i> Terfilter: ' + fmt(recap.total) + ' data</span>'
                + '<span style="background:#dcfce7; color:#166534; border:1px solid #86efac; padding:4px 10px; border-radius:8px; font-size:12px; font-weight:700;">Hidup: ' + fmt(recap.hidup) + ' (' + recap.pct_hidup + '%)</span>'
                + '<span style="background:#fef3c7; color:#92400e; border:1px solid #fcd34d; padding:4px 10px; border-radius:8px; font-size:12px; font-weight:700;">Merana: ' + fmt(recap.merana) + ' (' + recap.pct_merana + '%)</span>'
                + '<span style="background:#fee2e2; color:#991b1b; border:1px solid #fca5a5; padding:4px 10px; border-radius:8px; font-size:12px; font-weight:700;">Mati: ' + fmt(recap.mati) + ' (' + recap.pct_mati + '%)</span>';

            const locs = Array.isArray(recap.locations) ? recap.locations : [];
            if (locs.length === 0) {
                locEl.innerHTML = '<span style="font-size:12px; color:#64748b;">Tidak ada rincian lokasi.</span>';
                return;
            }
            const topLocs = locs.slice(0, 12);
            const esc = (s) => String(s || '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
            let html = '<span style="font-size:11.5px; font-weight:700; color:#475569; align-self:center; margin-right:4px;"><i class="fas fa-map-pin"></i> Per Lokasi (' + locs.length + '):</span>';
            topLocs.forEach(l => {
                html += '<button type="button" onclick="quickFilterLocation(' + JSON.stringify(l.location) + ')" style="border:1px solid #cbd5e1; background:#f8fafc; color:#1e293b; border-radius:14px; padding:3px 9px; font-size:11.5px; cursor:pointer;" title="Hidup: ' + l.hidup + ' | Merana: ' + l.merana + ' | Mati: ' + l.mati + '">'
                    + esc(l.location) + ' <b>(' + fmt(l.total) + ')</b></button>';
            });
            if (locs.length > 12) {
                html += '<span style="font-size:11.5px; color:#64748b; align-self:center;">+' + (locs.length - 12) + ' lokasi lainnya</span>';
            }
            locEl.innerHTML = html;
        }

        function quickFilterLocation(locName) {
            const sel = document.querySelector('#filterForm select[name="locationName"]');
            if (!sel) return;
            sel.value = (sel.value === locName) ? 'all' : locName;
            loadGeotagsData(1);
        }

        function renderTable(rows) {
            const tbody = document.getElementById('geotagsTableBody');
            tbody.innerHTML = '';
            if (rows.length === 0) { tbody.innerHTML = '<tr><td colspan="15" align="center">Tidak ada data.</td></tr>'; return; }
            const qp = new URLSearchParams(window.location.search);

            rows.forEach(r => {
                const safe = JSON.stringify(r.raw).replace(/"/g, '&quot;');
                qp.set('action', 'edit'); 
                if (r.source_table === 'monitoring') {
                    qp.set('table', 'monitoring_logs');
                } else {
                    qp.set('table', 'geotags');
                }
                qp.set('id', r.raw_id || r.id);

                // DIBERI LAZY LOADING DISINI
                const img = r.photoUrl ? `<img src="${r.photoUrl}" loading="lazy" width="150" height="200" style="object-fit:cover;border-radius:4px;cursor:pointer;background:#eee;" onclick="viewDetail(${safe})">` : '-';

                // Kolom QR Code
                const qrVal = r.qrId || (r.raw && r.raw.qrId);
                const qrTarget = qrVal || r.geotag_id || r.raw_id || r.id;
                const qrCell = qrVal
                    ? `<button type="button" onclick="printQrForGeotag(${qrVal})" class="btn" style="background:#e8f5e9;color:#2E7D32;border:1px solid #a5d6a7;padding:4px 8px;font-size:12px;border-radius:6px;cursor:pointer;white-space:nowrap;font-weight:600;" title="Klik untuk Cetak Ulang QR #${qrVal}"><i class="fas fa-qrcode"></i> #${qrVal} <i class="fas fa-print" style="margin-left:4px;font-size:10px;opacity:0.8;"></i></button>`
                    : `<button type="button" onclick="printQrForGeotag(${qrTarget})" class="btn" style="background:#f5f5f5;color:#78909c;border:1px dashed #b0bec5;padding:3px 7px;font-size:11px;border-radius:6px;cursor:pointer;white-space:nowrap;" title="Belum ber-QR. Klik untuk Buat & Cetak QR"><i class="fas fa-qrcode"></i> + Buat QR</button>`;

                // Badge 3 Mode (Penanaman, Pemantauan, Penilaian) + Nomor Plot/Jalur + Project ID
                const mode = r.activityMode || (r.source_table === 'monitoring' ? 'pemantauan' : 'penanaman');
                const subLower = (r.subType || '').toLowerCase();
                const plotHtml = r.plotNumber ? `<div style="margin-top:3px;font-size:11px;font-weight:700;color:#0F172A;"><i class="fas fa-th-large" style="color:#0284C7;"></i> Jalur/Plot: ${r.plotNumber}</div>` : '';
                const subHtml = r.subType ? `<div style="font-size:10.5px;color:#475569;font-weight:600;">${r.subType}</div>` : '';
                const projHtml = r.projectId ? `<div style="font-size:10px;color:#64748b;">Project #${r.projectId}</div>` : '';
                let typeBadge = '';
                if (mode === 'pemantauan' || r.source_table === 'monitoring') {
                    typeBadge = `<span style="background:#f3e5f5;color:#6a1b9a;padding:3px 8px;border-radius:12px;font-size:11px;font-weight:700;display:inline-flex;align-items:center;gap:4px;border:1px solid #e1bee7;white-space:nowrap;"><i class="fas fa-clipboard-check"></i> Pemantauan</span>${plotHtml}${subHtml}${projHtml}`;
                } else if (mode === 'penilaian') {
                    typeBadge = `<span style="background:#fef3c7;color:#b45309;padding:3px 8px;border-radius:12px;font-size:11px;font-weight:700;display:inline-flex;align-items:center;gap:4px;border:1px solid #fcd34d;white-space:nowrap;"><i class="fas fa-award"></i> Penilaian</span>${plotHtml}${subHtml}${projHtml}`;
                } else {
                    typeBadge = `<span style="background:#e8f5e9;color:#2e7d32;padding:3px 8px;border-radius:12px;font-size:11px;font-weight:700;display:inline-flex;align-items:center;gap:4px;border:1px solid #c8e6c9;white-space:nowrap;"><i class="fas fa-seedling"></i> Penanaman</span>${plotHtml}${projHtml}`;
                }

                // Kolom Ukuran / Jumlah
                let measureParts = [];
                if (r.heightCm != null && r.heightCm !== '') measureParts.push(`<span style="white-space:nowrap;">T: <b>${r.heightCm} cm</b></span>`);
                if (r.diameterCm != null && r.diameterCm !== '') measureParts.push(`<span style="white-space:nowrap;">D: <b>${r.diameterCm} mm</b></span>`);
                if (r.countQty != null && r.countQty !== '') measureParts.push(`<span style="white-space:nowrap;color:#0f766e;">Jml: <b>${r.countQty}</b></span>`);
                const measureCell = measureParts.length ? `<div style="font-size:11.5px;line-height:1.45;">${measureParts.join('<br>')}</div>` : '<span style="color:#94a3b8;">-</span>';

                // Kolom Kondisi / Klasifikasi / Umur & Keterangan Tally Sheet
                let condCellHtml = `<span class="status-badge" style="${r.badgeStyle}">${r.condition}</span>`;
                let detailCellHtml = `<small style="color:#475569;display:inline-block;max-width:190px;white-space:normal;word-break:break-word;">${r.details || '-'}</small>`;
                if (subLower === 'satwa') {
                    condCellHtml = `<span class="status-badge" style="background:#e0f2fe;color:#0369a1;">Umur: ${r.condition}</span>`;
                    const detStr = String(r.details || '');
                    const fm = detStr.match(/Frekuensi:\s*([^|]+)/i);
                    const pm = detStr.match(/Perjumpaan:\s*([^|]+)/i);
                    if (fm || pm) {
                        detailCellHtml = `<div style="font-size:11px;line-height:1.45;white-space:nowrap;">`
                            + (fm ? `<div>Frek: <b>${fm[1].trim()}</b></div>` : '')
                            + (pm ? `<div>Jumpa: <b>${pm[1].trim()}</b></div>` : '')
                            + `</div>`;
                    }
                } else if (subLower === 'regenerasi alam') {
                    condCellHtml = `<span class="status-badge" style="background:#ccfbf1;color:#0f766e;">${r.condition}</span>`;
                    if (r.details) {
                        detailCellHtml = `<span style="background:#f1f5f9;color:#334155;padding:2px 7px;border-radius:6px;font-size:11px;font-weight:600;">Sifat: ${r.details}</span>`;
                    }
                }

                // ID Tampilan
                let idCell = '';
                if (r.source_table === 'monitoring') {
                    idCell = `<b>#M-${r.raw_id || r.id}</b><br><small style="color:#666;" title="Bibit Asal #G-${r.geotag_id}">Bibit: #${r.geotag_id}</small>`;
                } else {
                    idCell = `<b>#G-${r.raw_id || r.id}</b>`;
                }

                const compositeVal = r.composite_id || (r.source_table === 'monitoring' ? 'm_' + (r.raw_id || r.id) : 'g_' + (r.raw_id || r.id));

                tbody.insertAdjacentHTML('beforeend', `
                    <tr>
                        <td><input type="checkbox" name="selected_ids[]" value="${compositeVal}"></td>
                        <td>${r.no}</td>
                        <td>${img}</td>
                        <td>${idCell}</td>
                        <td>${typeBadge}</td>
                        <td>${qrCell}</td>
                        <td><b>${r.itemType}</b></td>
                        <td>${measureCell}</td>
                        <td><small>${r.officers}</small></td>
                        <td>${r.locationName}</td>
                        <td><small style="font-family:monospace;">${r.lat}<br>${r.lng}</small></td>
                        <td>${r.date}</td>
                        <td>${condCellHtml}</td>
                        <td>${detailCellHtml}</td>
                        <td align="right" style="white-space:nowrap;">
                            <button type="button" onclick="printQrForGeotag(${qrTarget})" class="btn btn-w" style="background:#8e44ad;padding:6px 9px;" title="Cetak Ulang QR Code"><i class="fas fa-qrcode"></i></button>
                            <button type="button" onclick="viewDetail(${safe})" class="btn btn-i"><i class="fas fa-eye"></i></button>
                            <a href="?${qp.toString()}" class="btn btn-b"><i class="fas fa-edit"></i></a>
                            <button type="button" onclick="confirmDel('${compositeVal}')" class="btn btn-d"><i class="fas fa-trash"></i></button>
                        </td>
                    </tr>
                `);
            });
        }

        function switchAdminModeTab(modeVal) {
            const sel = document.getElementById('entryTypeFilter');
            if (sel) sel.value = modeVal;
            syncModeTabsAndLoad(modeVal);
        }

        function syncModeTabsAndLoad(modeVal) {
            const styles = {
                all: { active: ['#1E293B', '#fff'], idle: ['#fff', '#334155'] },
                penanaman: { active: ['#2E7D32', '#fff'], idle: ['#E8F5E9', '#2E7D32'] },
                pemantauan: { active: ['#6A1B9A', '#fff'], idle: ['#F3E5F5', '#6A1B9A'] },
                penilaian: { active: ['#D97706', '#fff'], idle: ['#FEF3C7', '#B45309'] }
            };
            document.querySelectorAll('.mode-tab-btn').forEach(btn => {
                const m = btn.getAttribute('data-mode');
                const pair = (m === modeVal) ? styles[m].active : styles[m].idle;
                btn.style.background = pair[0];
                btn.style.color = pair[1];
            });
            if (typeof loadGeotagsData === 'function') {
                loadGeotagsData(1);
            }
        }

        function renderPagination(pg) {
            const container = document.getElementById('jsPagination');
            container.innerHTML = '';
            if (pg.total_pages <= 1) return;
            let html = (pg.current_page > 1) ? `<a onclick="loadGeotagsData(${pg.current_page - 1})">&laquo; Prev</a>` : `<a class="disabled">&laquo; Prev</a>`;
            html += `<a class="active">${pg.current_page} / ${pg.total_pages}</a>`;
            html += (pg.current_page < pg.total_pages) ? `<a onclick="loadGeotagsData(${pg.current_page + 1})">Next &raquo;</a>` : `<a class="disabled">Next &raquo;</a>`;
            container.innerHTML = html;
        }

        // Helpers Form
        function injectFiltersToForm(fid) {
            const f = document.getElementById(fid);
            if (!f) return;
            f.querySelectorAll('.dynamic-ret').forEach(el => el.remove());
            new URLSearchParams(window.location.search).forEach((v, k) => {
                if (['search', 'page', 'condition', 'start_date', 'end_date', 'locationName', 'itemType', 'projectId'].includes(k)) {
                    const i = document.createElement('input'); i.type = 'hidden'; i.name = 'ret_' + k; i.value = v; i.className = 'dynamic-ret'; f.appendChild(i);
                }
            });
        }

        function confirmDel(id) {
            Swal.fire({ title: 'Hapus?', icon: 'warning', showCancelButton: true, confirmButtonColor: '#d33' }).then(r => {
                if (r.isConfirmed) {
                    document.getElementById('delId').value = id; injectFiltersToForm('delForm'); document.getElementById('delForm').submit();
                }
            });
        }

        function submitPrintQr(qrIds, projectId, groupId) {
            var form = document.createElement('form');
            form.target = '_blank';
            form.method = 'POST';
            form.action = 'print_qr.php';
            
            var inputIds = document.createElement('input'); inputIds.type = 'hidden'; inputIds.name = 'qr_ids_json'; inputIds.value = JSON.stringify(qrIds);
            var inputPid = document.createElement('input'); inputPid.type = 'hidden'; inputPid.name = 'qr_projectId'; inputPid.value = projectId;
            form.appendChild(inputIds); form.appendChild(inputPid);
            if (groupId) {
                var inputGrp = document.createElement('input'); inputGrp.type = 'hidden'; inputGrp.name = 'qr_groupId'; inputGrp.value = groupId;
                form.appendChild(inputGrp);
            }
            document.body.appendChild(form); form.submit();
        }

        function generateBlanko(projectId) {
            Swal.fire({
                title: 'Generate QR Blanko 4×4 cm',
                text: 'Berapa banyak QR Blanko yang ingin digenerate untuk Group / Project ini?',
                input: 'number',
                inputValue: 50,
                inputAttributes: { min: 1, max: 10000, step: 1 },
                showCancelButton: true,
                confirmButtonText: 'Generate & Cetak 4×4 cm',
                showLoaderOnConfirm: true,
                preConfirm: (count) => {
                    if (!count || count <= 0) { Swal.showValidationMessage('Jumlah harus lebih dari 0'); return false; }
                    const formData = new FormData();
                    formData.append('generate_blanko', '1');
                    formData.append('projectId', projectId);
                    formData.append('blanko_count', count);
                    formData.append('ajax', '1');
                    formData.append('csrf_token', '<?= $_SESSION['csrf_token'] ?>');
                    
                    return fetch('actions.php', {
                        method: 'POST',
                        body: formData
                    })
                    .then(response => response.json())
                    .then(data => {
                        if (!data.success) throw new Error(data.message || 'Gagal generate blanko');
                        return data;
                    })
                    .catch(error => {
                        Swal.showValidationMessage(`Request failed: ${error}`);
                    });
                },
                allowOutsideClick: () => !Swal.isLoading()
            }).then(r => {
                if (r.isConfirmed && r.value.success) {
                    Swal.fire('Berhasil!', r.value.message, 'success');
                    submitPrintQr(r.value.qr_ids, r.value.projectId, r.value.groupId || '');
                }
            });
        }

        function generateBlankoByGroup(groupId, groupName, defaultProjectId) {
            Swal.fire({
                title: 'QR Blanko 4×4 cm — ' + groupName,
                html: `<div style="font-size:13px;color:#475569;margin-bottom:10px;">QR Blanko akan terikat secara global ke Group Project <b>${groupName}</b> dan siap dipakai di lokasi &amp; project mana pun di dalam grup ini.</div>`,
                input: 'number',
                inputValue: 50,
                inputAttributes: { min: 1, max: 10000, step: 1 },
                showCancelButton: true,
                confirmButtonText: 'Generate & Cetak 4×4 cm',
                showLoaderOnConfirm: true,
                preConfirm: (count) => {
                    if (!count || count <= 0) { Swal.showValidationMessage('Jumlah harus lebih dari 0'); return false; }
                    const formData = new FormData();
                    formData.append('generate_blanko', '1');
                    formData.append('projectId', '0');
                    formData.append('groupId', groupId);
                    formData.append('blanko_count', count);
                    formData.append('ajax', '1');
                    formData.append('csrf_token', '<?= $_SESSION['csrf_token'] ?>');

                    return fetch('actions.php', {
                        method: 'POST',
                        body: formData
                    })
                    .then(response => response.json())
                    .then(data => {
                        if (!data.success) throw new Error(data.message || 'Gagal generate blanko');
                        return data;
                    })
                    .catch(error => {
                        Swal.showValidationMessage(`Request failed: ${error}`);
                    });
                },
                allowOutsideClick: () => !Swal.isLoading()
            }).then(r => {
                if (r.isConfirmed && r.value.success) {
                    Swal.fire('Berhasil!', r.value.message, 'success');
                    submitPrintQr(r.value.qr_ids, r.value.projectId || 0, r.value.groupId || groupId);
                }
            });
        }

        function generateBlankoGlobal() {
            var groupOptions = `<option value="">-- Pilih Group Project --</option>`;
            <?php if (!empty($project_groups)): foreach ($project_groups as $pg): ?>
                groupOptions += `<option value="<?= (int)$pg['id'] ?>"><?= htmlspecialchars($pg['name']) ?></option>`;
            <?php endforeach; endif; ?>

            Swal.fire({
                title: 'Buat QR Blanko 4×4 cm (Per Group Project)',
                html: `
                    <div style="font-size:12.5px;color:#475569;margin-bottom:10px;">QR bersifat <b>Global di dalam Group Project</b>: siap dipakai di lokasi mana pun &amp; diinputkan pada project mana pun dalam grup tersebut.</div>
                    <select id="swal-group" class="swal2-select" style="width:85%; max-width:85%; font-size:14px; margin-bottom:10px; display:inline-block;">
                        ${groupOptions}
                    </select>
                    <input type="number" id="swal-count" class="swal2-input" placeholder="Jumlah Label 4×4 cm (mis. 50)" value="50" min="1" max="10000" style="width:85%; max-width:85%; margin:0 auto; display:block;">
                `,
                showCancelButton: true,
                confirmButtonText: 'Generate & Cetak 4×4 cm',
                showLoaderOnConfirm: true,
                preConfirm: () => {
                    const groupId = document.getElementById('swal-group').value;
                    const count = document.getElementById('swal-count').value;
                    if (!groupId) { Swal.showValidationMessage('Silakan pilih Group Project terlebih dahulu'); return false; }
                    if (!count || count <= 0) { Swal.showValidationMessage('Jumlah harus lebih dari 0'); return false; }
                    
                    const formData = new FormData();
                    formData.append('generate_blanko', '1');
                    formData.append('projectId', '0');
                    formData.append('groupId', groupId);
                    formData.append('blanko_count', count);
                    formData.append('ajax', '1');
                    formData.append('csrf_token', '<?= $_SESSION['csrf_token'] ?>');
                    
                    return fetch('actions.php', {
                        method: 'POST',
                        body: formData
                    })
                    .then(response => response.json())
                    .then(data => {
                        if (!data.success) throw new Error(data.message || 'Gagal generate blanko');
                        return data;
                    })
                    .catch(error => {
                        Swal.showValidationMessage(`Request failed: ${error}`);
                    });
                },
                allowOutsideClick: () => !Swal.isLoading()
            }).then(r => {
                if (r.isConfirmed && r.value.success) {
                    Swal.fire('Berhasil!', r.value.message, 'success');
                    submitPrintQr(r.value.qr_ids, r.value.projectId || 0, r.value.groupId || '');
                }
            });
        }

        function confirmBulk() {
            var actionType = document.querySelector('select[name="bulk_action_type"]').value;
            if (actionType == '') { Swal.fire('Pilih aksi dulu'); return; }
            
            if (actionType == 'print_qr') {
                var selectedIds = [];
                var checkboxes = document.querySelectorAll('input[name="selected_ids[]"]:checked');
                checkboxes.forEach(function(cb) { selectedIds.push(cb.value); });
                if (selectedIds.length === 0) { Swal.fire('Pilih minimal 1 data'); return; }
                
                var form = document.createElement('form');
                form.target = '_blank';
                form.method = 'POST';
                form.action = 'print_qr.php';
                selectedIds.forEach(function(id) {
                    var input = document.createElement('input'); input.type = 'hidden'; input.name = 'qr_ids[]'; input.value = id;
                    form.appendChild(input);
                });
                document.body.appendChild(form); form.submit(); document.body.removeChild(form);
                return;
            }

            if (actionType == 'export_selected_projects') {
                var checkedProj = document.querySelectorAll('input[name="selected_ids[]"]:checked');
                if (checkedProj.length === 0) { Swal.fire('Pilih minimal 1 project'); return; }
                injectFiltersToForm('bulkForm');
                document.getElementById('realBulkBtn').click();
                return;
            }

            if (actionType == 'copy_share_projects') {
                var checkedBoxes = document.querySelectorAll('input[name="selected_ids[]"]:checked');
                if (checkedBoxes.length === 0) { Swal.fire('Pilih minimal 1 project'); return; }
                var lines = ['*Daftar Project SeedLoc (' + checkedBoxes.length + ' Project)*', ''];
                checkedBoxes.forEach(function(cb, idx) {
                    var tr = cb.closest('tr');
                    if (!tr) return;
                    var tds = tr.querySelectorAll('td');
                    var pid = (tds[1] ? tds[1].innerText.trim() : '#' + cb.value);
                    var grp = (tds[2] ? tds[2].innerText.trim() : '-');
                    var act = (tds[3] ? tds[3].innerText.trim() : '-');
                    var loc = (tds[4] ? tds[4].innerText.trim() : '-');
                    var ofc = (tds[5] ? tds[5].innerText.trim() : '-');
                    lines.push((idx + 1) + '. *' + pid + '* - ' + act + '\n   Grup: ' + grp + ' | Lokasi: ' + loc + ' | Petugas: ' + ofc);
                });
                var shareText = lines.join('\n');
                if (navigator.clipboard && navigator.clipboard.writeText) {
                    navigator.clipboard.writeText(shareText).catch(function(){});
                }
                Swal.fire({
                    icon: 'success',
                    title: 'Siap Dibagikan!',
                    html: '<div style="text-align:left; font-size:12.5px; max-height:220px; overflow-y:auto; background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:10px; white-space:pre-wrap;">' + shareText.replace(/</g, '&lt;') + '</div><div style="margin-top:8px; font-size:12px; color:#16a34a;">Teks sudah disalin ke clipboard.</div>',
                    showCancelButton: true,
                    confirmButtonText: '<i class="fab fa-whatsapp"></i> Share ke WhatsApp',
                    confirmButtonColor: '#16a34a',
                    cancelButtonText: 'Tutup'
                }).then(function(res) {
                    if (res.isConfirmed) {
                        window.open('https://wa.me/?text=' + encodeURIComponent(shareText), '_blank');
                    }
                });
                return;
            }

            Swal.fire({ title: 'Proses Massal?', icon: 'warning', showCancelButton: true }).then(r => {
                if (r.isConfirmed) {
                    injectFiltersToForm('bulkForm'); document.getElementById('realBulkBtn').click();
                }
            });
        }

        // Helper Cetak Ulang QR Geotag (otomatis buka print_qr.php di tab baru)
        function printQrForGeotag(geotagId) {
            const form = document.createElement('form');
            form.method = 'POST';
            form.action = 'print_qr.php';
            form.target = '_blank';
            
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'qr_ids[]';
            input.value = geotagId;
            form.appendChild(input);

            document.body.appendChild(form);
            form.submit();
            document.body.removeChild(form);
        }

        // VIEW DETAIL MODAL
        function viewDetail(data) {
            var photoUrl = data.photoPath ? (data.photoPath.startsWith('http') ? data.photoPath : '<?= $photo_base_url ?>' + data.photoPath) : '';
            var badgeStyle = (data.condition === 'Hidup' || data.condition === 'Baik') ? 'background:#e8f5e9;color:#2E7D32;' : ((data.condition === 'Merana') ? 'background:#fff3cd;color:#856404;' : 'background:#ffebee;color:#c62828;');

            var isMonitoring = (data.source_table === 'monitoring' || data.activityMode === 'pemantauan' || data.entry_type === 'Monitoring' || data.entry_type === 'Pemantauan');
            var isPenilaian = (data.activityMode === 'penilaian' || data.entry_type === 'Penilaian');
            var entryBadge = isPenilaian
                ? '<span style="background:#fef3c7;color:#b45309;padding:4px 10px;border-radius:12px;font-size:12px;font-weight:bold;border:1px solid #fcd34d;"><i class="fas fa-award"></i> Mode 3: Penilaian</span>'
                : (isMonitoring
                    ? '<span style="background:#f3e5f5;color:#6a1b9a;padding:4px 10px;border-radius:12px;font-size:12px;font-weight:bold;border:1px solid #e1bee7;"><i class="fas fa-clipboard-check"></i> Mode 2: Pemantauan</span>'
                    : '<span style="background:#e8f5e9;color:#2e7d32;padding:4px 10px;border-radius:12px;font-size:12px;font-weight:bold;border:1px solid #c8e6c9;"><i class="fas fa-seedling"></i> Mode 1: Penanaman</span>');
            var plotRowHtml = (data.plotNumber && String(data.plotNumber).trim() !== '')
                ? `<tr style="border-bottom:1px solid #eee;"><td style="padding:10px 0; color:#555;"><b><i class="fas fa-th-large" style="width:20px; text-align:center; color:#0284C7;"></i> Nomor Plot</b></td><td style="padding:10px 0;"><b>Plot ${data.plotNumber}</b>${data.subType ? ' &bull; ' + data.subType : ''}${data.countQty != null ? ' (' + data.countQty + ')' : ''}</td></tr>`
                : (data.subType ? `<tr style="border-bottom:1px solid #eee;"><td style="padding:10px 0; color:#555;"><b><i class="fas fa-list-ul" style="width:20px; text-align:center; color:#0284C7;"></i> Sub-Tipe / Fase</b></td><td style="padding:10px 0;">${data.subType}${data.countQty != null ? ' (' + data.countQty + ')' : ''}</td></tr>` : '');

            var qrTargetId = data.qrId || data.effectiveQrId || data.geotag_id || data.id;
            var qrText = qrTargetId 
                ? `<span style="font-weight:bold;color:#2E7D32;font-size:15px;"><i class="fas fa-qrcode"></i> #${qrTargetId}</span> <button type="button" onclick="printQrForGeotag(${qrTargetId})" class="btn btn-w" style="background:#2E7D32;padding:4px 10px;font-size:12px;margin-left:10px;"><i class="fas fa-print"></i> Cetak Ulang QR</button>`
                : `<button type="button" onclick="printQrForGeotag(${data.id})" class="btn btn-w" style="background:#8e44ad;padding:4px 10px;font-size:12px;"><i class="fas fa-qrcode"></i> Buat & Cetak QR</button>`;

            var displayId = data.display_id || (isMonitoring ? ('#M-' + (data.raw_id || data.id)) : ('#G-' + (data.raw_id || data.id)));
            var parentGeotagRow = isMonitoring ? `
                <tr style="border-bottom:1px solid #eee;">
                    <td style="padding:10px 0; color:#555;"><b><i class="fas fa-tree" style="width:20px; text-align:center; color:#2E7D32;"></i> ID Bibit Asal</b></td>
                    <td style="padding:10px 0;"><b>#G-${data.geotag_id}</b> (Data Penanaman Awal)</td>
                </tr>` : '';

            var subLower = String(data.subType || '').toLowerCase();
            var measureRows = '';
            if (data.heightCm != null && data.heightCm !== '') {
                measureRows += `<tr style="border-bottom:1px solid #eee;"><td style="padding:10px 0; color:#555;"><b><i class="fas fa-arrows-alt-v" style="width:20px; text-align:center; color:#0f766e;"></i> Tinggi</b></td><td style="padding:10px 0;"><b>${data.heightCm} cm</b></td></tr>`;
            }
            if (data.diameterCm != null && data.diameterCm !== '') {
                measureRows += `<tr style="border-bottom:1px solid #eee;"><td style="padding:10px 0; color:#555;"><b><i class="fas fa-ruler-horizontal" style="width:20px; text-align:center; color:#0f766e;"></i> Diameter</b></td><td style="padding:10px 0;"><b>${data.diameterCm} mm</b></td></tr>`;
            }
            if (data.countQty != null && data.countQty !== '') {
                measureRows += `<tr style="border-bottom:1px solid #eee;"><td style="padding:10px 0; color:#555;"><b><i class="fas fa-hashtag" style="width:20px; text-align:center; color:#0f766e;"></i> Jumlah Individu</b></td><td style="padding:10px 0;"><b>${data.countQty} individu</b></td></tr>`;
            }

            var condAndDetailRows = '';
            if (subLower === 'satwa') {
                var detS = String(data.details || '');
                var fmD = detS.match(/Frekuensi:\s*([^|]+)/i);
                var pmD = detS.match(/Perjumpaan:\s*([^|]+)/i);
                condAndDetailRows = `
                    <tr style="border-bottom:1px solid #eee;"><td style="padding:10px 0; color:#555;"><b><i class="fas fa-paw" style="width:20px; text-align:center; color:#0369a1;"></i> Umur Satwa</b></td><td style="padding:10px 0;"><span style="padding:5px 10px; border-radius:4px; font-size:12px; font-weight:bold; background:#e0f2fe; color:#0369a1;">${data.condition}</span></td></tr>
                    <tr style="border-bottom:1px solid #eee;"><td style="padding:10px 0; color:#555;"><b><i class="fas fa-redo" style="width:20px; text-align:center;"></i> Frekuensi Kehadiran</b></td><td style="padding:10px 0;"><b>${fmD ? fmD[1].trim() : '-'}</b></td></tr>
                    <tr style="border-bottom:1px solid #eee;"><td style="padding:10px 0; color:#555;"><b><i class="fas fa-eye" style="width:20px; text-align:center;"></i> Keterangan Perjumpaan</b></td><td style="padding:10px 0;"><b>${pmD ? pmD[1].trim() : (data.details || '-')}</b></td></tr>`;
            } else if (subLower === 'regenerasi alam') {
                condAndDetailRows = `
                    <tr style="border-bottom:1px solid #eee;"><td style="padding:10px 0; color:#555;"><b><i class="fas fa-seedling" style="width:20px; text-align:center; color:#0f766e;"></i> Klasifikasi Pertumbuhan</b></td><td style="padding:10px 0;"><span style="padding:5px 10px; border-radius:4px; font-size:12px; font-weight:bold; background:#ccfbf1; color:#0f766e;">${data.condition}</span></td></tr>
                    <tr style="border-bottom:1px solid #eee;"><td style="padding:10px 0; color:#555;"><b><i class="fas fa-tags" style="width:20px; text-align:center;"></i> Sifat Jenis</b></td><td style="padding:10px 0;"><b>${data.details || '-'}</b></td></tr>`;
            } else {
                condAndDetailRows = `
                    <tr style="border-bottom:1px solid #eee;"><td style="padding:10px 0; color:#555;"><b><i class="fas fa-heartbeat" style="width:20px; text-align:center;"></i> Kondisi</b></td><td style="padding:10px 0;"><span style="padding:5px 10px; border-radius:4px; font-size:12px; font-weight:bold; ${badgeStyle}">${data.condition}</span></td></tr>
                    <tr><td style="padding:10px 0; color:#555;"><b><i class="fas fa-info-circle" style="width:20px; text-align:center;"></i> Keterangan</b></td><td style="padding:10px 0;">${data.details || '-'}</td></tr>`;
            }

            // DIBERI LAZY LOADING DISINI JUGA
            var html = `
                <div style="text-align:center;margin-bottom:15px;">
                    ${photoUrl ? `<img src="${photoUrl}" loading="lazy" style="max-width:100%;max-height:280px;border-radius:8px;box-shadow:0 4px 10px rgba(0,0,0,0.15); cursor:pointer; background:#eee;" onclick="Swal.fire({imageUrl: '${photoUrl}', imageAlt: 'Foto Geotag', showConfirmButton: false, width: 'auto', background: 'transparent'})">` : '<div style="padding:30px;background:#f5f5f5;border-radius:8px;color:#888;"><i class="fas fa-image fa-3x" style="color:#ddd;margin-bottom:10px;display:block;"></i>Tidak Ada Foto</div>'}
                </div>
                <div style="text-align:left;">
                    <table style="width:100%; border-collapse: collapse; font-size:14px;">
                        <tr style="border-bottom:1px solid #eee;"><td style="padding:10px 0; width:38%; color:#555;"><b><i class="fas fa-tag" style="width:20px; text-align:center;"></i> Tipe Entri</b></td><td style="padding:10px 0;">${entryBadge}</td></tr>
                        <tr style="border-bottom:1px solid #eee;"><td style="padding:10px 0; color:#555;"><b><i class="fas fa-hashtag" style="width:20px; text-align:center;"></i> ID Entri</b></td><td style="padding:10px 0;"><b>${displayId}</b> (Project #${data.projectId || '-'})</td></tr>
                        ${plotRowHtml}
                        ${parentGeotagRow}
                        <tr style="border-bottom:1px solid #eee;"><td style="padding:10px 0; color:#555;"><b><i class="fas fa-qrcode" style="width:20px; text-align:center; color:#8e44ad;"></i> QR Code</b></td><td style="padding:10px 0;">${qrText}</td></tr>
                        <tr style="border-bottom:1px solid #eee;"><td style="padding:10px 0; color:#555;"><b><i class="fas fa-leaf" style="width:20px; text-align:center; color:#2E7D32;"></i> Jenis / Spesies</b></td><td style="padding:10px 0; font-weight:bold; font-size:15px;">${data.itemType}</td></tr>
                        ${measureRows}
                        <tr style="border-bottom:1px solid #eee;"><td style="padding:10px 0; color:#555;"><b><i class="fas fa-user-tag" style="width:20px; text-align:center; color:#1976d2;"></i> Petugas</b></td><td style="padding:10px 0;">${data.officers || '-'}</td></tr>
                        <tr style="border-bottom:1px solid #eee;"><td style="padding:10px 0; color:#555;"><b><i class="fas fa-map-marker-alt" style="width:20px; text-align:center; color:#d32f2f;"></i> Lokasi</b></td><td style="padding:10px 0;">${data.locationName}</td></tr>
                        <tr style="border-bottom:1px solid #eee;"><td style="padding:10px 0; color:#555;"><b><i class="fas fa-globe" style="width:20px; text-align:center;"></i> Koordinat</b></td><td style="padding:10px 0; font-family:monospace;">${data.latitude}, ${data.longitude}</td></tr>
                        <tr style="border-bottom:1px solid #eee;"><td style="padding:10px 0; color:#555;"><b><i class="far fa-clock" style="width:20px; text-align:center;"></i> Waktu Sesi</b></td><td style="padding:10px 0;">${data.timestamp}</td></tr>
                        ${condAndDetailRows}
                    </table>
                </div>`;

            Swal.fire({
                title: isMonitoring ? 'Detail Monitoring PUP' : 'Detail Penanaman Awal',
                html: html,
                showCloseButton: true,
                showConfirmButton: false,
                width: '520px'
            });
        }

        document.addEventListener("DOMContentLoaded", function () {
            // Nav Interceptor
            document.querySelectorAll('.nav a, .btn-d[href^="?action="]').forEach(l => {
                l.addEventListener('click', function (e) {
                    if (this.href.includes('logout') || this.getAttribute('href').startsWith('javascript')) return;
                    e.preventDefault();
                    const t = new URL(this.href, location.origin);
                    new URLSearchParams(location.search).forEach((v, k) => { if (!t.searchParams.has(k)) t.searchParams.append(k, v); });
                    if (new URLSearchParams(location.search).get('action') !== t.searchParams.get('action')) t.searchParams.delete('page');
                    location.href = t.pathname + '?' + t.searchParams.toString();
                });
            });

            // Initial Load Geotags
            const urlParams = new URLSearchParams(location.search);
            if (urlParams.get('action') === 'list' && urlParams.get('table') === 'geotags') {
                loadGeotagsData(urlParams.get('page') || 1);
                const f = document.getElementById('filterForm');
                if (f) f.addEventListener('submit', e => { e.preventDefault(); loadGeotagsData(1); });
            }
        });
    </script>

    <?php
    // Data pendukung untuk Modal Mass Create Project
    $mcAllGroups = [];
    $mcNextProjectId = 101;
    $mcLocByGroup = [0 => $locations_list ?? []];
    try {
        $mcAllGroups = $pdo->query("SELECT id, name FROM project_groups ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
        $maxPidRow = $pdo->query("SELECT MAX(projectId) FROM projects")->fetchColumn();
        if ($maxPidRow && (int)$maxPidRow > 0) {
            $mcNextProjectId = (int)$maxPidRow + 1;
        }
        $stMcLoc = $pdo->query("SELECT groupId, name FROM santi_metadata WHERE type = 'locations' ORDER BY id ASC");
        while ($lr = $stMcLoc->fetch(PDO::FETCH_ASSOC)) {
            $gk = (int)$lr['groupId'];
            if (!isset($mcLocByGroup[$gk])) $mcLocByGroup[$gk] = [];
            if (!in_array($lr['name'], $mcLocByGroup[$gk], true)) {
                $mcLocByGroup[$gk][] = $lr['name'];
            }
            if (!in_array($lr['name'], $mcLocByGroup[0], true)) {
                $mcLocByGroup[0][] = $lr['name'];
            }
        }
    } catch (Exception $e) {}
    ?>

    <!-- MODAL MASS CREATE PROJECT -->
    <div id="massCreateProjectModal" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.65); z-index:9999; overflow-y:auto; padding:24px 15px;">
        <div style="background:#fff; max-width:1120px; margin:15px auto; border-radius:14px; box-shadow:0 20px 50px rgba(0,0,0,0.25); overflow:hidden; border:1px solid #E2E8F0;">
            <!-- Header -->
            <div style="background:linear-gradient(135deg, #1E3A8A, #2563EB); color:#fff; padding:18px 24px; display:flex; justify-content:space-between; align-items:center;">
                <div>
                    <h3 style="margin:0; font-size:18px; display:flex; align-items:center; gap:10px;">
                        <i class="fas fa-layer-group"></i> Mass Create Project (Buat Banyak Project Sekaligus)
                    </h3>
                    <p style="margin:4px 0 0 0; font-size:12.5px; opacity:0.9;">
                        Buat puluhan Project sekaligus dengan Tabel Multi-Baris, Generator Lokasi/Petugas, atau Copy-Paste dari Excel/CSV.
                    </p>
                </div>
                <button type="button" onclick="closeMassCreateProjectModal()" style="background:rgba(255,255,255,0.18); border:none; color:#fff; width:34px; height:34px; border-radius:8px; cursor:pointer; font-size:16px;">
                    <i class="fas fa-times"></i>
                </button>
            </div>

            <form method="POST" action="index.php?action=list&table=projects" id="massCreateProjectForm" onsubmit="return submitMassCreateProjects(event)">
                <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                <input type="hidden" name="mass_create_projects" value="1">
                <input type="hidden" name="projects_json" id="mcProjectsJsonInput" value="">
                <input type="hidden" name="redirect_to" id="mcRedirectToInput" value="?action=list&table=projects">

                <div style="padding:20px 24px;">
                    <!-- Pengaturan Global (Grup, Konflik ID, Sync SANTI) -->
                    <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(260px, 1fr)); gap:15px; background:#F8FAFC; border:1px solid #E2E8F0; border-radius:10px; padding:15px; margin-bottom:18px;">
                        <div>
                            <label style="font-size:12.5px; font-weight:700; color:#1E293B; display:block; margin-bottom:6px;">
                                <i class="fas fa-folder-tree" style="color:#2563EB;"></i> Target Group Project
                            </label>
                            <select name="groupId" id="mcGroupSelect" style="width:100%; margin:0; padding:9px 12px; font-size:13px;" onchange="onMcGroupChange(this.value)">
                                <option value="">-- Tanpa Grup (Unassigned) --</option>
                                <option value="__new__" style="font-weight:bold; color:#2563EB;">+ Buat Group Project Baru Sekaligus...</option>
                                <?php foreach ($mcAllGroups as $mg): ?>
                                    <option value="<?= $mg['id'] ?>" <?= ($global_group_filter == $mg['id']) ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($mg['name']) ?> (ID: <?= $mg['id'] ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <div id="mcNewGroupBox" style="display:none; margin-top:8px; background:#EFF6FF; padding:10px; border-radius:8px; border:1px dashed #93C5FD;">
                                <input type="text" name="new_group_name" id="mcNewGroupName" placeholder="Nama Group Project Baru (Wajib)" style="width:100%; margin:0 0 6px 0; padding:7px 10px; font-size:12.5px;">
                                <input type="text" name="new_group_desc" placeholder="Deskripsi Grup (Opsional)" style="width:100%; margin:0; padding:7px 10px; font-size:12.5px;">
                            </div>
                        </div>

                        <div>
                            <label style="font-size:12.5px; font-weight:700; color:#1E293B; display:block; margin-bottom:6px;">
                                <i class="fas fa-shield-alt" style="color:#D97706;"></i> Jika ID Project Sudah Terpakai
                            </label>
                            <select name="conflict_mode" id="mcConflictMode" style="width:100%; margin:0; padding:9px 12px; font-size:13px;">
                                <option value="auto_increment" selected>Cari ID Project Kosong Berikutnya Otomatis (Aman)</option>
                                <option value="update">Update / Timpa Data Project dengan ID yang Sama</option>
                                <option value="skip">Lewati (Skip) Baris yang ID-nya Sudah Ada</option>
                            </select>
                            <label style="display:flex; align-items:center; gap:7px; margin-top:9px; font-size:12px; color:#334155; cursor:pointer; font-weight:500;">
                                <input type="checkbox" name="sync_santi_locations" value="1" checked style="width:auto; margin:0;">
                                Otomatis daftarkan lokasi baru ke Daftar Lokasi SANTI Grup ini
                            </label>
                        </div>

                        <div>
                            <label style="font-size:12.5px; font-weight:700; color:#1E293B; display:block; margin-bottom:6px;">
                                <i class="fas fa-sliders-h" style="color:#10B981;"></i> Nilai Default Cepat (Opsional)
                            </label>
                            <div style="display:flex; gap:6px; margin-bottom:6px;">
                                <input type="text" id="mcDefaultActivity" placeholder="Default Nama Kegiatan (mis: Rehab DAS 2026)" style="flex:1; margin:0; padding:7px 10px; font-size:12.5px;">
                                <button type="button" class="btn-d" onclick="applyMcDefaults('activity')" style="background:#475569; padding:6px 10px; font-size:11.5px; white-space:nowrap;" title="Terapkan ke semua baris di tabel">Isi Semua</button>
                            </div>
                            <div style="display:flex; gap:6px;">
                                <input type="text" id="mcDefaultOfficers" placeholder="Default Petugas (mis: Budi, Andi)" style="flex:1; margin:0; padding:7px 10px; font-size:12.5px;">
                                <button type="button" class="btn-d" onclick="applyMcDefaults('officers')" style="background:#475569; padding:6px 10px; font-size:11.5px; white-space:nowrap;" title="Terapkan ke semua baris di tabel">Isi Semua</button>
                            </div>
                        </div>
                    </div>

                    <!-- Mode Tabs -->
                    <div style="display:flex; gap:8px; border-bottom:2px solid #E2E8F0; margin-bottom:16px; flex-wrap:wrap;">
                        <button type="button" id="mcTabBtn_table" onclick="switchMcTab('table')" style="padding:10px 18px; border:none; border-bottom:3px solid #2563EB; background:#EFF6FF; color:#1D4ED8; font-weight:700; font-size:13px; cursor:pointer; border-radius:8px 8px 0 0;">
                            <i class="fas fa-table"></i> 1. Tabel Multi-Baris (<span id="mcRowCountBadge">0</span> baris)
                        </button>
                        <button type="button" id="mcTabBtn_generator" onclick="switchMcTab('generator')" style="padding:10px 18px; border:none; border-bottom:3px solid transparent; background:transparent; color:#64748B; font-weight:600; font-size:13px; cursor:pointer; border-radius:8px 8px 0 0;">
                            <i class="fas fa-magic"></i> 2. Generator Cepat (Dari Daftar Lokasi / Tim)
                        </button>
                        <button type="button" id="mcTabBtn_csv" onclick="switchMcTab('csv')" style="padding:10px 18px; border:none; border-bottom:3px solid transparent; background:transparent; color:#64748B; font-weight:600; font-size:13px; cursor:pointer; border-radius:8px 8px 0 0;">
                            <i class="fas fa-file-excel"></i> 3. Copy-Paste Excel / CSV
                        </button>
                    </div>

                    <!-- TAB 1: TABEL MULTI-BARIS -->
                    <div id="mcTabContent_table">
                        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:12px;">
                            <div style="display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
                                <button type="button" class="btn-d" onclick="addMcRows(1)" style="background:#2E7D32; padding:7px 12px; font-size:12.5px;">
                                    <i class="fas fa-plus"></i> +1 Baris
                                </button>
                                <button type="button" class="btn-d" onclick="addMcRows(5)" style="background:#15803D; padding:7px 12px; font-size:12.5px;">
                                    <i class="fas fa-plus-circle"></i> +5 Baris
                                </button>
                                <button type="button" class="btn-d" onclick="addMcRows(10)" style="background:#166534; padding:7px 12px; font-size:12.5px;">
                                    <i class="fas fa-layer-group"></i> +10 Baris
                                </button>
                                <button type="button" class="btn-d" onclick="fillMcFromSantiLocations()" style="background:#2563EB; padding:7px 13px; font-size:12.5px;" title="Buat 1 Project untuk setiap Lokasi SANTI yang terdaftar di Grup ini">
                                    <i class="fas fa-map-marked-alt"></i> Isi Otomatis dari Semua Lokasi SANTI Grup Ini
                                </button>
                            </div>
                            <div style="display:flex; gap:8px; align-items:center;">
                                <span style="font-size:12px; color:#64748B;">Mulai ID:</span>
                                <input type="number" id="mcStartIdInput" value="<?= $mcNextProjectId ?>" style="width:90px; margin:0; padding:6px 8px; font-size:12.5px; font-weight:700;" onchange="renumberMcProjectIds(this.value)">
                                <button type="button" class="btn-d" onclick="renumberMcProjectIds(document.getElementById('mcStartIdInput').value)" style="background:#475569; padding:6px 10px; font-size:12px;" title="Urutkan ulang ID Project dari angka ini">
                                    <i class="fas fa-sort-numeric-down"></i> Urutkan ID
                                </button>
                                <button type="button" class="btn-d" onclick="clearMcTableRows()" style="background:#EF4444; padding:6px 10px; font-size:12px;">
                                    <i class="fas fa-trash-alt"></i> Kosongkan Tabel
                                </button>
                            </div>
                        </div>

                        <datalist id="mcLocationDatalist"></datalist>

                        <div style="max-height:380px; overflow-y:auto; border:1px solid #CBD5E1; border-radius:10px;">
                            <table style="width:100%; border-collapse:collapse; margin:0; font-size:13px;">
                                <thead style="position:sticky; top:0; background:#F1F5F9; z-index:2; box-shadow:0 1px 2px rgba(0,0,0,0.06);">
                                    <tr>
                                        <th style="width:42px; text-align:center; padding:10px 6px;">#</th>
                                        <th style="width:110px; padding:10px 8px;">ID Project *</th>
                                        <th style="padding:10px 8px;">Nama Kegiatan *</th>
                                        <th style="padding:10px 8px;">Lokasi Penanaman (Terkunci) *</th>
                                        <th style="padding:10px 8px;">Daftar Petugas * <small style="font-weight:normal; color:#64748B;">(pisah koma)</small></th>
                                        <th style="width:115px; padding:10px 8px;">Status</th>
                                        <th style="width:72px; text-align:center; padding:10px 6px;">Aksi</th>
                                    </tr>
                                </thead>
                                <tbody id="mcTableBody"></tbody>
                            </table>
                        </div>
                        <small style="display:block; margin-top:8px; color:#64748B; font-size:12px;">
                            <i class="fas fa-info-circle"></i> Tip: Klik tombol <b>duplikat (<i class="fas fa-copy"></i>)</b> di kanan baris untuk menggandakan kegiatan/lokasi yang mirip dengan cepat.
                        </small>
                    </div>

                    <!-- TAB 2: GENERATOR CEPAT -->
                    <div id="mcTabContent_generator" style="display:none;">
                        <div style="background:#EFF6FF; border:1px solid #BFDBFE; border-radius:10px; padding:16px;">
                            <h4 style="margin:0 0 8px 0; color:#1E40AF; font-size:14.5px;">
                                <i class="fas fa-magic"></i> Generator Baris Project Otomatis
                            </h4>
                            <p style="margin:0 0 14px 0; font-size:12.5px; color:#334155;">
                                Masukkan pola Nama Kegiatan, Daftar Lokasi (1 per baris), dan/atau Daftar Tim Petugas (1 tim per baris). Sistem akan men-generate baris ke Tabel Multi-Baris secara otomatis.
                            </p>

                            <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(260px, 1fr)); gap:14px;">
                                <div>
                                    <label style="font-size:12.5px; font-weight:700; color:#1E293B;">Pola Nama Kegiatan *</label>
                                    <input type="text" id="mcGenActivityPattern" value="Penanaman {LOKASI}" style="width:100%; margin:5px 0 6px 0; padding:8px 10px; font-size:13px;" placeholder="Contoh: Penanaman {LOKASI} - Tim {NO}">
                                    <small style="color:#475569; font-size:11.5px; display:block; margin-bottom:12px;">
                                        Variabel otomatis: <code>{LOKASI}</code>, <code>{NO}</code> (nomor urut 1,2,3..), <code>{ID}</code> (Project ID), <code>{PETUGAS}</code>
                                    </small>

                                    <label style="font-size:12.5px; font-weight:700; color:#1E293B;">Mode Kombinasi</label>
                                    <select id="mcGenCombineMode" style="width:100%; margin:5px 0 10px 0; padding:8px 10px; font-size:13px;">
                                        <option value="per_location">1 Project per Lokasi (Petugas dipasangkan berurutan / sama)</option>
                                        <option value="cartesian">Kombinasi Penuh (Setiap Lokasi x Setiap Tim Petugas)</option>
                                        <option value="count_only">Berdasarkan Jumlah N Project di 1 Lokasi</option>
                                    </select>

                                    <div style="display:flex; gap:10px; align-items:center;">
                                        <div style="flex:1;">
                                            <label style="font-size:12px; font-weight:600; color:#1E293B;">Jumlah (Jika Mode N Project)</label>
                                            <input type="number" id="mcGenCount" value="5" min="1" max="200" style="width:100%; margin:4px 0 0 0; padding:7px 10px;">
                                        </div>
                                        <div style="flex:1;">
                                            <label style="font-size:12px; font-weight:600; color:#1E293B;">Status Default</label>
                                            <select id="mcGenStatus" style="width:100%; margin:4px 0 0 0; padding:7px 10px;">
                                                <option value="Active">Active</option>
                                                <option value="Completed">Completed</option>
                                            </select>
                                        </div>
                                    </div>
                                </div>

                                <div>
                                    <div style="display:flex; justify-content:space-between; align-items:center;">
                                        <label style="font-size:12.5px; font-weight:700; color:#1E293B;">Daftar Lokasi Penanaman (1 per baris) *</label>
                                        <button type="button" onclick="loadSantiLocsToGenerator()" style="background:#DBEAFE; color:#1D4ED8; border:none; padding:3px 8px; border-radius:5px; font-size:11px; font-weight:700; cursor:pointer;">
                                            + Muat Lokasi SANTI Grup Ini
                                        </button>
                                    </div>
                                    <textarea id="mcGenLocations" rows="6" style="width:100%; margin:6px 0 0 0; padding:8px 10px; font-size:12.5px; font-family:monospace;" placeholder="Blok A - Petak 1&#10;Blok A - Petak 2&#10;Blok B - Petak 1"></textarea>
                                </div>

                                <div>
                                    <label style="font-size:12.5px; font-weight:700; color:#1E293B;">Daftar Petugas / Tim (1 baris per Project)</label>
                                    <textarea id="mcGenOfficers" rows="6" style="width:100%; margin:6px 0 4px 0; padding:8px 10px; font-size:12.5px; font-family:monospace;" placeholder="Budi, Andi&#10;Siti, Rina&#10;(Jika hanya diisi 1 baris, otomatis dipakai untuk semua Project)"></textarea>
                                    <small style="color:#475569; font-size:11.5px;">Jika diisi 1 baris saja (mis. <code>Tim Lapangan</code>), semua project hasil generate akan memakai petugas tersebut.</small>
                                </div>
                            </div>

                            <div style="margin-top:14px; display:flex; justify-content:flex-end; gap:10px;">
                                <button type="button" class="btn-d" onclick="runMcGenerator(true)" style="background:#64748B; padding:9px 15px; font-size:13px;">
                                    <i class="fas fa-plus"></i> Tambahkan ke Tabel yang Ada
                                </button>
                                <button type="button" class="btn-d" onclick="runMcGenerator(false)" style="background:#2563EB; padding:9px 16px; font-size:13px;">
                                    <i class="fas fa-bolt"></i> Generate & Ganti Isi Tabel
                                </button>
                            </div>
                        </div>
                    </div>

                    <!-- TAB 3: COPY-PASTE EXCEL / CSV -->
                    <div id="mcTabContent_csv" style="display:none;">
                        <div style="background:#F0FDF4; border:1px solid #BBF7D0; border-radius:10px; padding:16px;">
                            <h4 style="margin:0 0 6px 0; color:#166534; font-size:14.5px;">
                                <i class="fas fa-file-excel"></i> Paste Langsung dari Excel / Google Sheets / CSV
                            </h4>
                            <p style="margin:0 0 10px 0; font-size:12.5px; color:#334155;">
                                Copy-paste baris dari Excel (pemisah Tab), titik-koma (<code>;</code>), atau pipa (<code>|</code>). Format urutan kolom:<br>
                                <b>Format 4-5 Kolom:</b> <code>ID_Project [Tab/;] Nama_Kegiatan [Tab/;] Lokasi_Penanaman [Tab/;] Daftar_Petugas [Tab/;] Status(Opsional)</code><br>
                                <b>Format 3 Kolom (ID Otomatis):</b> <code>Nama_Kegiatan [Tab/;] Lokasi_Penanaman [Tab/;] Daftar_Petugas</code>
                            </p>
                            <textarea id="mcCsvTextarea" rows="7" style="width:100%; margin:0 0 10px 0; padding:10px; font-family:monospace; font-size:12.5px;" placeholder="101	Penanaman Blok A	Blok A Petak 1	Budi, Andi	Active&#10;102	Penanaman Blok B	Blok B Petak 2	Siti, Rina	Active"></textarea>
                            <div style="display:flex; justify-content:flex-end; gap:10px;">
                                <button type="button" class="btn-d" onclick="parseMcCsvToTable(true)" style="background:#64748B; padding:8px 14px; font-size:13px;">
                                    <i class="fas fa-plus"></i> Parse & Tambahkan ke Tabel
                                </button>
                                <button type="button" class="btn-d" onclick="parseMcCsvToTable(false)" style="background:#16A34A; padding:8px 16px; font-size:13px;">
                                    <i class="fas fa-check-double"></i> Parse & Masukkan ke Tabel Utama
                                </button>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Footer -->
                <div style="background:#F8FAFC; border-top:1px solid #E2E8F0; padding:15px 24px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
                    <div style="font-size:13px; color:#334155;">
                        Siap menyimpan <b id="mcFooterRowCount" style="color:#2563EB;">0</b> Project sekaligus.
                    </div>
                    <div style="display:flex; gap:10px;">
                        <button type="button" class="btn-d" onclick="closeMassCreateProjectModal()" style="background:#94A3B8; padding:10px 18px;">
                            Batal
                        </button>
                        <button type="submit" class="btn-d" style="background:#2563EB; padding:10px 22px; font-size:14px;">
                            <i class="fas fa-save"></i> Simpan Semua Project
                        </button>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <script>
        var mcLocByGroup = <?= json_encode($mcLocByGroup) ?>;
        var mcDefaultNextPid = <?= (int)$mcNextProjectId ?>;

        function openMassCreateProjectModal(preselectGroupId, redirectTo) {
            var modal = document.getElementById('massCreateProjectModal');
            if (!modal) return;
            var redirInp = document.getElementById('mcRedirectToInput');
            if (redirInp) {
                redirInp.value = redirectTo ? String(redirectTo) : '?action=list&table=projects';
            }
            var grpSel = document.getElementById('mcGroupSelect');
            if (grpSel) {
                var parsedGid = parseInt(preselectGroupId, 10);
                if (!isNaN(parsedGid) && parsedGid > 0) {
                    grpSel.value = String(parsedGid);
                } else {
                    grpSel.value = '';
                }
            }
            onMcGroupChange(grpSel ? grpSel.value : '');
            var tbody = document.getElementById('mcTableBody');
            if (tbody && tbody.children.length === 0) {
                addMcRows(3);
            }
            modal.style.display = 'block';
        }

        function closeMassCreateProjectModal() {
            var modal = document.getElementById('massCreateProjectModal');
            if (modal) modal.style.display = 'none';
        }

        function onMcGroupChange(val) {
            var newBox = document.getElementById('mcNewGroupBox');
            var newName = document.getElementById('mcNewGroupName');
            if (val === '__new__') {
                if (newBox) newBox.style.display = 'block';
                if (newName) newName.required = true;
            } else {
                if (newBox) newBox.style.display = 'none';
                if (newName) newName.required = false;
            }
            // Update datalist lokasi sesuai group
            var dl = document.getElementById('mcLocationDatalist');
            if (!dl) return;
            var gid = parseInt(val, 10) || 0;
            var list = (gid > 0 && mcLocByGroup[gid] && mcLocByGroup[gid].length > 0)
                ? mcLocByGroup[gid]
                : (mcLocByGroup[0] || []);
            dl.innerHTML = '';
            list.forEach(function(loc) {
                var opt = document.createElement('option');
                opt.value = loc;
                dl.appendChild(opt);
            });
        }

        function switchMcTab(tab) {
            ['table', 'generator', 'csv'].forEach(function(t) {
                var content = document.getElementById('mcTabContent_' + t);
                var btn = document.getElementById('mcTabBtn_' + t);
                if (content) content.style.display = (t === tab) ? 'block' : 'none';
                if (btn) {
                    if (t === tab) {
                        btn.style.borderBottom = '3px solid #2563EB';
                        btn.style.background = '#EFF6FF';
                        btn.style.color = '#1D4ED8';
                        btn.style.fontWeight = '700';
                    } else {
                        btn.style.borderBottom = '3px solid transparent';
                        btn.style.background = 'transparent';
                        btn.style.color = '#64748B';
                        btn.style.fontWeight = '600';
                    }
                }
            });
        }

        function getMcNextPidForNewRow() {
            var tbody = document.getElementById('mcTableBody');
            var maxId = parseInt(document.getElementById('mcStartIdInput').value, 10) || mcDefaultNextPid;
            if (!tbody || tbody.children.length === 0) return maxId;
            var highest = 0;
            tbody.querySelectorAll('.mc-pid').forEach(function(inp) {
                var v = parseInt(inp.value, 10);
                if (!isNaN(v) && v > highest) highest = v;
            });
            return highest > 0 ? highest + 1 : maxId;
        }

        function escapeHtmlAttr(str) {
            return String(str || '')
                .replace(/&/g, '&amp;')
                .replace(/"/g, '&quot;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;');
        }

        function createMcRowElement(data) {
            var tr = document.createElement('tr');
            tr.style.borderBottom = '1px solid #E2E8F0';
            var pid = (data && data.projectId !== undefined && data.projectId !== '') ? data.projectId : getMcNextPidForNewRow();
            var act = (data && data.activityName !== undefined) ? data.activityName : (document.getElementById('mcDefaultActivity') ? document.getElementById('mcDefaultActivity').value : '');
            var loc = (data && data.locationName !== undefined) ? data.locationName : '';
            var off = (data && data.officers !== undefined) ? data.officers : (document.getElementById('mcDefaultOfficers') ? document.getElementById('mcDefaultOfficers').value : '');
            var st = (data && data.status) ? data.status : 'Active';

            tr.innerHTML = ''
                + '<td class="mc-row-num" style="text-align:center; padding:6px; font-weight:700; color:#64748B;">1</td>'
                + '<td style="padding:6px;"><input type="number" class="mc-pid" value="' + escapeHtmlAttr(pid) + '" required style="width:100%; margin:0; padding:7px 8px; font-weight:700;" placeholder="ID"></td>'
                + '<td style="padding:6px;"><input type="text" class="mc-act" value="' + escapeHtmlAttr(act) + '" required style="width:100%; margin:0; padding:7px 8px;" placeholder="Nama Kegiatan"></td>'
                + '<td style="padding:6px;"><input type="text" class="mc-loc" list="mcLocationDatalist" value="' + escapeHtmlAttr(loc) + '" required style="width:100%; margin:0; padding:7px 8px;" placeholder="Lokasi Penanaman"></td>'
                + '<td style="padding:6px;"><input type="text" class="mc-off" value="' + escapeHtmlAttr(off) + '" required style="width:100%; margin:0; padding:7px 8px;" placeholder="Nama Petugas (pisah koma)"></td>'
                + '<td style="padding:6px;">'
                + '  <select class="mc-st" style="width:100%; margin:0; padding:7px 6px;">'
                + '    <option value="Active"' + (st === 'Active' ? ' selected' : '') + '>Active</option>'
                + '    <option value="Completed"' + (st === 'Completed' || st === 'Inactive' ? ' selected' : '') + '>Completed</option>'
                + '  </select>'
                + '</td>'
                + '<td style="text-align:center; padding:6px; white-space:nowrap;">'
                + '  <button type="button" onclick="duplicateMcRow(this)" title="Duplikat Baris" style="background:#EFF6FF; color:#2563EB; border:1px solid #BFDBFE; border-radius:6px; padding:5px 7px; cursor:pointer; margin-right:3px;"><i class="fas fa-copy"></i></button>'
                + '  <button type="button" onclick="removeMcRow(this)" title="Hapus Baris" style="background:#FEF2F2; color:#DC2626; border:1px solid #FECACA; border-radius:6px; padding:5px 7px; cursor:pointer;"><i class="fas fa-trash"></i></button>'
                + '</td>';
            return tr;
        }

        function addMcRows(count) {
            var tbody = document.getElementById('mcTableBody');
            if (!tbody) return;
            for (var i = 0; i < count; i++) {
                tbody.appendChild(createMcRowElement({}));
            }
            refreshMcRowNumbers();
        }

        function duplicateMcRow(btn) {
            var tr = btn.closest('tr');
            var tbody = document.getElementById('mcTableBody');
            if (!tr || !tbody) return;
            var data = {
                projectId: getMcNextPidForNewRow(),
                activityName: tr.querySelector('.mc-act').value,
                locationName: tr.querySelector('.mc-loc').value,
                officers: tr.querySelector('.mc-off').value,
                status: tr.querySelector('.mc-st').value
            };
            var newTr = createMcRowElement(data);
            if (tr.nextSibling) {
                tbody.insertBefore(newTr, tr.nextSibling);
            } else {
                tbody.appendChild(newTr);
            }
            refreshMcRowNumbers();
        }

        function removeMcRow(btn) {
            var tr = btn.closest('tr');
            if (tr) tr.remove();
            refreshMcRowNumbers();
        }

        function clearMcTableRows() {
            var tbody = document.getElementById('mcTableBody');
            if (tbody) tbody.innerHTML = '';
            refreshMcRowNumbers();
        }

        function refreshMcRowNumbers() {
            var tbody = document.getElementById('mcTableBody');
            if (!tbody) return;
            var rows = tbody.querySelectorAll('tr');
            rows.forEach(function(r, idx) {
                var cell = r.querySelector('.mc-row-num');
                if (cell) cell.textContent = (idx + 1);
            });
            var b1 = document.getElementById('mcRowCountBadge');
            var b2 = document.getElementById('mcFooterRowCount');
            if (b1) b1.textContent = rows.length;
            if (b2) b2.textContent = rows.length;
        }

        function renumberMcProjectIds(startVal) {
            var cur = parseInt(startVal, 10) || mcDefaultNextPid;
            var tbody = document.getElementById('mcTableBody');
            if (!tbody) return;
            tbody.querySelectorAll('.mc-pid').forEach(function(inp) {
                inp.value = cur++;
            });
        }

        function applyMcDefaults(field) {
            var tbody = document.getElementById('mcTableBody');
            if (!tbody) return;
            if (field === 'activity') {
                var val = document.getElementById('mcDefaultActivity').value.trim();
                if (!val) return;
                tbody.querySelectorAll('.mc-act').forEach(function(inp) { inp.value = val; });
            } else if (field === 'officers') {
                var valOff = document.getElementById('mcDefaultOfficers').value.trim();
                if (!valOff) return;
                tbody.querySelectorAll('.mc-off').forEach(function(inp) { inp.value = valOff; });
            }
        }

        function fillMcFromSantiLocations() {
            var grpSel = document.getElementById('mcGroupSelect');
            var gid = grpSel ? (parseInt(grpSel.value, 10) || 0) : 0;
            var locs = (gid > 0 && mcLocByGroup[gid] && mcLocByGroup[gid].length > 0)
                ? mcLocByGroup[gid]
                : (mcLocByGroup[0] || []);
            if (!locs || locs.length === 0) {
                Swal.fire('Lokasi SANTI Kosong', 'Belum ada daftar lokasi SANTI untuk grup ini. Anda dapat mengetik daftar lokasi di tab Generator Cepat.', 'info');
                return;
            }
            var tbody = document.getElementById('mcTableBody');
            // Bersihkan baris kosong dulu jika hanya berisi baris kosong awal
            var existingRows = tbody.querySelectorAll('tr');
            var allEmpty = true;
            existingRows.forEach(function(r) {
                if (r.querySelector('.mc-loc').value.trim() !== '' || r.querySelector('.mc-act').value.trim() !== '') {
                    allEmpty = false;
                }
            });
            if (allEmpty) tbody.innerHTML = '';

            var defAct = document.getElementById('mcDefaultActivity').value.trim();
            var defOff = document.getElementById('mcDefaultOfficers').value.trim() || 'Tim Lapangan';
            var nextPid = getMcNextPidForNewRow();

            locs.forEach(function(locName) {
                tbody.appendChild(createMcRowElement({
                    projectId: nextPid++,
                    activityName: defAct ? defAct : ('Penanaman ' + locName),
                    locationName: locName,
                    officers: defOff,
                    status: 'Active'
                }));
            });
            refreshMcRowNumbers();
            switchMcTab('table');
        }

        function loadSantiLocsToGenerator() {
            var grpSel = document.getElementById('mcGroupSelect');
            var gid = grpSel ? (parseInt(grpSel.value, 10) || 0) : 0;
            var locs = (gid > 0 && mcLocByGroup[gid] && mcLocByGroup[gid].length > 0)
                ? mcLocByGroup[gid]
                : (mcLocByGroup[0] || []);
            if (!locs || locs.length === 0) {
                Swal.fire('Info', 'Belum ada lokasi SANTI terdaftar pada grup ini.', 'info');
                return;
            }
            document.getElementById('mcGenLocations').value = locs.join('\n');
        }

        function runMcGenerator(appendMode) {
            var pattern = document.getElementById('mcGenActivityPattern').value.trim() || 'Penanaman {LOKASI}';
            var mode = document.getElementById('mcGenCombineMode').value;
            var countN = parseInt(document.getElementById('mcGenCount').value, 10) || 1;
            var st = document.getElementById('mcGenStatus').value || 'Active';

            var locsRaw = document.getElementById('mcGenLocations').value.split(/\r?\n/).map(function(s) { return s.trim(); }).filter(Boolean);
            var offsRaw = document.getElementById('mcGenOfficers').value.split(/\r?\n/).map(function(s) { return s.trim(); }).filter(Boolean);
            var defOff = document.getElementById('mcDefaultOfficers').value.trim() || 'Tim Lapangan';

            if (locsRaw.length === 0) {
                Swal.fire('Lokasi Kosong', 'Masukkan minimal 1 Lokasi Penanaman pada kotak Daftar Lokasi.', 'warning');
                return;
            }
            if (offsRaw.length === 0) {
                offsRaw = [defOff];
            }

            var tbody = document.getElementById('mcTableBody');
            if (!appendMode) {
                tbody.innerHTML = '';
            }
            var pid = getMcNextPidForNewRow();
            var generated = [];

            if (mode === 'cartesian') {
                var idx = 1;
                locsRaw.forEach(function(loc) {
                    offsRaw.forEach(function(off) {
                        generated.push({ loc: loc, off: off, no: idx++ });
                    });
                });
            } else if (mode === 'count_only') {
                for (var i = 0; i < countN; i++) {
                    var locItem = locsRaw[i % locsRaw.length];
                    var offItem = offsRaw[i % offsRaw.length];
                    generated.push({ loc: locItem, off: offItem, no: (i + 1) });
                }
            } else {
                // per_location
                locsRaw.forEach(function(loc, i) {
                    var offItem = offsRaw[i % offsRaw.length];
                    generated.push({ loc: loc, off: offItem, no: (i + 1) });
                });
            }

            generated.forEach(function(item) {
                var curId = pid++;
                var actName = pattern
                    .replace(/\{LOKASI\}/gi, item.loc)
                    .replace(/\{NO\}/gi, item.no)
                    .replace(/\{ID\}/gi, curId)
                    .replace(/\{PETUGAS\}/gi, item.off);
                tbody.appendChild(createMcRowElement({
                    projectId: curId,
                    activityName: actName,
                    locationName: item.loc,
                    officers: item.off,
                    status: st
                }));
            });

            refreshMcRowNumbers();
            switchMcTab('table');
        }

        function parseMcCsvToTable(appendMode) {
            var raw = document.getElementById('mcCsvTextarea').value.trim();
            if (!raw) {
                Swal.fire('Data Kosong', 'Tempelkan (paste) baris dari Excel atau CSV terlebih dahulu.', 'warning');
                return;
            }
            var lines = raw.split(/\r?\n/).map(function(l) { return l.trim(); }).filter(Boolean);
            var tbody = document.getElementById('mcTableBody');
            if (!appendMode) {
                tbody.innerHTML = '';
            }
            var nextPid = getMcNextPidForNewRow();
            var added = 0;

            lines.forEach(function(line, idx) {
                var cols;
                if (line.indexOf('\t') !== -1) {
                    cols = line.split('\t');
                } else if (line.indexOf(';') !== -1) {
                    cols = line.split(';');
                } else if (line.indexOf('|') !== -1) {
                    cols = line.split('|');
                } else {
                    cols = line.split(',');
                }
                cols = cols.map(function(c) { return c.trim(); });
                if (cols.length < 2) return;

                // Skip header baris pertama jika terdeteksi
                if (idx === 0 && /^(id|project\s*id|nama\s*kegiatan)/i.test(cols[0])) {
                    return;
                }

                var pid, act, loc, off, st = 'Active';
                if (/^\d+$/.test(cols[0]) && cols.length >= 4) {
                    pid = parseInt(cols[0], 10);
                    act = cols[1] || '';
                    loc = cols[2] || '';
                    off = cols[3] || '';
                    if (cols[4] && /^(active|inactive)$/i.test(cols[4])) {
                        st = cols[4].charAt(0).toUpperCase() + cols[4].slice(1).toLowerCase();
                    }
                    if (pid >= nextPid) nextPid = pid + 1;
                } else {
                    pid = nextPid++;
                    act = cols[0] || '';
                    loc = cols[1] || '';
                    off = cols.slice(2).join(', ') || 'Tim Lapangan';
                }

                tbody.appendChild(createMcRowElement({
                    projectId: pid,
                    activityName: act,
                    locationName: loc,
                    officers: off,
                    status: st
                }));
                added++;
            });

            refreshMcRowNumbers();
            if (added > 0) {
                switchMcTab('table');
            } else {
                Swal.fire('Gagal Parse', 'Tidak ada baris valid yang dapat dibaca. Pastikan minimal terdiri dari Nama Kegiatan, Lokasi, dan Petugas.', 'error');
            }
        }

        function submitMassCreateProjects(e) {
            var tbody = document.getElementById('mcTableBody');
            var rows = tbody ? tbody.querySelectorAll('tr') : [];
            if (rows.length === 0) {
                e.preventDefault();
                Swal.fire('Tabel Kosong', 'Tambahkan minimal 1 baris project pada tabel sebelum menyimpan.', 'warning');
                switchMcTab('table');
                return false;
            }

            var payload = [];
            var invalidRow = null;
            rows.forEach(function(r, idx) {
                var pid = parseInt(r.querySelector('.mc-pid').value, 10) || 0;
                var act = r.querySelector('.mc-act').value.trim();
                var loc = r.querySelector('.mc-loc').value.trim();
                var off = r.querySelector('.mc-off').value.trim();
                var st = r.querySelector('.mc-st').value;

                if (!act || !loc || !off) {
                    if (invalidRow === null) invalidRow = idx + 1;
                }
                payload.push({
                    projectId: pid,
                    activityName: act,
                    locationName: loc,
                    officers: off,
                    status: st
                });
            });

            if (invalidRow !== null) {
                e.preventDefault();
                Swal.fire('Data Belum Lengkap', 'Baris ke-' + invalidRow + ' masih memiliki kolom wajib (Nama Kegiatan, Lokasi, atau Petugas) yang kosong.', 'warning');
                switchMcTab('table');
                return false;
            }

            document.getElementById('mcProjectsJsonInput').value = JSON.stringify(payload);
            return true;
        }
    </script>

    <?php endif; ?>
</body>

</html>