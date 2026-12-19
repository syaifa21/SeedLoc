<?php
// admin_shell.php - Shared SeedLoc Admin Sidebar & Design System for seamless multi-page navigation

function admin_shell_styles()
{
    return <<<'CSS'
        body {
            font-family: 'Segoe UI', system-ui, -apple-system, sans-serif;
            background: #f4f6f8;
            margin: 0;
            display: flex;
            height: 100vh;
            overflow: hidden;
            color: #1e293b;
        }
        .sidebar {
            width: 240px;
            background: #fff;
            border-right: 1px solid #e2e8f0;
            display: flex;
            flex-direction: column;
            flex-shrink: 0;
        }
        .brand {
            padding: 20px;
            border-bottom: 1px solid #f0f0f0;
            font-weight: 700;
            color: #2E7D32;
            display: flex;
            align-items: center;
            gap: 10px;
            font-size: 18px;
        }
        .nav {
            list-style: none;
            padding: 10px 0;
            margin: 0;
            flex: 1;
            overflow-y: auto;
        }
        .nav a {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 12px 20px;
            color: #555;
            text-decoration: none;
            border-left: 4px solid transparent;
            transition: all 0.2s;
            font-size: 14px;
        }
        .nav a:hover,
        .nav a.active {
            background: #e8f5e9;
            color: #2E7D32;
            border-left-color: #2E7D32;
            font-weight: 600;
        }
        .main {
            flex: 1;
            padding: 25px;
            overflow-y: auto;
            display: flex;
            flex-direction: column;
        }
        .seedloc-page-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
            margin-bottom: 22px;
        }
        .seedloc-page-header h2 {
            margin: 0;
            font-size: 22px;
            color: #0f172a;
        }
        .seedloc-page-header small {
            color: #64748b;
            display: block;
            margin-top: 4px;
        }
        @media (max-width: 768px) {
            .sidebar { width: 60px; }
            .main { padding: 14px; }
            .brand span, .nav span { display: none; }
            .brand { justify-content: center; padding: 15px; }
            .nav a { justify-content: center; padding: 15px; }
        }
CSS;
}

function admin_shell_sidebar($activeKey = '')
{
    $items = [
        ['key' => 'dashboard',  'href' => 'index.php?action=dashboard',              'icon' => 'fa-chart-pie',      'label' => 'Dashboard'],
        ['key' => 'monitor',    'href' => 'index.php?action=monitor',                'icon' => 'fa-bullseye',       'label' => 'Monitoring'],
        ['key' => 'map',        'href' => 'index.php?action=map',                    'icon' => 'fa-map-marked-alt', 'label' => 'Peta Sebaran'],
        ['key' => 'layers',     'href' => 'index.php?action=layers',                 'icon' => 'fa-layer-group',    'label' => 'Lapisan Overlay'],
        ['key' => 'projects',   'href' => 'index.php?action=list&table=projects',    'icon' => 'fa-folder-open',    'label' => 'Data Projects'],
        ['key' => 'groups',     'href' => 'index.php?action=groups',                 'icon' => 'fa-layer-group',    'label' => 'Kelola Grup Project'],
        ['key' => 'metadata',   'href' => 'index.php?action=metadata',               'icon' => 'fa-tags',           'label' => 'Kelola Metadata SANTI'],
        ['key' => 'geotags',    'href' => 'index.php?action=list&table=geotags',     'icon' => 'fa-leaf',           'label' => 'Data Geotags'],
        ['key' => 'gallery',    'href' => 'index.php?action=gallery',                'icon' => 'fa-images',         'label' => 'Galeri Foto'],
        ['key' => 'qr_status',  'href' => 'qr_status.php',                           'icon' => 'fa-qrcode',         'label' => 'QR &amp; Pemantauan'],
        ['key' => 'app_update', 'href' => 'app_update.php',                          'icon' => 'fa-mobile-alt',     'label' => 'Update Aplikasi (APK)'],
    ];

    echo '<nav class="sidebar">';
    echo '<div class="brand"><img src="https://seedloc.my.id/logo.png" width="32" alt="SeedLoc"> <span>SeedLoc</span></div>';
    echo '<ul class="nav">';
    foreach ($items as $it) {
        $cls = ($activeKey === $it['key']) ? 'active' : '';
        echo '<li><a href="' . htmlspecialchars($it['href']) . '" class="' . $cls . '"><i class="fas ' . $it['icon'] . '"></i> <span>' . $it['label'] . '</span></a></li>';
    }
    echo '<li style="border-top:1px solid #f0f0f0;margin:10px 0;"></li>';
    echo '<li><a href="index.php?action=users" class="' . ($activeKey === 'users' ? 'active' : '') . '"><i class="fas fa-user-shield"></i> <span>Admin Users</span></a></li>';
    echo '<li><a href="backup_db.php" target="_blank" style="color:#0277bd;"><i class="fas fa-database"></i> <span>Backup Database</span></a></li>';
    echo '<li><a href="index.php?action=logout" style="color:#d32f2f;"><i class="fas fa-sign-out-alt"></i> <span>Keluar</span></a></li>';
    echo '</ul>';
    echo '</nav>';
}
