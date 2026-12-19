<?php
// actions.php - FULL RECODE

require_once 'config.php';
require_once 'functions.php';

// --- HELPER: SMART REDIRECT ---
function get_redirect_smart($table) {
    $params = ['action' => 'list', 'table' => $table];
    $filters = ['search', 'page', 'projectId', 'condition', 'start_date', 'end_date', 'locationName', 'itemType', 'has_photo', 'is_duplicate'];
    
    foreach($filters as $key) {
        // Ambil dari POST ret_* (yang di-inject JS)
        if(isset($_POST['ret_'.$key]) && $_POST['ret_'.$key] !== '') {
            $params[$key] = $_POST['ret_'.$key];
        }
    }
    return '?' . http_build_query($params);
}

// --- 1. EXPORT HANDLER (GET/POST) ---
// [FIXED] Menangani request dari JS Fetch (POST)
// actions.php (Bagian Export Full)

if ($action === 'export_full' || (isset($_POST['action']) && $_POST['action'] === 'export_full')) {
    
    // Setting Server Biar Kuat
    set_time_limit(0); 
    ini_set('memory_limit', '1024M');
    ignore_user_abort(true);
    session_write_close(); 

    if (session_status() === PHP_SESSION_NONE) session_start();
    if (!isset($_SESSION['auth']) || $_SESSION['auth'] !== true) {
        http_response_code(401); echo json_encode(['status'=>'error']); exit;
    }

    $type = $_REQUEST['type'] ?? 'csv';
    list($where, $params) = buildWhere('geotags', $pdo);

    // --- CASE 1: CLIENT SIDE (Minta JSON Daftar Foto) ---
    // --- CASE 1: CLIENT SIDE - GET JSON PHOTOS ---
    if ($type === 'get_json_photos') {
        header('Content-Type: application/json');
        
        $base_sql = get_unified_geotags_base_sql($pdo);
        // Cek apakah request dari checkbox (Selected IDs) atau Filter
        if (isset($_POST['selected_ids']) && !empty($_POST['selected_ids'])) {
             $ids = $_POST['selected_ids'];
             $geoIds = [];
             $monIds = [];
             foreach ($ids as $val) {
                 $val = trim((string)$val);
                 if (strpos($val, 'm_') === 0) $monIds[] = (int)substr($val, 2);
                 else $geoIds[] = (int)ltrim($val, 'g_');
             }
             $unionParts = [];
             $pExec = [];
             if (!empty($geoIds)) {
                 $phG = implode(',', array_fill(0, count($geoIds), '?'));
                 $unionParts[] = "SELECT 'geotag' AS source_table, id, raw_id, itemType, photoPath, locationName, timestamp FROM $base_sql AS g WHERE g.source_table = 'geotag' AND g.raw_id IN ($phG) AND g.photoPath IS NOT NULL AND g.photoPath != ''";
                 $pExec = array_merge($pExec, $geoIds);
             }
             if (!empty($monIds)) {
                 $phM = implode(',', array_fill(0, count($monIds), '?'));
                 $unionParts[] = "SELECT 'monitoring' AS source_table, id, raw_id, itemType, photoPath, locationName, timestamp FROM $base_sql AS m WHERE m.source_table = 'monitoring' AND m.raw_id IN ($phM) AND m.photoPath IS NOT NULL AND m.photoPath != ''";
                 $pExec = array_merge($pExec, $monIds);
             }
             if (empty($unionParts)) {
                 echo json_encode(['status' => 'success', 'data' => []]);
                 exit;
             }
             $sql = implode(" UNION ALL ", $unionParts);
             $stmt = $pdo->prepare($sql);
             $stmt->execute($pExec);
        } else {
             $sql = "SELECT geotags.source_table, geotags.id, geotags.raw_id, geotags.itemType, geotags.photoPath, geotags.locationName, geotags.timestamp 
                     FROM $base_sql AS geotags 
                     LEFT JOIN projects ON geotags.projectId = projects.projectId " . ($where ? "WHERE " . implode(' AND ', $where) : "") . " 
                     AND geotags.photoPath IS NOT NULL AND geotags.photoPath != ''";
             $stmt = $pdo->prepare($sql);
             $stmt->execute($params);
        }

        $photos = [];
        while($r = $stmt->fetch()) {
            $prefix = ($r['source_table'] ?? '') === 'monitoring' ? 'M' : 'G';
            $cleanLoc  = preg_replace('/[^A-Za-z0-9]/', '_', $r['locationName'] ?? '');
            $cleanType = preg_replace('/[^A-Za-z0-9]/', '_', $r['itemType'] ?? '');
            $date = date('Y-m-d', strtotime($r['timestamp']));
            $finalName = $cleanLoc . '_' . $cleanType . '_' . $date . '_' . $prefix . '_' . ($r['raw_id'] ?? $r['id']) . '.jpg';

            $photos[] = [
                'name' => $finalName,
                'url'  => get_photo_url($r['photoPath'], $photo_base_url)
            ];
        }
        echo json_encode(['status' => 'success', 'data' => $photos]);
        exit;
    }

    // --- CASE 2: CLIENT SIDE - GET JSON FULL (Untuk PDF/CSV/KML Client) ---
    if ($type === 'get_json_full') {
        while (ob_get_level()) ob_end_clean();
        header('Content-Type: application/json');

        try {
            list($where, $params) = buildWhere('geotags', $pdo);
            $base_sql = get_unified_geotags_base_sql($pdo);
            
            if (isset($_POST['selected_ids']) && !empty($_POST['selected_ids'])) {
                 $ids = $_POST['selected_ids'];
                 $geoIds = [];
                 $monIds = [];
                 foreach ($ids as $val) {
                     $val = trim((string)$val);
                     if (strpos($val, 'm_') === 0) $monIds[] = (int)substr($val, 2);
                     else $geoIds[] = (int)ltrim($val, 'g_');
                 }
                 $unionParts = [];
                 $pExec = [];
                 if (!empty($geoIds)) {
                     $phG = implode(',', array_fill(0, count($geoIds), '?'));
                     $unionParts[] = "SELECT geotags.*, projects.officers FROM $base_sql AS geotags LEFT JOIN projects ON geotags.projectId = projects.projectId WHERE geotags.source_table = 'geotag' AND geotags.raw_id IN ($phG)";
                     $pExec = array_merge($pExec, $geoIds);
                 }
                 if (!empty($monIds)) {
                     $phM = implode(',', array_fill(0, count($monIds), '?'));
                     $unionParts[] = "SELECT geotags.*, projects.officers FROM $base_sql AS geotags LEFT JOIN projects ON geotags.projectId = projects.projectId WHERE geotags.source_table = 'monitoring' AND geotags.raw_id IN ($phM)";
                     $pExec = array_merge($pExec, $monIds);
                 }
                 if (empty($unionParts)) {
                     echo json_encode(['status' => 'success', 'data' => []]);
                     exit;
                 }
                 $sql = implode(" UNION ALL ", $unionParts) . " ORDER BY timestamp DESC, raw_id DESC";
                 $stmt = $pdo->prepare($sql);
                 $stmt->execute($pExec);
            } else {
                 $sql = "SELECT geotags.*, projects.officers 
                         FROM $base_sql AS geotags 
                         LEFT JOIN projects ON geotags.projectId = projects.projectId " . ($where ? "WHERE " . implode(' AND ', $where) : "") . " 
                         ORDER BY geotags.timestamp DESC, geotags.raw_id DESC";
                 $stmt = $pdo->prepare($sql);
                 $stmt->execute($params);
            }

            $data = [];
            while($r = $stmt->fetch()) {
                $r['full_photo_url'] = get_photo_url($r['photoPath'], $photo_base_url);
                $data[] = $r;
            }
            
            echo json_encode(['status' => 'success', 'data' => $data]);
            
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        }
        exit;
    }
    // --- END TAMBAHAN BARU ---
    // --- CASE 2: SERVER SIDE (Langsung Download File) ---
    // Siapkan query custom untuk fungsi export_data
    $custom_query = [ 
        'custom_where' => $where ? "WHERE " . implode(' AND ', $where) : "", 
        'params' => $params 
    ];

    if (in_array($type, ['csv', 'download_zip', 'kml'])) {
        // Ambil ID jika request dari checkbox bulk action
        $ids = $_POST['selected_ids'] ?? [];
        
        // Panggil fungsi export server side
        // Jika $ids ada isinya, dia export selected. Jika kosong, dia export filtered ($custom_query)
        export_data($pdo, $ids, $type, $photo_base_url, $photo_dir, empty($ids) ? $custom_query : null);
        exit;
    }
}

// --- 2. LOGOUT ---
if ($action === 'logout') { 
    session_destroy(); 
    header('Location: ?action=login'); 
    exit; 
}

// --- 3. POST REQUESTS HANDLING ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    
    // A. LOGIN SYSTEM
    if (isset($_POST['login'])) {
        $stmt = $pdo->prepare("SELECT * FROM admin_users WHERE username = ?"); 
        $stmt->execute([$_POST['username']??'']); 
        $user = $stmt->fetch();
        
        if ($user && password_verify($_POST['password']??'', $user['password_hash'])) {
            $_SESSION['auth'] = true; 
            $_SESSION['auth_time'] = time();
            $_SESSION['admin_id'] = $user['id']; 
            $_SESSION['admin_username'] = $user['username']; 
            $_SESSION['admin_role'] = $user['role'];
            $_SESSION['swal_success'] = "Selamat Datang, " . $user['username']; 
            header('Location: index.php'); exit;
        } else { 
            $_SESSION['swal_error'] = 'Username atau Password salah'; 
        }
    }

    // B. CSRF SECURITY CHECK
    if (isset($_POST['csrf_token'])) {
        if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
            die('CSRF Validation Failed. Silakan refresh halaman.');
        }
        require_auth();

        // --- MANAJEMEN METADATA SANTI ---
        if (isset($_POST['update_metadata'])) {
            if (!is_admin()) { 
                $_SESSION['swal_error'] = "Akses Ditolak! Hanya Admin."; 
                header("Location: ?action=metadata"); exit; 
            }
            $treeTypesText = $_POST['treeTypes'] ?? '';
            $locationsText = $_POST['locations'] ?? '';
            
            // Bersihkan baris & format rapi
            $rawTrees = preg_split('/[\r\n]+/', $treeTypesText);
            $rawLocs = preg_split('/[\r\n]+/', $locationsText);

            $cleanList = function($raw) {
                $unique = [];
                $lowerSeen = [];
                $hasLainnya = false;
                foreach ($raw as $item) {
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

            $cleanTrees = $cleanList($rawTrees);
            $cleanLocs = $cleanList($rawLocs);
            
            // 1. Simpan ke DATABASE (Tabel santi_metadata) agar permanen & tahan izin folder
            $dbSaved = false;
            try {
                $pdo->exec("CREATE TABLE IF NOT EXISTS santi_metadata (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    type VARCHAR(50) NOT NULL,
                    name VARCHAR(255) NOT NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    UNIQUE KEY uq_type_name (type, name)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

                $pdo->beginTransaction();
                $pdo->exec("DELETE FROM santi_metadata WHERE type = 'treeTypes'");
                $stmtTree = $pdo->prepare("INSERT INTO santi_metadata (type, name) VALUES ('treeTypes', ?)");
                foreach ($cleanTrees as $t) {
                    $stmtTree->execute([$t]);
                }

                $pdo->exec("DELETE FROM santi_metadata WHERE type = 'locations'");
                $stmtLoc = $pdo->prepare("INSERT INTO santi_metadata (type, name) VALUES ('locations', ?)");
                foreach ($cleanLocs as $l) {
                    $stmtLoc->execute([$l]);
                }
                $pdo->commit();
                $dbSaved = true;
            } catch (Exception $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
            }

            // 2. Simpan ke FILE metadata.php (Semua kemungkinan path folder)
            $content = "<?php\n// api/metadata.php - SANTI (Satu Sumber Data Inti)\n\n";
            $content .= "\$meta = [\n    'treeTypes' => [\n";
            foreach($cleanTrees as $t) {
                $content .= "        '" . addslashes($t) . "',\n";
            }
            $content .= "    ],\n    'locations' => [\n";
            foreach($cleanLocs as $l) {
                $content .= "        '" . addslashes($l) . "',\n";
            }
            $content .= "    ]\n];\n\n";
            $content .= "// Jika file ini diakses langsung melalui HTTP request\n";
            $content .= "if (php_sapi_name() !== 'cli' && isset(\$_SERVER['SCRIPT_FILENAME']) && realpath(__FILE__) === realpath(\$_SERVER['SCRIPT_FILENAME'])) {\n";
            $content .= "    header('Content-Type: application/json; charset=utf-8');\n";
            $content .= "    header('Access-Control-Allow-Origin: *');\n";
            $content .= "    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');\n";
            $content .= "    header('Access-Control-Allow-Headers: Content-Type, Authorization, X-API-KEY');\n";
            $content .= "    echo json_encode([\n";
            $content .= "        'success' => true,\n";
            $content .= "        'data' => [\n";
            $content .= "            'treeTypes' => array_values(array_unique(array_filter(\$meta['treeTypes']))),\n";
            $content .= "            'locations' => array_values(array_unique(array_filter(\$meta['locations'])))\n";
            $content .= "        ]\n";
            $content .= "    ]);\n";
            $content .= "    exit;\n";
            $content .= "}\n\n";
            $content .= "return \$meta;\n?>";

            $candidates = [
                __DIR__ . '/../../api/metadata.php',
                __DIR__ . '/../api/metadata.php',
                __DIR__ . '/api/metadata.php',
                dirname(dirname(__DIR__)) . '/api/metadata.php',
                dirname(__DIR__) . '/api/metadata.php'
            ];
            $fileSaved = false;
            foreach ($candidates as $targetPath) {
                $dir = dirname($targetPath);
                if (is_dir($dir)) {
                    if (@file_put_contents($targetPath, $content) !== false) {
                        $fileSaved = true;
                    }
                }
            }

            if ($dbSaved || $fileSaved) {
                $_SESSION['swal_success'] = "Metadata SANTI berhasil diperbarui! Sinkron dengan Database & Aplikasi.";
            } else {
                $_SESSION['swal_error'] = "Gagal menyimpan file metadata. Periksa izin folder/file (Permission).";
            }
            header("Location: ?action=metadata"); exit;
        }

        // --- MANAJEMEN GRUP ---
        if (isset($_POST['create_group'])) {
            $name = trim($_POST['name'] ?? '');
            $desc = trim($_POST['description'] ?? '');
            if (!empty($name)) {
                try {
                    $stmt = $pdo->prepare("INSERT INTO project_groups (name, description) VALUES (?, ?)");
                    $stmt->execute([$name, $desc]);
                    $new_gid = $pdo->lastInsertId();
                    
                    $count = 0;
                    if (isset($_POST['projectIds']) && is_array($_POST['projectIds'])) {
                        $upd = $pdo->prepare("UPDATE projects SET groupId = ? WHERE projectId = ?");
                        foreach ($_POST['projectIds'] as $pid) {
                            if (!empty($pid)) {
                                $upd->execute([$new_gid, $pid]);
                                $count++;
                            }
                        }
                    }
                    
                    $msg = "Grup baru berhasil dibuat!";
                    if($count > 0) $msg = "Grup baru berhasil dibuat dan $count Project telah ditambahkan!";
                    $_SESSION['swal_success'] = $msg;
                } catch (Exception $e) {
                    $_SESSION['swal_error'] = "Gagal membuat grup: " . $e->getMessage();
                }
            }
            header("Location: ?action=groups"); exit;
        }
        
        if (isset($_POST['edit_group'])) {
            $id = (int)$_POST['edit_group'];
            $name = trim($_POST['name'] ?? '');
            $desc = trim($_POST['description'] ?? '');
            if (!empty($name)) {
                try {
                    $stmt = $pdo->prepare("UPDATE project_groups SET name = ?, description = ? WHERE id = ?");
                    $stmt->execute([$name, $desc, $id]);
                    
                    if (isset($_POST['update_projects']) && $_POST['update_projects'] == '1') {
                        // Reset group assignments for this group
                        $pdo->exec("UPDATE projects SET groupId = NULL WHERE groupId = $id");
                        
                        // Re-assign checked projects
                        $count = 0;
                        if (isset($_POST['projectIds']) && is_array($_POST['projectIds'])) {
                            $upd = $pdo->prepare("UPDATE projects SET groupId = ? WHERE projectId = ?");
                            foreach ($_POST['projectIds'] as $pid) {
                                if (!empty($pid)) {
                                    $upd->execute([$id, $pid]);
                                    $count++;
                                }
                            }
                        }
                        $_SESSION['swal_success'] = "Grup berhasil diperbarui dengan $count Project di dalamnya!";
                    } else {
                        $_SESSION['swal_success'] = "Grup berhasil diperbarui!";
                    }
                } catch (Exception $e) {
                    $_SESSION['swal_error'] = "Gagal mengupdate grup: " . $e->getMessage();
                }
            }
            header("Location: ?action=groups"); exit;
        }
        
        if (isset($_POST['delete_group'])) {
            $id = (int)$_POST['delete_group'];
            $pdo->exec("UPDATE projects SET groupId = NULL WHERE groupId = $id");
            $pdo->exec("DELETE FROM project_groups WHERE id = $id");
            $_SESSION['swal_success'] = "Grup berhasil dihapus!";
            header("Location: ?action=groups"); exit;
        }
        
        if (isset($_POST['add_project_group'])) {
            $gid = (int)$_POST['add_project_group'];
            
            try {
                if (isset($_POST['projectIds']) && is_array($_POST['projectIds'])) {
                    $count = 0;
                    $upd = $pdo->prepare("UPDATE projects SET groupId = ? WHERE projectId = ?");
                    foreach ($_POST['projectIds'] as $pid) {
                        if (!empty($pid)) {
                            $upd->execute([$gid, $pid]);
                            $count++;
                        }
                    }
                    $_SESSION['swal_success'] = "$count Project berhasil ditambahkan ke grup!";
                }
            } catch (Exception $e) {
                $_SESSION['swal_error'] = "Gagal assign project: " . $e->getMessage();
            }
            
            header("Location: ?action=groups"); exit;
        }
        
        if (isset($_POST['remove_project_group'])) {
            $pid = (int)$_POST['remove_project_group'];
            $pdo->exec("UPDATE projects SET groupId = NULL WHERE projectId = $pid");
            $_SESSION['swal_success'] = "Project berhasil dikeluarkan dari grup!";
            header("Location: ?action=groups"); exit;
        }

        if (isset($_POST['set_public_group'])) {
            $gid = $_POST['set_public_group'] === 'all' ? 'all' : (int)$_POST['set_public_group'];
            $gname = 'Semua Grup';
            if ($gid !== 'all') {
                $stmt_name = $pdo->prepare("SELECT name FROM project_groups WHERE id = ?");
                $stmt_name->execute([$gid]);
                $fetched_name = $stmt_name->fetchColumn();
                if ($fetched_name) $gname = $fetched_name;
            }
            $public_group_cfg = __DIR__ . '/../public_group.json';
            @file_put_contents($public_group_cfg, json_encode([
                'groupId' => $gid,
                'groupName' => $gname,
                'updated_at' => date('Y-m-d H:i:s')
            ], JSON_PRETTY_PRINT));
            $_SESSION['swal_success'] = "Grup '$gname' berhasil disetel untuk tampilan Dashboard Publik!";
            header("Location: ?action=groups"); exit;
        }

        // C. KML LAYER UPLOAD
        if (isset($_POST['upload_kml']) || isset($_POST['delete_kml'])) {
            if (!is_admin()) { 
                $_SESSION['swal_error'] = "Akses Ditolak! Hanya Admin."; 
                header("Location: ?action=layers"); exit; 
            }
            
            if (isset($_POST['delete_kml'])) {
                if (file_exists($kml_file_path)) unlink($kml_file_path);
                $_SESSION['swal_success'] = "Layer berhasil dihapus.";
            } else {
                $file = $_FILES['kml_file']; 
                $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
                
                if ($file['error'] !== UPLOAD_ERR_OK) { 
                    $_SESSION['swal_error'] = "Upload Error Code: " . $file['error']; 
                } elseif ($ext === 'kml') { 
                    move_uploaded_file($file['tmp_name'], $kml_file_path); 
                    $_SESSION['swal_success'] = "File KML berhasil dipasang!"; 
                } elseif ($ext === 'kmz') {
                    $zip = new ZipArchive;
                    if ($zip->open($file['tmp_name']) === TRUE) {
                        $found = false;
                        for($i=0; $i<$zip->numFiles; $i++) {
                            if(strtolower(pathinfo($zip->getNameIndex($i), PATHINFO_EXTENSION))==='kml') { 
                                copy("zip://".$file['tmp_name']."#".$zip->getNameIndex($i), $kml_file_path); 
                                $_SESSION['swal_success'] = "File KMZ berhasil diekstrak!"; 
                                $found = true; break; 
                            }
                        } 
                        $zip->close();
                        if(!$found) $_SESSION['swal_error'] = "File KML tidak ditemukan dalam KMZ.";
                    } else { $_SESSION['swal_error'] = "Gagal membuka file KMZ."; }
                } else { $_SESSION['swal_error'] = "Format file harus .kml atau .kmz"; }
            }
            header("Location: ?action=layers"); exit;
        }

        // D. CREATE / UPDATE DATA
        if (isset($_POST['update']) || isset($_POST['create'])) {
            try {
                $id = $_POST[$pk] ?? null; 
                
                if ($table == 'projects') {
                    if (isset($_POST['create'])) {
                        $pdo->prepare("INSERT INTO projects (projectId, activityName, locationName, officers, status, groupId) VALUES (?,?,?,?,?,?)")
                            ->execute([$_POST['projectId'], $_POST['activityName'], $_POST['locationName'], $_POST['officers'], $_POST['status'], !empty($_POST['groupId']) ? (int)$_POST['groupId'] : null]);
                    } else {
                        $pdo->prepare("UPDATE projects SET activityName=?, locationName=?, officers=?, status=?, groupId=? WHERE projectId=?")
                            ->execute([$_POST['activityName'], $_POST['locationName'], $_POST['officers'], $_POST['status'], !empty($_POST['groupId']) ? (int)$_POST['groupId'] : null, $id]);
                    }
                } elseif ($table == 'admin_users') {
                    $username = trim($_POST['username']); 
                    $role = $_POST['role'];
                    if (isset($_POST['create'])) {
                        $hash = password_hash($_POST['password'], PASSWORD_DEFAULT);
                        $pdo->prepare("INSERT INTO admin_users (username, password_hash, role) VALUES (?, ?, ?)")->execute([$username, $hash, $role]);
                    } else {
                        if (!empty($_POST['password'])) {
                            $hash = password_hash($_POST['password'], PASSWORD_DEFAULT);
                            $pdo->prepare("UPDATE admin_users SET username=?, role=?, password_hash=? WHERE id=?")->execute([$username, $role, $hash, $id]);
                        } else {
                            $pdo->prepare("UPDATE admin_users SET username=?, role=? WHERE id=?")->execute([$username, $role, $id]);
                        }
                    }
                    $_SESSION['swal_success'] = "Data User Tersimpan"; 
                    header("Location: ?action=users"); exit; 
                } elseif ($table == 'geotags') {
                    $params = [$_POST['itemType'], $_POST['condition'], $_POST['details'], $_POST['locationName'], $_POST['latitude'], $_POST['longitude'], $_POST['isSynced'], $_POST['projectId'] ?? 0];
                    if (isset($_POST['create'])) {
                        $pdo->prepare("INSERT INTO geotags (itemType, `condition`, details, locationName, latitude, longitude, isSynced, projectId) VALUES (?,?,?,?,?,?,?,?)")->execute($params);
                    } else {
                        $params[] = $id; 
                        $pdo->prepare("UPDATE geotags SET itemType=?, `condition`=?, details=?, locationName=?, latitude=?, longitude=?, isSynced=?, projectId=? WHERE id=?")->execute($params);
                    }
                }
                
                $_SESSION['swal_success'] = "Data Berhasil Disimpan"; 
                if ($table == 'admin_users') header("Location: ?action=users");
                else header("Location: " . get_redirect_smart($table)); 
                exit;
            } catch(Exception $e) { $_SESSION['swal_error'] = "Database Error: " . $e->getMessage(); }
        }

        // G. GENERATE BLANKO
        if (isset($_POST['generate_blanko'])) {
            try {
                $projectId = (int)$_POST['projectId'];
                $count = (int)$_POST['blanko_count'];
                
                if ($count > 0 && $projectId > 0) {
                    if ($count > 10000) { $count = 10000; }
                    qr_ensure_schema($pdo);
                    $stmt = $pdo->prepare("INSERT INTO qr_blanks (projectId, status) VALUES (?, 'unused')");
                    
                    $pdo->beginTransaction();
                    $generated_ids = [];
                    for ($i = 0; $i < $count; $i++) {
                        $stmt->execute([$projectId]);
                        $generated_ids[] = $pdo->lastInsertId();
                    }
                    $pdo->commit();
                    
                    if (isset($_POST['ajax'])) {
                        header('Content-Type: application/json');
                        echo json_encode(['success' => true, 'qr_ids' => $generated_ids, 'projectId' => $projectId, 'message' => "$count QR Blanko berhasil dibuat untuk Project #$projectId!"]);
                        exit;
                    }
                    
                    $_SESSION['swal_success'] = "$count QR Blanko berhasil dibuat untuk Project #$projectId!";
                    
                    // Render HTML form to post to print_qr.php (Fallback non-AJAX)
                    echo "<!DOCTYPE html><html><head><title>Menyiapkan QR...</title>";
                    echo "<style>body{font-family:sans-serif; text-align:center; padding-top:100px;} .btn{background:#2E7D32; color:white; padding:12px 24px; border:none; border-radius:6px; cursor:pointer; font-size:16px; margin-top:20px;}</style>";
                    echo "</head><body>";
                    echo "<h2>Memproses $count QR Blanko...</h2>";
                    echo "<p>Mohon tunggu sebentar, Anda akan diarahkan ke halaman cetak.</p>";
                    echo "<form id='printForm' action='print_qr.php' method='POST'>";
                    echo "<input type='hidden' name='qr_ids_json' value='" . htmlspecialchars(json_encode($generated_ids)) . "'>";
                    echo "<input type='hidden' name='qr_projectId' value='$projectId'>";
                    echo "<button type='submit' id='fallbackBtn' class='btn' style='display:none;'>Lanjutkan ke Halaman Cetak</button>";
                    echo "</form>";
                    echo "<script>";
                    echo "if (window.opener) { window.opener.location.reload(); }";
                    echo "setTimeout(function() {";
                    echo "  document.getElementById('printForm').submit();";
                    echo "  setTimeout(function() { document.getElementById('fallbackBtn').style.display = 'inline-block'; }, 1000);";
                    echo "}, 500);";
                    echo "</script>";
                    echo "</body></html>";
                    exit;
                } else {
                    if (isset($_POST['ajax'])) {
                        header('Content-Type: application/json');
                        echo json_encode(['success' => false, 'message' => 'Data tidak valid.']);
                        exit;
                    }
                    $_SESSION['swal_error'] = "Data tidak valid.";
                }
            } catch (Exception $e) {
                if (isset($_POST['ajax'])) {
                    header('Content-Type: application/json');
                    echo json_encode(['success' => false, 'message' => 'Gagal membuat Blanko: ' . $e->getMessage()]);
                    exit;
                }
                $_SESSION['swal_error'] = "Gagal membuat Blanko: " . $e->getMessage();
            }
            header("Location: ?action=list&table=projects");
            exit;
        }

        // E. DELETE SINGLE
        if (isset($_POST['delete'])) {
            try {
                $id = trim($_POST['delete_id'] ?? '');
                if ($table == 'geotags') {
                    if (strpos($id, 'm_') === 0) {
                        $monId = (int)substr($id, 2);
                        $r = $pdo->query("SELECT photoPath FROM monitoring_logs WHERE id=$monId")->fetch();
                        if ($r && $r['photoPath']) {
                            $filePath = $photo_dir . basename($r['photoPath']);
                            if (file_exists($filePath)) @unlink($filePath);
                        }
                        $pdo->prepare("DELETE FROM monitoring_logs WHERE id = ?")->execute([$monId]);
                    } else {
                        $geoId = (int)ltrim($id, 'g_');
                        $r = $pdo->query("SELECT photoPath FROM geotags WHERE id=$geoId")->fetch();
                        if ($r && $r['photoPath']) {
                            $filePath = $photo_dir . basename($r['photoPath']);
                            if (file_exists($filePath)) @unlink($filePath);
                        }
                        $pdo->prepare("DELETE FROM geotags WHERE id = ?")->execute([$geoId]);
                    }
                } else {
                    $pdo->prepare("DELETE FROM `$table` WHERE `$pk` = ?")->execute([$id]);
                }
                $_SESSION['swal_success'] = "Data Berhasil Dihapus"; 
                if ($table == 'admin_users') header("Location: ?action=users"); 
                else header("Location: " . get_redirect_smart($table)); 
                exit;
            } catch(Exception $e) { $_SESSION['swal_error'] = $e->getMessage(); }
        }

        // F. BULK ACTIONS
        if (isset($_POST['bulk_action'])) {
            $ids = $_POST['selected_ids'] ?? []; 
            $type = $_POST['bulk_action_type'] ?? '';
            
            if (!empty($ids)) {
                // Aksi Download/Export (Selected Checkboxes)
                if (in_array($type, ['download_zip', 'export_csv', 'export_kml']) && $table == 'geotags') {
                    $exportType = ($type=='download_zip') ? 'download_zip' : (($type=='export_kml') ? 'kml' : 'csv');
                    set_time_limit(0); ini_set('memory_limit', '1024M');
                    export_data($pdo, $ids, $exportType, $photo_base_url, $photo_dir);
                    exit;
                }
                
                // Aksi Cetak QR Massal dari Data Geotags Terpilih
                if ($type == 'print_qr' && $table == 'geotags') {
                    echo "<!DOCTYPE html><html><head><title>Mempersiapkan Cetak QR...</title>";
                    echo "<style>body{font-family:sans-serif;text-align:center;padding-top:80px;}</style></head><body>";
                    echo "<h3>Mempersiapkan " . count($ids) . " QR Code...</h3>";
                    echo "<form id='printGeotagQr' action='print_qr.php' method='POST'>";
                    foreach ($ids as $val) {
                        $cleanId = (int)preg_replace('/[^0-9]/', '', $val);
                        if ($cleanId > 0) {
                            echo "<input type='hidden' name='qr_ids[]' value='$cleanId'>";
                        }
                    }
                    echo "</form>";
                    echo "<script>document.getElementById('printGeotagQr').submit();</script>";
                    echo "</body></html>";
                    exit;
                }

                // Aksi Edit Massal
                if ($type == 'mass_edit_type' && $table == 'geotags') {
                    $newType = $_POST['new_tree_type'] ?? '';
                    if (!empty($newType)) {
                        $geoIds = [];
                        foreach ($ids as $val) {
                            if (strpos($val, 'm_') !== 0) {
                                $geoIds[] = (int)ltrim($val, 'g_');
                            }
                        }
                        if (!empty($geoIds)) {
                            $placeholders = implode(',', array_fill(0, count($geoIds), '?')); 
                            $params = array_merge([$newType], $geoIds);
                            $pdo->prepare("UPDATE geotags SET itemType = ? WHERE id IN ($placeholders)")->execute($params);
                            $_SESSION['swal_success'] = count($geoIds) . " data penanaman berhasil diubah jenisnya.";
                        } else {
                            $_SESSION['swal_error'] = "Jenis pohon hanya dapat diubah pada data Tanam Awal.";
                        }
                    } else { $_SESSION['swal_error'] = "Pilih jenis pohon baru!"; }
                } 
                
                // Aksi Hapus Massal
                elseif ($type == 'delete_selected') {
                    if ($table == 'geotags') {
                        $geoIds = [];
                        $monIds = [];
                        foreach ($ids as $val) {
                            if (strpos($val, 'm_') === 0) {
                                $monIds[] = (int)substr($val, 2);
                            } else {
                                $geoIds[] = (int)ltrim($val, 'g_');
                            }
                        }
                        if (!empty($geoIds)) {
                            $placeholders = implode(',', array_fill(0, count($geoIds), '?'));
                            $stmt = $pdo->prepare("SELECT photoPath FROM geotags WHERE id IN ($placeholders)");
                            $stmt->execute($geoIds);
                            while($r = $stmt->fetch()) {
                                if($r['photoPath']) {
                                    $filePath = $photo_dir . basename($r['photoPath']);
                                    if(file_exists($filePath)) @unlink($filePath);
                                }
                            }
                            $pdo->prepare("DELETE FROM geotags WHERE id IN ($placeholders)")->execute($geoIds);
                        }
                        if (!empty($monIds)) {
                            $placeholders = implode(',', array_fill(0, count($monIds), '?'));
                            $stmt = $pdo->prepare("SELECT photoPath FROM monitoring_logs WHERE id IN ($placeholders)");
                            $stmt->execute($monIds);
                            while($r = $stmt->fetch()) {
                                if($r['photoPath']) {
                                    $filePath = $photo_dir . basename($r['photoPath']);
                                    if(file_exists($filePath)) @unlink($filePath);
                                }
                            }
                            $pdo->prepare("DELETE FROM monitoring_logs WHERE id IN ($placeholders)")->execute($monIds);
                        }
                        $_SESSION['swal_success'] = count($ids) . " data berhasil dihapus.";
                    } else {
                        $placeholders = implode(',', array_fill(0, count($ids), '?'));
                        $pdo->prepare("DELETE FROM `$table` WHERE `$pk` IN ($placeholders)")->execute($ids);
                        $_SESSION['swal_success'] = count($ids) . " data berhasil dihapus.";
                    }
                }
                header("Location: " . get_redirect_smart($table)); exit;
            }
        }
    }
}
if ($action !== 'login') require_auth();
?>