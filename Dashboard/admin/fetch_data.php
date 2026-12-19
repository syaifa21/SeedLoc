<?php
// fetch_data.php - VERSI SHOW ALL (OPTIMIZED & FULL FEATURED)

$stats = [];
$list_data = [];
$monitoring_tables = [];
$loc_keys = [];

// Pagination Dasar (Hanya untuk Tampilan List Tabel & Galeri)
$page = (int)($_GET['page'] ?? 1); 
$per_page = 100; 
if ($page < 1) $page = 1;

// Cek apakah tabel project_groups sudah ada
$has_groups = false;
try {
    $pdo->query("SELECT 1 FROM project_groups LIMIT 1");
    $has_groups = true;
    
    // AUTO-MIGRATE: dicek sekali per sesi saja (sebelumnya SHOW COLUMNS tiap request)
    if (empty($_SESSION['groupId_checked'])) {
        try {
            $check_col = $pdo->query("SHOW COLUMNS FROM projects LIKE 'groupId'");
            if ($check_col->rowCount() == 0) {
                $res = $pdo->exec("ALTER TABLE projects ADD COLUMN groupId INT NULL");
                if ($res === false) {
                    $_SESSION['swal_error'] = "Gagal auto-migrate: " . print_r($pdo->errorInfo(), true);
                }
            }
            $_SESSION['groupId_checked'] = true;
        } catch (Exception $e) {
            $_SESSION['swal_error'] = "Exception auto-migrate: " . $e->getMessage();
        }
    }
    
} catch (Exception $e) {}

if ($has_groups) {
    // Ambil daftar grup manual untuk dropdown global
    $project_groups = $pdo->query("SELECT * FROM project_groups ORDER BY id DESC")->fetchAll();
} else {
    $project_groups = [];
}

// --- 1. DASHBOARD (Group by Manual groupId) ---
if ($action === 'dashboard') {
    $selected_group = $_GET['groupId'] ?? '';
    
    // Hanya jalankan query berat jika Grup sudah dipilih
    if ($selected_group !== '' && $has_groups) {
        $start_date = $_GET['start_date'] ?? '';
        $end_date = $_GET['end_date'] ?? '';
        $date_filter = "";
        $date_and = "";
        if (!empty($start_date) && !empty($end_date)) {
            // Rentang timestamp (bisa memakai index), bukan DATE(timestamp)
            $sd = $pdo->quote($start_date); $ed = $pdo->quote($end_date);
            $date_filter = " timestamp >= $sd AND timestamp < DATE_ADD($ed, INTERVAL 1 DAY) ";
            $date_and = " AND $date_filter ";
        }

        if ($selected_group === 'all') {
            $w = $date_filter ? "WHERE $date_filter" : "";
            $w_and = $date_and;

            $stats['geotags'] = $pdo->query("SELECT COUNT(id) FROM geotags $w")->fetchColumn();
            $stats['projects'] = $pdo->query("SELECT COUNT(projectId) FROM projects")->fetchColumn();
            
            $stats['cond'] = $pdo->query("SELECT `condition`, COUNT(id) FROM geotags $w GROUP BY `condition`")->fetchAll(PDO::FETCH_KEY_PAIR);
            $stats['daily'] = $pdo->query("SELECT DATE(timestamp), COUNT(id) FROM geotags WHERE timestamp >= DATE(NOW()) - INTERVAL 7 DAY $w_and GROUP BY DATE(timestamp)")->fetchAll(PDO::FETCH_KEY_PAIR);
            $stats['loc_stats'] = $pdo->query("SELECT locationName, COUNT(id) FROM geotags $w GROUP BY locationName ORDER BY COUNT(id) DESC ")->fetchAll(PDO::FETCH_KEY_PAIR);
            
            $sql_officers = "SELECT p.officers, COUNT(g.id) as total 
                             FROM projects p 
                             JOIN geotags g ON p.projectId = g.projectId 
                             WHERE p.officers IS NOT NULL AND p.officers != '' $w_and
                             GROUP BY p.officers 
                             ORDER BY total DESC LIMIT 100"; 
            $stats['officer_stats'] = $pdo->query($sql_officers)->fetchAll();
        } else {
            $gid = (int)$selected_group;
            $g_projects = $pdo->query("SELECT projectId FROM projects WHERE groupId = $gid")->fetchAll(PDO::FETCH_COLUMN);
            
            if (!empty($g_projects)) {
                $in_clause = implode(',', $g_projects);
                $w = "WHERE projectId IN ($in_clause) $date_and";
                $w_and = "AND projectId IN ($in_clause) $date_and";

                $stats['geotags'] = $pdo->query("SELECT COUNT(id) FROM geotags $w")->fetchColumn();
                $stats['projects'] = count($g_projects);
                
                $stats['cond'] = $pdo->query("SELECT `condition`, COUNT(id) FROM geotags $w GROUP BY `condition`")->fetchAll(PDO::FETCH_KEY_PAIR);
                $stats['daily'] = $pdo->query("SELECT DATE(timestamp), COUNT(id) FROM geotags WHERE timestamp >= DATE(NOW()) - INTERVAL 7 DAY $w_and GROUP BY DATE(timestamp)")->fetchAll(PDO::FETCH_KEY_PAIR);
                $stats['loc_stats'] = $pdo->query("SELECT locationName, COUNT(id) FROM geotags $w GROUP BY locationName ORDER BY COUNT(id) DESC ")->fetchAll(PDO::FETCH_KEY_PAIR);
                
                $sql_officers = "SELECT p.officers, COUNT(g.id) as total 
                                 FROM projects p 
                                 JOIN geotags g ON p.projectId = g.projectId 
                                 WHERE p.officers IS NOT NULL AND p.officers != '' AND g.projectId IN ($in_clause) $date_and
                                 GROUP BY p.officers 
                                 ORDER BY total DESC LIMIT 100"; 
                $stats['officer_stats'] = $pdo->query($sql_officers)->fetchAll();
            } else {
                $stats['geotags'] = 0; $stats['projects'] = 0;
                $stats['cond'] = []; $stats['daily'] = []; $stats['loc_stats'] = []; $stats['officer_stats'] = [];
            }
        }
    }
}

// --- 2. MONITORING TARGET ---
elseif ($action === 'monitor') {
    $target_config = []; 
    $json_file = __DIR__ . '/targets.json';
    if (file_exists($json_file)) {
        $json = json_decode(file_get_contents($json_file), true);
        if (json_last_error() === JSON_ERROR_NONE) $target_config = $json;
    }

    $w_mon = "";
    if (!empty($_GET['groupId']) && $_GET['groupId'] != 'all' && $has_groups) {
        $gid = (int)$_GET['groupId'];
        $w_mon = "WHERE projectId IN (SELECT projectId FROM projects WHERE groupId = $gid)";
    }

    // Ambil data realisasi dari database (Grouping)
    $raw_monitor = $pdo->query("SELECT locationName, itemType, COUNT(id) as total FROM geotags $w_mon GROUP BY locationName, itemType")->fetchAll();
    $real_data = [];

    // Proses pencocokan data real dengan target
    foreach ($raw_monitor as $row) {
        $loc = trim($row['locationName']);
        $item = trim($row['itemType']);
        $qty = $row['total'];

        $matched = false;
        if (isset($target_config[$loc])) {
            foreach ($target_config[$loc] as $t_name => $t_val) {
                // Pencocokan string itemType (case-insensitive)
                if (stripos($item, $t_name) !== false) {
                    $real_data[$loc][$t_name] = ($real_data[$loc][$t_name] ?? 0) + $qty;
                    $matched = true; break;
                }
            }
        }
        // Jika tidak ada di target, masukkan ke kategori lain-lain
        if (!$matched) $real_data[$loc][$item] = ($real_data[$loc][$item] ?? 0) + $qty;
    }

    // Susun tabel monitoring
    $idx = 0;
    foreach ($target_config as $loc => $targets) {
        $key = 'loc_'.$idx++; $loc_keys[$key] = $loc;
        $rows = [];
        foreach ($targets as $jenis => $tgt) {
            $real = $real_data[$loc][$jenis] ?? 0;
            $rows[] = ['jenis'=>$jenis, 'target'=>$tgt, 'real'=>$real, 'percent'=>($tgt>0?round(($real/$tgt)*100):0)];
        }
        if(isset($real_data[$loc])) {
            foreach($real_data[$loc] as $jenis => $val) {
                if(!isset($targets[$jenis])) $rows[] = ['jenis'=>$jenis.' <small style="color:red">(Lainnya)</small>', 'target'=>0, 'real'=>$val, 'percent'=>100];
            }
        }
        $monitoring_tables[$key] = $rows;
    }
}

// --- MANAJEMEN GRUP ---
elseif ($action == 'groups') {
    $unassigned_projects = [];
    $all_projects = [];
    try {
        if ($has_groups) {
            $unassigned_projects = $pdo->query("SELECT projectId, activityName FROM projects WHERE groupId IS NULL ORDER BY projectId DESC")->fetchAll(PDO::FETCH_ASSOC);
            $all_projects = $pdo->query("SELECT projectId, activityName FROM projects ORDER BY projectId DESC")->fetchAll(PDO::FETCH_ASSOC);
            
            foreach ($project_groups as &$g) {
                $g['projects'] = $pdo->query("SELECT projectId, activityName FROM projects WHERE groupId = " . (int)$g['id'])->fetchAll(PDO::FETCH_ASSOC);
            }
            unset($g); // BREAK THE REFERENCE BUG
        }
    } catch (Exception $e) {
        if(!isset($_SESSION['swal_error'])) {
            $_SESSION['swal_error'] = "Error loading group projects: " . $e->getMessage();
        }
    }
}

// --- 3. LIST DATA, USERS & MAP ---
elseif (in_array($action, ['list', 'gallery', 'map', 'users'])) {
    
    if ($action == 'users') {
        $list_data = $pdo->query("SELECT * FROM admin_users ORDER BY id DESC")->fetchAll();
    } 
    
    // --- QUERY KHUSUS PETA (SHOW ALL) ---
    elseif ($action == 'map') {
        // Grouping sudah ditangani oleh functions.php (buildWhere)
        
        list($where, $p) = buildWhere('geotags', $pdo);
        $w_sql = $where ? "WHERE ".implode(' AND ', $where) : "";
        
        // LIMIT BESAR (500.000) agar semua data muncul sesuai permintaan
        // Kolom dipilih spesifik untuk menghemat memori server
        $sql = "SELECT geotags.id, geotags.latitude, geotags.longitude, geotags.itemType, 
                       geotags.condition, geotags.photoPath, geotags.locationName,
                       geotags.details, geotags.timestamp, geotags.projectId, 
                       projects.officers 
                FROM geotags 
                LEFT JOIN projects ON geotags.projectId = projects.projectId 
                $w_sql 
                ORDER BY geotags.id DESC 
                LIMIT 500000"; 
        
        // Trik optimasi PHP: Unbuffered Query untuk dataset besar
        $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        $stmt = $pdo->prepare($sql); 
        $stmt->execute($p); 
        $map_data = $stmt->fetchAll();
        $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true); // Kembalikan setting default
    } 
    
    // --- QUERY LIST TABEL & GALERI (PAGINATION) ---
    else {
        list($where, $p) = buildWhere($table, $pdo);
        $w_sql = $where ? "WHERE ".implode(' AND ', $where) : "";
        $offset = ($page - 1) * $per_page;

        if ($table == 'geotags') {
            $base_sql = get_unified_geotags_base_sql($pdo);
            // Hitung total baris untuk pagination
            $count_sql = "SELECT COUNT(*) FROM $base_sql AS geotags LEFT JOIN projects ON geotags.projectId = projects.projectId $w_sql";
            $stmt = $pdo->prepare($count_sql);
            if(!empty($where)) $stmt->execute($p); else $stmt->execute();
            $total_rows = $stmt->fetchColumn();

            // Ambil data halaman aktif
            $sql = "SELECT geotags.*, projects.officers 
                    FROM $base_sql AS geotags 
                    LEFT JOIN projects ON geotags.projectId = projects.projectId 
                    $w_sql 
                    ORDER BY geotags.timestamp DESC, geotags.raw_id DESC 
                    LIMIT $per_page OFFSET $offset";
            
            $stmt = $pdo->prepare($sql); $stmt->execute($p); $list_data = $stmt->fetchAll();
            
            // Dropdown filter project
            if ($action === 'list') $projects_list = $pdo->query("SELECT p.projectId, p.locationName, p.activityName, p.groupId, pg.name AS groupName FROM projects p LEFT JOIN project_groups pg ON pg.id = p.groupId ORDER BY p.projectId DESC LIMIT 100")->fetchAll();

        } 
        // --- DAFTAR LIST (Data Projects) ---
        elseif ($action == 'list' && $table == 'projects') {
            $pub_cfg_file = __DIR__ . '/../public_group.json';
            $pub_cfg = file_exists($pub_cfg_file) ? json_decode(file_get_contents($pub_cfg_file), true) : [];
            $active_public_gid = $pub_cfg['groupId'] ?? 'all';
            $selected_proj_group = $_GET['groupId'] ?? (($has_groups && $active_public_gid !== 'all' && !empty($active_public_gid)) ? (string)$active_public_gid : 'all');
            $proj_search = trim((string)($_GET['search'] ?? ''));

            $proj_where = [];
            $proj_params = [];
            if ($has_groups) {
                if ($selected_proj_group === 'unassigned') {
                    $proj_where[] = "(projects.groupId IS NULL OR projects.groupId = 0)";
                } elseif ($selected_proj_group !== 'all' && $selected_proj_group !== '' && is_numeric($selected_proj_group)) {
                    $proj_where[] = "projects.groupId = ?";
                    $proj_params[] = (int)$selected_proj_group;
                }
            }
            if ($proj_search !== '') {
                $proj_where[] = "(CAST(projects.projectId AS CHAR) LIKE ? OR projects.activityName LIKE ? OR projects.locationName LIKE ? OR projects.officers LIKE ?)";
                $like = '%' . $proj_search . '%';
                array_push($proj_params, $like, $like, $like, $like);
            }
            $proj_w_sql = $proj_where ? ("WHERE " . implode(" AND ", $proj_where)) : "";

            if ($has_groups) {
                $sql = "SELECT projects.*, project_groups.name as groupName FROM projects LEFT JOIN project_groups ON projects.groupId = project_groups.id $proj_w_sql ORDER BY projectId DESC";
                $unassigned_project_count = (int)$pdo->query("SELECT COUNT(*) FROM projects WHERE groupId IS NULL OR groupId = 0")->fetchColumn();
            } else {
                $sql = "SELECT * FROM projects $proj_w_sql ORDER BY projectId DESC";
                $unassigned_project_count = 0;
            }
            $stmtProj = $pdo->prepare($sql);
            $stmtProj->execute($proj_params);
            $list_data = $stmtProj->fetchAll();
        }
        else {
            // Logic umum untuk tabel lain (misal: projects)
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM `$table` $w_sql"); $stmt->execute($p); $total_rows = $stmt->fetchColumn();
            $stmt = $pdo->prepare("SELECT * FROM `$table` $w_sql ORDER BY `$pk` DESC LIMIT $per_page OFFSET $offset");
            $stmt->execute($p); $list_data = $stmt->fetchAll();
        }
        $total_pages = ceil($total_rows / $per_page);
    }
}
?>