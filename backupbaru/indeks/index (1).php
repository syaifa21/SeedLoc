<?php
// Dashboard/index.php - Updated: SEARCH ALL FIELDS (ID, Type, Location, Details, Condition, ProjectID)
// Updated for Multi-Platform/Mobile Responsiveness

require_once 'api/config.php';
require_once 'api/db.php';

header('Content-Type: text/html; charset=utf-8');

// --- 1. KONEKSI DATABASE ---
try {
    $db = new Database();
    $conn = $db->getConnection();
} catch (Exception $e) {
    die("Error Database: " . htmlspecialchars($e->getMessage()));
}

// --- 2. LOGIC PHP (Fetch Data) ---

function fetch_latest_project($conn) {
    $stmt = $conn->query("SELECT * FROM projects ORDER BY created_at DESC LIMIT 1");
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

// Helper untuk Filter Query
function build_filter_query($search, $condition, $start, $end) {
    $sql = " FROM geotags";
    $where = [];
    $params = [];

    // --- LOGIKA PENCARIAN SUPER LENGKAP ---
    if ($search) {
        // Mencari ke SEMUA kolom teks yang relevan
        $where[] = "(id LIKE ? OR itemType LIKE ? OR locationName LIKE ? OR details LIKE ? OR `condition` LIKE ? OR projectId LIKE ?)";
        $term = "%$search%";
        $params[] = $term; // id
        $params[] = $term; // itemType
        $params[] = $term; // locationName
        $params[] = $term; // details
        $params[] = $term; // condition
        $params[] = $term; // projectId
    }

    // Filter Dropdown
    if ($condition && $condition !== 'all') {
        $where[] = "`condition` = ?";
        $params[] = $condition;
    }

    // Filter Tanggal
    if ($start) { $where[] = "timestamp >= ?"; $params[] = $start . ' 00:00:00'; }
    if ($end) { $where[] = "timestamp <= ?"; $params[] = $end . ' 23:59:59'; }

    // Gabungkan WHERE clause
    if (!empty($where)) $sql .= " WHERE " . implode(' AND ', $where);
    
    return ['sql' => $sql, 'params' => $params];
}

// Fetch untuk TABEL
function fetch_geotags_table($conn, $base_query, $params, $limit, $offset) {
    $sql = "SELECT * " . $base_query . " ORDER BY id DESC LIMIT $limit OFFSET $offset";
    $stmt = $conn->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// Fetch untuk PETA
function fetch_geotags_map($conn, $base_query, $params) {
    $sql = "SELECT id, latitude, longitude, itemType, locationName, `condition`, photoPath, details, timestamp " . $base_query . " ORDER BY id DESC";
    $stmt = $conn->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// Hitung Total Data
function count_records($conn, $base_query, $params) {
    $sql = "SELECT COUNT(*) " . $base_query;
    $stmt = $conn->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchColumn();
}

// Fetch Statistik Chart
function fetch_stats_data($conn, $base_query, $params) {
    $sql = "SELECT `condition`, COUNT(*) as total " . $base_query . " GROUP BY `condition`";
    $stmt = $conn->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
}

// --- 3. PROSES REQUEST ---
$limit = 20; 
$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
$offset = ($page - 1) * $limit;

$search = $_GET['search'] ?? '';
$cond = $_GET['condition'] ?? 'all';
$start = $_GET['start_date'] ?? '';
$end = $_GET['end_date'] ?? '';
$view = $_GET['view'] ?? 'map';

$filter = build_filter_query($search, $cond, $start, $end);

$geotags_table = fetch_geotags_table($conn, $filter['sql'], $filter['params'], $limit, $offset);
$geotags_map = fetch_geotags_map($conn, $filter['sql'], $filter['params']);
$total_records = count_records($conn, $filter['sql'], $filter['params']);
$total_pages = ceil($total_records / $limit);
$chart_data = fetch_stats_data($conn, $filter['sql'], $filter['params']);
$latest_project = fetch_latest_project($conn);

$geotags_json = json_encode($geotags_map); 
$chart_json = json_encode($chart_data);
$photo_base_url = 'https://seedloc.my.id/api/';

function build_url($params = []) {
    $current = $_GET;
    return '?' . http_build_query(array_merge($current, $params));
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>SeedLoc Dashboard</title>

    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
    <link rel="stylesheet" href="https://unpkg.com/leaflet.markercluster@1.4.1/dist/MarkerCluster.css" />
    <link rel="stylesheet" href="https://unpkg.com/leaflet.markercluster@1.4.1/dist/MarkerCluster.Default.css" />
    
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
    <script src="https://unpkg.com/leaflet.markercluster@1.4.1/dist/leaflet.markercluster.js"></script>
    
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>

    <style>
        :root { --primary: #2E7D32; --light: #f4f6f8; --white: #fff; --text: #2c3e50; --border: #eee; }
        body { font-family: 'Segoe UI', sans-serif; background: var(--light); margin: 0; color: var(--text); display: flex; height: 100vh; overflow: hidden; }

        .sidebar { width: 260px; background: var(--white); border-right: 1px solid var(--border); display: flex; flex-direction: column; flex-shrink: 0; z-index: 1000; height: 100%; }
        .brand { padding: 25px 20px; display: flex; align-items: center; gap: 12px; border-bottom: 1px solid var(--border); }
        .brand img { width: 40px; }
        .brand div h2 { font-size: 18px; margin: 0; color: var(--primary); font-weight: 700; }
        .brand div p { margin: 0; font-size: 12px; color: #888; }
        
        .nav-links { list-style: none; padding: 20px 0; margin: 0; flex: 1; }
        .nav-links li a { display: flex; align-items: center; gap: 12px; padding: 12px 25px; color: #555; text-decoration: none; font-weight: 500; transition: 0.2s; border-left: 4px solid transparent; }
        .nav-links li a:hover, .nav-links li a.active { background: #e8f5e9; color: var(--primary); border-left-color: var(--primary); }
        .nav-links li.divider { height: 1px; background: var(--border); margin: 10px 25px; }

        .main-content { flex: 1; overflow-y: auto; padding: 20px; display: flex; flex-direction: column; position: relative; }
        
        .mobile-header { display: none; padding: 10px 0; align-items: center; gap: 15px; margin-bottom: 20px; } /* BARU */
        .menu-toggle { background: var(--primary); color: white; border: none; padding: 8px 12px; border-radius: 6px; cursor: pointer; font-size: 16px; } /* BARU */

        .top-grid { display: grid; grid-template-columns: 3fr 1fr; gap: 20px; margin-bottom: 20px; }
        .card { background: var(--white); padding: 20px; border-radius: 12px; box-shadow: 0 2px 8px rgba(0,0,0,0.03); border: 1px solid var(--border); }
        
        .filter-bar { display: flex; gap: 10px; flex-wrap: wrap; background: var(--white); padding: 15px; border-radius: 10px; border: 1px solid var(--border); margin-bottom: 20px; align-items: flex-end; }
        .filter-group { flex: 1; min-width: 140px; }
        .filter-group label { font-size: 11px; font-weight: 700; color: #777; margin-bottom: 4px; display: block; text-transform: uppercase; }
        .filter-input { width: 100%; padding: 8px 10px; border: 1px solid #ddd; border-radius: 6px; font-size: 13px; box-sizing: border-box; }
        .btn { padding: 9px 15px; border-radius: 6px; border: none; cursor: pointer; font-weight: 600; font-size: 13px; text-decoration: none; display: inline-flex; align-items: center; gap: 5px; }
        .btn-primary { background: var(--primary); color: white; }
        .btn-reset { background: #e74c3c; color: white; }

        .view-section { display: none; flex: 1; position: relative; }
        .view-section.active { display: block; }
        #map { width: 100%; height: 600px; border-radius: 12px; z-index: 1; border: 1px solid var(--border); }

        .side-panel {
            position: fixed; top: 0; right: -400px; width: 380px; height: 100vh;
            background: white; box-shadow: -5px 0 15px rgba(0,0,0,0.1);
            z-index: 2000; transition: right 0.3s ease; display: flex; flex-direction: column;
        }
        .side-panel.open { right: 0; }
        .sp-header { padding: 20px; background: var(--primary); color: white; display: flex; justify-content: space-between; align-items: center; }
        .sp-close { background: none; border: none; color: white; font-size: 20px; cursor: pointer; }
        .sp-content { padding: 20px; overflow-y: auto; flex: 1; }
        .sp-img { width: 100%; height: 250px; object-fit: cover; border-radius: 8px; margin-bottom: 15px; cursor: pointer; border: 1px solid #eee; }
        .sp-info-row { margin-bottom: 12px; border-bottom: 1px solid #f9f9f9; padding-bottom: 8px; }
        .sp-label { font-size: 11px; color: #888; font-weight: 600; text-transform: uppercase; display: block; }
        .sp-value { font-size: 14px; font-weight: 500; color: #333; }

        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 12px 15px; text-align: left; border-bottom: 1px solid #eee; font-size: 13px; }
        th { background: #f8f9fa; font-weight: 600; color: #555; position: sticky; top: 0; }
        tr:hover { background: #f1f8e9; cursor: pointer; }
        
        .badge { padding: 4px 8px; border-radius: 4px; font-size: 11px; font-weight: bold; }
        .badge.Hidup, .badge.Baik { background: #e8f5e9; color: #2e7d32; }
        .badge.Merana, .badge.Rusak, .badge.Cukup { background: #fff3cd; color: #f39c12; }
        .badge.Mati, .badge.Buruk { background: #ffebee; color: #c62828; }
        
        .thumb { width: 40px; height: 40px; object-fit: cover; border-radius: 4px; }
        .chart-container { position: relative; height: 180px; width: 100%; display: flex; align-items: center; justify-content: center; }
        
        .pagination { display: flex; justify-content: center; gap: 5px; margin-top: 20px; }
        .pagination a, .pagination span { padding: 6px 12px; border: 1px solid #ddd; border-radius: 4px; text-decoration: none; color: #333; font-size: 13px; }
        .pagination .current { background: var(--primary); color: white; border-color: var(--primary); }

        .modal { display: none; position: fixed; inset: 0; background: rgba(0,0,0,0.9); z-index: 3000; align-items: center; justify-content: center; }
        .modal.open { display: flex; }
        .modal img { max-width: 90%; max-height: 90vh; border-radius: 4px; }
        .modal-close { position: absolute; top: 20px; right: 30px; color: white; font-size: 30px; cursor: pointer; background: none; border: none; }

        @media (max-width: 900px) {
            /* Perubahan Layout untuk Mobile/Tablet */
            .sidebar { 
                position: fixed; 
                left: -260px; /* Sembunyikan sidebar di luar layar */
                transition: left 0.3s ease; 
                width: 260px;
                box-shadow: 2px 0 5px rgba(0,0,0,0.1);
            }
            .sidebar.open { /* Tampilkan saat class 'open' ditambahkan */
                left: 0; 
            }
            body { 
                overflow-x: hidden; 
            }

            .main-content {
                width: 100%; /* Pastikan konten utama menggunakan lebar penuh */
                padding: 10px; /* Kurangi padding di mobile */
            }

            .mobile-header { 
                display: flex; /* Tampilkan tombol toggle di mobile */
                align-items: center; 
                justify-content: space-between;
                margin-bottom: 15px;
            }

            .top-grid { 
                grid-template-columns: 1fr; /* Tumpuk card statistik */
            }
            .filter-bar {
                flex-direction: column; /* Tumpuk filter inputs */
                align-items: stretch;
            }
            .filter-group { 
                min-width: 100%;
            }
            /* Memastikan Tabel dapat di-scroll horizontal */
            .view-section table {
                min-width: 600px; 
            }
        }
    </style>
    <link rel="icon" href="https://seedloc.my.id/logo.png" type="image/png">
</head>
<body>

    <nav class="sidebar" id="sidebar">
        <div class="brand">
            <img src="https://seedloc.my.id/logo.png" alt="Logo">
            <div>
                <h2>SeedLoc</h2>
                <p>Dashboard</p>
            </div>
            <button class="sp-close" onclick="toggleSidebar()" style="position: absolute; right: 10px; color: var(--text); font-size: 20px; display: none; background: none; border: none; top: 15px;" id="sidebarCloseBtn">&times;</button>
        </div>
        <ul class="nav-links">
            <li>
                <a href="<?php echo build_url(['view'=>'map']); ?>" class="<?php echo $view==='map'?'active':''; ?>">
                    <i class="fas fa-map-marked-alt"></i> <span>Peta Sebaran</span>
                </a>
            </li>
            <li>
                <a href="<?php echo build_url(['view'=>'table']); ?>" class="<?php echo $view==='table'?'active':''?>">
                    <i class="fas fa-table"></i> <span>Data Tabel</span>
                </a>
            </li>
            <li class="divider"></li>
            <li>
                <a href="api/help.pdf" target="_blank">
                    <i class="fas fa-book"></i> <span>Panduan</span>
                </a>
            </li>
            <li>
                <a href="/admin.php">
                    <i class="fas fa-lock"></i> <span>Login Admin</span>
                </a>
            </li>
        </ul>
    </nav>

    <div class="side-panel" id="sidePanel">
        <div class="sp-header">
            <h3 style="margin:0; font-size:16px;" id="spTitle">Detail Data</h3>
            <button class="sp-close" onclick="closeSidePanel()">&times;</button>
        </div>
        <div class="sp-content" id="spBody"></div>
    </div>

    <main class="main-content">
        
        <div class="mobile-header">
            <button class="menu-toggle" onclick="toggleSidebar()"><i class="fas fa-bars"></i></button>
            <h1 style="font-size: 1.2em; margin: 0; color: var(--primary);">Data Foto & Pohon</h1>
            <img src="https://seedloc.my.id/logo.png" width="30" height="30" alt="Logo">
        </div>

        <form class="filter-bar" method="GET">
            <div class="filter-group">
                <label>Pencarian</label>
                <input type="text" name="search" class="filter-input" placeholder="ID / Nama / Lokasi / Detail..." value="<?php echo htmlspecialchars($search); ?>">
            </div>
            
            <div class="filter-group">
                <label>Kondisi</label>
                <select name="condition" class="filter-input">
                    <option value="all">Semua</option>
                    <?php foreach(['Hidup','Merana','Mati'] as $c): ?>
                        <option value="<?php echo $c; ?>" <?php echo $cond==$c?'selected':''; ?>><?php echo $c; ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            
            <div class="filter-group">
                <label>Tanggal Mulai</label>
                <input type="date" name="start_date" class="filter-input" value="<?php echo htmlspecialchars($start); ?>">
            </div>
            
            <div class="filter-group">
                <label>Tanggal Akhir</label>
                <input type="date" name="end_date" class="filter-input" value="<?php echo htmlspecialchars($end); ?>">
            </div>
            
            <div style="display:flex; gap:5px;">
                <button type="submit" class="btn btn-primary"><i class="fas fa-filter"></i> Filter</button>
                <?php if($search || $cond!='all' || $start): ?>
                    <a href="index.php" class="btn btn-reset"><i class="fas fa-sync"></i></a>
                <?php endif; ?>
            </div>
        </form>
                    
        <div class="view-section active">
            <?php 
                // Kelompokkan data berdasarkan Lokasi (locationName)
                $grouped_data = [];
                foreach ($geotags_map as $row) {
                    $loc = $row['locationName'] ? $row['locationName'] : 'Lokasi Tidak Diketahui';
                    $grouped_data[$loc][] = $row;
                }
            ?>

            <?php if(empty($grouped_data)): ?>
                <div class="card" style="text-align:center; padding: 40px; color: #777;">
                    <i class="fas fa-box-open" style="font-size:40px; margin-bottom:10px; color:#ddd;"></i>
                    <p>Tidak ada data pohon & foto yang ditemukan.</p>
                </div>
            <?php else: ?>
                <?php foreach($grouped_data as $lokasi => $items): ?>
                    <div class="group-container" style="margin-bottom: 30px;">
                        <h3 style="margin: 0 0 15px 0; padding-bottom: 10px; border-bottom: 2px solid var(--primary); color: var(--primary);">
                            <i class="fas fa-map-marker-alt"></i> <?php echo htmlspecialchars($lokasi); ?> 
                            <span style="font-size:12px; background:#eee; padding:3px 8px; border-radius:12px; color:#555; margin-left:10px;"><?php echo count($items); ?> Data</span>
                        </h3>
                        
                        <div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 15px;">
                            <?php foreach($items as $row): 
                                $img = $row['photoPath'] ? ((strpos($row['photoPath'], 'http')===0) ? $row['photoPath'] : $photo_base_url.$row['photoPath']) : '';
                                $jsonData = htmlspecialchars(json_encode($row), ENT_QUOTES, 'UTF-8');
                            ?>
                                <div class="card" style="padding:0; overflow:hidden; cursor:pointer; display:flex; flex-direction:column; transition: transform 0.2s;" onclick="openSidePanelByData(<?php echo $jsonData; ?>)" onmouseover="this.style.transform='scale(1.02)'" onmouseout="this.style.transform='scale(1)'">
                                    <div style="height: 160px; background: #eee; position:relative;">
                                        <?php if($img): ?>
                                            <img src="<?php echo $img; ?>" style="width:100%; height:100%; object-fit:cover;" loading="lazy">
                                        <?php else: ?>
                                            <div style="display:flex; align-items:center; justify-content:center; height:100%; color:#aaa;"><i class="fas fa-camera-slash fa-2x"></i></div>
                                        <?php endif; ?>
                                        <div class="badge <?php echo $row['condition']; ?>" style="position:absolute; top:10px; right:10px; box-shadow:0 2px 5px rgba(0,0,0,0.2);"><?php echo $row['condition']; ?></div>
                                    </div>
                                    <div style="padding: 12px;">
                                        <div style="font-weight:bold; color:#333; margin-bottom:5px; font-size:14px;"><?php echo htmlspecialchars($row['itemType']); ?></div>
                                        <div style="font-size:11px; color:#888; margin-bottom:8px;"><i class="fas fa-clock"></i> <?php echo date('d M Y H:i', strtotime($row['timestamp'])); ?></div>
                                        <div style="font-size:12px; color:#555; line-height:1.4; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden;">
                                            <?php echo htmlspecialchars($row['details'] ?: '-'); ?>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>

    </main>

    <div id="photoModal" class="modal" onclick="closeModal()">
        <button class="modal-close">&times;</button>
        <img id="modalImg" src="" onclick="event.stopPropagation()">
    </div>

    <script>
        const photoBase = '<?php echo $photo_base_url; ?>';

        function toggleSidebar() {
            const sidebar = document.getElementById('sidebar');
            const closeBtn = document.getElementById('sidebarCloseBtn');
            sidebar.classList.toggle('open');
            if (window.innerWidth <= 900) {
                closeBtn.style.display = sidebar.classList.contains('open') ? 'block' : 'none';
            }
        }
        
        document.addEventListener('DOMContentLoaded', () => {
             if (window.innerWidth > 900) {
                const closeBtn = document.getElementById('sidebarCloseBtn');
                if (closeBtn) closeBtn.style.display = 'none';
            }
        });

        function openSidePanel(data) {
            const panel = document.getElementById('sidePanel');
            const body = document.getElementById('spBody');
            const title = document.getElementById('spTitle');
            
            let imgUrl = data.photoPath ? (data.photoPath.startsWith('http') ? data.photoPath : photoBase + data.photoPath) : '';
            let imgHtml = imgUrl ? `<img src="${imgUrl}" class="sp-img" onclick="openModal('${imgUrl}')">` : `<div style="height:100px; background:#eee; display:flex; align-items:center; justify-content:center; border-radius:8px; margin-bottom:15px; color:#999;">Tidak ada foto</div>`;
            
            let condColor = (data.condition === 'Hidup' || data.condition === 'Baik') ? 'green' : 
                            ((data.condition === 'Mati' || data.condition === 'Buruk') ? 'red' : 'orange');

            title.innerText = `Detail Data Pohon`;
            body.innerHTML = `
                ${imgHtml}
                <div class="sp-info-row"><span class="sp-label">Jenis Pohon</span><span class="sp-value">${data.itemType}</span></div>
                <div class="sp-info-row"><span class="sp-label">Lokasi</span><span class="sp-value"><i class="fas fa-map-marker-alt" style="color:red"></i> ${data.locationName}</span></div>
                <div class="sp-info-row"><span class="sp-label">Kondisi</span><span class="sp-value" style="color:${condColor}; font-weight:bold;">${data.condition}</span></div>
                <div class="sp-info-row"><span class="sp-label">Koordinat</span><span class="sp-value" style="font-family:monospace;">${parseFloat(data.latitude).toFixed(6)}, ${parseFloat(data.longitude).toFixed(6)}</span></div>
                <div class="sp-info-row"><span class="sp-label">Waktu</span><span class="sp-value">${data.timestamp}</span></div>
                <div class="sp-info-row"><span class="sp-label">Catatan</span><span class="sp-value" style="font-size:13px; line-height:1.4;">${data.details || '-'}</span></div>
            `;
            panel.classList.add('open');
            
            if (window.innerWidth <= 900 && document.getElementById('sidebar').classList.contains('open')) {
                toggleSidebar();
            }
        }

        function openSidePanelByData(dataObj) { openSidePanel(dataObj); }
        function closeSidePanel() { document.getElementById('sidePanel').classList.remove('open'); }
        function openModal(src) { document.getElementById('modalImg').src = src; document.getElementById('photoModal').classList.add('open'); }
        function closeModal() { document.getElementById('photoModal').classList.remove('open'); }
    </script>
</body>
</html>