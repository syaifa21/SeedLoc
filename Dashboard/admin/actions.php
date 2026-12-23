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
                header("Location: index.php?action=metadata&meta_groupId=" . $metaGroupId); exit; 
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
            $metaGroupId = isset($_POST['meta_groupId']) ? (int)$_POST['meta_groupId'] : 0;
            
            // 1. Simpan ke DATABASE (Tabel santi_metadata per Group Project)
            $dbSaved = false;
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
                    try { $pdo->exec("ALTER TABLE santi_metadata DROP INDEX uq_type_name"); } catch (Exception $e) {}
                    try { $pdo->exec("ALTER TABLE santi_metadata ADD UNIQUE KEY uq_group_type_name (groupId, type, name)"); } catch (Exception $e) {}
                }

                $pdo->beginTransaction();
                $delTree = $pdo->prepare("DELETE FROM santi_metadata WHERE groupId = ? AND type = 'treeTypes'");
                $delTree->execute([$metaGroupId]);
                $stmtTree = $pdo->prepare("INSERT INTO santi_metadata (groupId, type, name) VALUES (?, 'treeTypes', ?)");
                foreach ($cleanTrees as $t) {
                    $stmtTree->execute([$metaGroupId, $t]);
                }

                $delLoc = $pdo->prepare("DELETE FROM santi_metadata WHERE groupId = ? AND type = 'locations'");
                $delLoc->execute([$metaGroupId]);
                $stmtLoc = $pdo->prepare("INSERT INTO santi_metadata (groupId, type, name) VALUES (?, 'locations', ?)");
                foreach ($cleanLocs as $l) {
                    $stmtLoc->execute([$metaGroupId, $l]);
                }
                $pdo->commit();
                $dbSaved = true;
            } catch (Exception $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
            }

            // Jika menyimpan untuk Global (groupId = 0), update juga file metadata.php sebagai fallback
            if ($metaGroupId > 0 && $dbSaved) {
                $_SESSION['swal_success'] = "Metadata SANTI untuk Group Project #$metaGroupId berhasil disimpan (" . count($cleanTrees) . " jenis pohon, " . count($cleanLocs) . " lokasi).";
                header("Location: index.php?action=metadata&meta_groupId=" . $metaGroupId);
                exit;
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
            header("Location: index.php?action=metadata&meta_groupId=" . $metaGroupId); exit;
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
                    if (function_exists('ensure_3mode_columns')) {
                        ensure_3mode_columns($pdo);
                    }
                    $areaHaVal = trim((string)($_POST['areaHa'] ?? ''));
                    $desaKecVal = trim((string)($_POST['desaKecamatan'] ?? ''));
                    if (isset($_POST['create'])) {
                        $reqPid = (int)($_POST['projectId'] ?? 0);
                        $finalPid = $reqPid;
                        $pidAdjusted = false;
                        $needNewPid = ($finalPid <= 0);
                        if (!$needNewPid) {
                            $chkPid = $pdo->prepare("SELECT COUNT(*) FROM projects WHERE projectId = ?");
                            $chkPid->execute([$finalPid]);
                            if ((int)$chkPid->fetchColumn() > 0) {
                                $needNewPid = true;
                            }
                        }
                        if ($needNewPid) {
                            $maxPid = (int)$pdo->query("SELECT COALESCE(MAX(projectId), 100) FROM projects")->fetchColumn();
                            $finalPid = max(101, $maxPid + 1);
                            $chkLoop = $pdo->prepare("SELECT COUNT(*) FROM projects WHERE projectId = ?");
                            while (true) {
                                $chkLoop->execute([$finalPid]);
                                if ((int)$chkLoop->fetchColumn() === 0) break;
                                $finalPid++;
                            }
                            $pidAdjusted = ($reqPid > 0 && $finalPid !== $reqPid);
                        }
                        $pdo->prepare("INSERT INTO projects (projectId, activityName, locationName, officers, status, groupId, areaHa, desaKecamatan) VALUES (?,?,?,?,?,?,?,?)")
                            ->execute([$finalPid, $_POST['activityName'], $_POST['locationName'], $_POST['officers'], $_POST['status'], !empty($_POST['groupId']) ? (int)$_POST['groupId'] : null, $areaHaVal, $desaKecVal]);
                        if ($pidAdjusted) {
                            $_SESSION['swal_success'] = "Data Project #$finalPid Tersimpan (ID #$reqPid sudah terpakai, otomatis dialihkan ke #$finalPid)";
                            header("Location: " . get_redirect_smart($table));
                            exit;
                        }
                    } else {
                        $pdo->prepare("UPDATE projects SET activityName=?, locationName=?, officers=?, status=?, groupId=?, areaHa=?, desaKecamatan=? WHERE projectId=?")
                            ->execute([$_POST['activityName'], $_POST['locationName'], $_POST['officers'], $_POST['status'], !empty($_POST['groupId']) ? (int)$_POST['groupId'] : null, $areaHaVal, $desaKecVal, $id]);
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

        // D2. MASS CREATE PROJECTS
        if (isset($_POST['mass_create_projects'])) {
            try {
                $rawGroupId = $_POST['groupId'] ?? '';
                $groupId = (!empty($rawGroupId) && $rawGroupId !== '__new__' && (int)$rawGroupId > 0) ? (int)$rawGroupId : null;
                $newGroupName = trim((string)($_POST['new_group_name'] ?? ''));
                $newGroupDesc = trim((string)($_POST['new_group_desc'] ?? ''));
                $conflictMode = (string)($_POST['conflict_mode'] ?? 'auto_increment');
                $syncSantiLoc = !empty($_POST['sync_santi_locations']);
                $redirectTarget = !empty($_POST['redirect_to']) ? (string)$_POST['redirect_to'] : '?action=list&table=projects';

                // Pastikan tabel/kolom pendukung tersedia SEBELUM beginTransaction (karena DDL di MySQL memicu implicit commit)
                try {
                    $pdo->exec("CREATE TABLE IF NOT EXISTS project_groups (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        name VARCHAR(255) NOT NULL,
                        description TEXT DEFAULT NULL,
                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
                    if ($pdo->query("SHOW COLUMNS FROM projects LIKE 'groupId'")->rowCount() === 0) {
                        $pdo->exec("ALTER TABLE projects ADD COLUMN groupId INT NULL");
                    }
                    if ($syncSantiLoc) {
                        $pdo->exec("CREATE TABLE IF NOT EXISTS santi_metadata (
                            id INT AUTO_INCREMENT PRIMARY KEY,
                            groupId INT NOT NULL DEFAULT 0,
                            type VARCHAR(50) NOT NULL,
                            name VARCHAR(255) NOT NULL,
                            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                            UNIQUE KEY uq_group_type_name (groupId, type, name)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
                    }
                } catch (Exception $e) {}

                $pdo->beginTransaction();

                // Jika Admin memilih buat Group Project baru sekaligus
                if ($newGroupName !== '') {
                    $stGrp = $pdo->prepare("INSERT INTO project_groups (name, description) VALUES (?, ?)");
                    $stGrp->execute([$newGroupName, $newGroupDesc]);
                    $groupId = (int)$pdo->lastInsertId();
                }

                // Ambil daftar projectId yang sudah ada di database
                $existingMap = [];
                $maxProjectId = 100;
                $stEx = $pdo->query("SELECT projectId FROM projects");
                while ($pidVal = $stEx->fetchColumn()) {
                    $pInt = (int)$pidVal;
                    $existingMap[$pInt] = true;
                    if ($pInt > $maxProjectId) $maxProjectId = $pInt;
                }
                $nextAutoId = $maxProjectId + 1;

                // Ambil item dari JSON payload atau array form
                $items = [];
                $rawJson = trim((string)($_POST['projects_json'] ?? ''));
                if ($rawJson !== '') {
                    $decoded = json_decode($rawJson, true);
                    if (is_array($decoded)) {
                        $items = $decoded;
                    }
                }
                if (empty($items) && isset($_POST['mc_activityName']) && is_array($_POST['mc_activityName'])) {
                    $pids = $_POST['mc_projectId'] ?? [];
                    $acts = $_POST['mc_activityName'] ?? [];
                    $locs = $_POST['mc_locationName'] ?? [];
                    $offs = $_POST['mc_officers'] ?? [];
                    $stts = $_POST['mc_status'] ?? [];
                    foreach ($acts as $idx => $actVal) {
                        $items[] = [
                            'projectId'    => $pids[$idx] ?? 0,
                            'activityName' => $actVal,
                            'locationName' => $locs[$idx] ?? '',
                            'officers'     => $offs[$idx] ?? '',
                            'status'       => $stts[$idx] ?? 'Active',
                        ];
                    }
                }

                if (empty($items)) {
                    throw new Exception("Tidak ada baris Project yang valid untuk disimpan.");
                }

                $stInsert = $pdo->prepare("INSERT INTO projects (projectId, activityName, locationName, officers, status, groupId) VALUES (?, ?, ?, ?, ?, ?)");
                $stUpdate = $pdo->prepare("UPDATE projects SET activityName = ?, locationName = ?, officers = ?, status = ?, groupId = ? WHERE projectId = ?");

                $createdCount = 0;
                $updatedCount = 0;
                $skippedCount = 0;
                $newLocations = [];

                foreach ($items as $row) {
                    $actName  = trim((string)($row['activityName'] ?? ''));
                    $locName  = trim((string)($row['locationName'] ?? ''));
                    $officers = trim((string)($row['officers'] ?? ''));
                    $rawSt    = trim((string)($row['status'] ?? 'Active'));
                    $status   = in_array($rawSt, ['Active', 'Completed', 'Inactive'], true) ? ($rawSt === 'Inactive' ? 'Completed' : $rawSt) : 'Active';
                    $rowGid   = !empty($row['groupId']) ? (int)$row['groupId'] : $groupId;
                    $reqPid   = (int)($row['projectId'] ?? 0);

                    // Lewati baris yang benar-benar kosong
                    if ($actName === '' && $locName === '' && $officers === '') {
                        continue;
                    }
                    if ($actName === '') $actName = $locName !== '' ? ('Penanaman ' . $locName) : 'Kegiatan Penanaman';
                    if ($locName === '') $locName = '-';
                    if ($officers === '') $officers = 'Tim Lapangan';

                    if ($reqPid <= 0) {
                        while (isset($existingMap[$nextAutoId])) { $nextAutoId++; }
                        $reqPid = $nextAutoId;
                        $nextAutoId++;
                    } elseif (isset($existingMap[$reqPid])) {
                        if ($conflictMode === 'skip') {
                            $skippedCount++;
                            continue;
                        } elseif ($conflictMode === 'update') {
                            $stUpdate->execute([$actName, $locName, $officers, $status, $rowGid, $reqPid]);
                            $updatedCount++;
                            if ($locName !== '' && $locName !== '-') $newLocations[] = $locName;
                            continue;
                        } else {
                            // auto_increment: cari ID kosong berikutnya
                            while (isset($existingMap[$nextAutoId])) { $nextAutoId++; }
                            $reqPid = $nextAutoId;
                            $nextAutoId++;
                        }
                    }

                    $stInsert->execute([$reqPid, $actName, $locName, $officers, $status, $rowGid]);
                    $existingMap[$reqPid] = true;
                    $createdCount++;
                    if ($locName !== '' && $locName !== '-') {
                        $newLocations[] = $locName;
                    }
                }

                // Sinkronisasi lokasi baru ke tabel santi_metadata jika diaktifkan
                if ($syncSantiLoc && !empty($newLocations)) {
                    try {
                        $targetMetaGid = $groupId ? (int)$groupId : 0;
                        $stMeta = $pdo->prepare("INSERT IGNORE INTO santi_metadata (groupId, type, name) VALUES (?, 'locations', ?)");
                        foreach (array_unique($newLocations) as $nl) {
                            $stMeta->execute([$targetMetaGid, $nl]);
                        }
                    } catch (Exception $e) {}
                }

                if ($pdo->inTransaction()) {
                    $pdo->commit();
                }

                $summary = [];
                if ($createdCount > 0) $summary[] = "$createdCount Project baru berhasil dibuat";
                if ($updatedCount > 0) $summary[] = "$updatedCount Project diperbarui";
                if ($skippedCount > 0) $summary[] = "$skippedCount dilewati";
                $_SESSION['swal_success'] = !empty($summary) ? implode(', ', $summary) . '!' : 'Tidak ada project yang ditambahkan.';
                header("Location: " . $redirectTarget);
                exit;
            } catch (Exception $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $_SESSION['swal_error'] = "Gagal Mass Create Project: " . $e->getMessage();
                header("Location: ?action=list&table=projects");
                exit;
            }
        }

        // G. GENERATE BLANKO (Global di dalam Group Project: siap dipakai di lokasi & project mana pun dalam grup)
        if (isset($_POST['generate_blanko'])) {
            try {
                $projectId = (int)($_POST['projectId'] ?? 0);
                $groupId = isset($_POST['groupId']) && $_POST['groupId'] !== '' ? (int)$_POST['groupId'] : null;
                $count = (int)($_POST['blanko_count'] ?? 0);

                qr_ensure_schema($pdo);
                try {
                    if ($pdo->query("SHOW COLUMNS FROM `qr_blanks` LIKE 'groupId'")->rowCount() === 0) {
                        $pdo->exec("ALTER TABLE `qr_blanks` ADD COLUMN `groupId` int(11) DEFAULT NULL AFTER `projectId`");
                    }
                    if ($pdo->query("SHOW COLUMNS FROM `qr_blanks` LIKE 'locationName'")->rowCount() === 0) {
                        $pdo->exec("ALTER TABLE `qr_blanks` ADD COLUMN `locationName` varchar(150) NOT NULL DEFAULT '' AFTER `groupId`");
                    }
                    $pdo->exec("ALTER TABLE `qr_blanks` MODIFY COLUMN `projectId` int(11) NOT NULL DEFAULT 0");
                } catch (Throwable $e) {}

                // Ambil groupId & groupName dari project jika dipanggil dari baris project tertentu
                $groupName = '';
                if ($projectId > 0) {
                    $pSt = $pdo->prepare("SELECT p.groupId, pg.name AS groupName FROM projects p LEFT JOIN project_groups pg ON pg.id = p.groupId WHERE p.projectId = ?");
                    $pSt->execute([$projectId]);
                    $pRow = $pSt->fetch(PDO::FETCH_ASSOC);
                    if ($pRow) {
                        if (($groupId === null || $groupId <= 0) && !empty($pRow['groupId'])) {
                            $groupId = (int)$pRow['groupId'];
                        }
                        $groupName = trim((string)($pRow['groupName'] ?? ''));
                    }
                }
                if ($groupName === '' && $groupId !== null && $groupId > 0) {
                    $gSt = $pdo->prepare("SELECT name FROM project_groups WHERE id = ?");
                    $gSt->execute([$groupId]);
                    $groupName = trim((string)$gSt->fetchColumn());
                }

                // Jika sudah punya groupId, set projectId = 0 agar QR bersifat GLOBAL di seluruh lokasi & project dalam Group Project tersebut
                $storedProjectId = ($groupId !== null && $groupId > 0) ? 0 : $projectId;

                if ($count > 0 && (($groupId !== null && $groupId > 0) || $projectId > 0)) {
                    if ($count > 10000) { $count = 10000; }
                    $stmt = $pdo->prepare("INSERT INTO qr_blanks (projectId, groupId, locationName, status) VALUES (?, ?, '', 'unused')");

                    $pdo->beginTransaction();
                    $generated_ids = [];
                    for ($i = 0; $i < $count; $i++) {
                        $stmt->execute([$storedProjectId, $groupId]);
                        $generated_ids[] = $pdo->lastInsertId();
                    }
                    $pdo->commit();

                    $targetLabel = $groupName !== '' ? "Group Project '$groupName' (Global Semua Lokasi)" : ($groupId > 0 ? "Group Project #$groupId" : "Project #$projectId");
                    if (isset($_POST['ajax'])) {
                        header('Content-Type: application/json');
                        echo json_encode([
                            'success' => true,
                            'qr_ids' => $generated_ids,
                            'projectId' => $storedProjectId,
                            'groupId' => $groupId,
                            'groupName' => $groupName,
                            'message' => "$count QR Blanko 4×4 cm berhasil dibuat untuk $targetLabel!"
                        ]);
                        exit;
                    }

                    $_SESSION['swal_success'] = "$count QR Blanko 4×4 cm berhasil dibuat untuk $targetLabel!";

                    // Render HTML form to post to print_qr.php (Fallback non-AJAX)
                    echo "<!DOCTYPE html><html><head><title>Menyiapkan QR...</title>";
                    echo "<style>body{font-family:sans-serif; text-align:center; padding-top:100px;} .btn{background:#2E7D32; color:white; padding:12px 24px; border:none; border-radius:6px; cursor:pointer; font-size:16px; margin-top:20px;}</style>";
                    echo "</head><body>";
                    echo "<h2>Memproses $count QR Blanko 4&times;4 cm...</h2>";
                    echo "<p>Mohon tunggu sebentar, Anda akan diarahkan ke halaman cetak.</p>";
                    echo "<form id='printForm' action='print_qr.php' method='POST'>";
                    echo "<input type='hidden' name='qr_ids_json' value='" . htmlspecialchars(json_encode($generated_ids)) . "'>";
                    echo "<input type='hidden' name='qr_projectId' value='$storedProjectId'>";
                    if ($groupId !== null) {
                        echo "<input type='hidden' name='qr_groupId' value='" . (int)$groupId . "'>";
                    }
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
                        echo json_encode(['success' => false, 'message' => 'Pilih Group Project terlebih dahulu dan masukkan jumlah QR.']);
                        exit;
                    }
                    $_SESSION['swal_error'] = "Pilih Group Project terlebih dahulu dan masukkan jumlah QR.";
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
                elseif ($type == 'mass_move_group' && $table == 'projects') {
                    $targetGid = isset($_POST['bulk_group_id']) && $_POST['bulk_group_id'] !== '' ? (int)$_POST['bulk_group_id'] : null;
                    $placeholders = implode(',', array_fill(0, count($ids), '?'));
                    $params = array_merge([$targetGid], array_map('intval', $ids));
                    $pdo->prepare("UPDATE projects SET groupId = ? WHERE projectId IN ($placeholders)")->execute($params);
                    $_SESSION['swal_success'] = count($ids) . " Project berhasil dipindahkan grupnya.";
                }
                elseif ($type == 'export_selected_projects' && $table == 'projects') {
                    $cleanPids = array_values(array_filter(array_map('intval', $ids), function($v) { return $v > 0; }));
                    if (!empty($cleanPids)) {
                        $ph = implode(',', array_fill(0, count($cleanPids), '?'));
                        $sqlExp = "SELECT p.projectId, COALESCE(pg.name, 'Unassigned') AS groupName, p.activityName, p.locationName, p.officers, p.status,
                                          (SELECT COUNT(*) FROM geotags g WHERE g.projectId = p.projectId) AS totalGeotags
                                   FROM projects p
                                   LEFT JOIN project_groups pg ON pg.id = p.groupId
                                   WHERE p.projectId IN ($ph)
                                   ORDER BY p.projectId DESC";
                        $stExp = $pdo->prepare($sqlExp);
                        $stExp->execute($cleanPids);
                        $expRows = $stExp->fetchAll(PDO::FETCH_ASSOC);

                        if (ob_get_length()) ob_end_clean();
                        header('Content-Type: text/csv; charset=utf-8');
                        header('Content-Disposition: attachment; filename="Export_Projects_Terpilih_' . date('Y-m-d') . '.csv"');
                        $out = fopen('php://output', 'w');
                        fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
                        fputcsv($out, ['ID Project', 'Grup Kegiatan', 'Nama Kegiatan', 'Lokasi Project', 'Petugas', 'Status', 'Total Data Geotag']);
                        foreach ($expRows as $er) {
                            fputcsv($out, [
                                $er['projectId'],
                                $er['groupName'],
                                $er['activityName'],
                                $er['locationName'],
                                $er['officers'],
                                $er['status'],
                                $er['totalGeotags'],
                            ]);
                        }
                        fclose($out);
                        exit;
                    }
                }
                elseif ($type == 'mass_change_status' && $table == 'projects') {
                    $newStatus = in_array(($_POST['bulk_project_status'] ?? ''), ['Active', 'Completed'], true) ? $_POST['bulk_project_status'] : 'Active';
                    $placeholders = implode(',', array_fill(0, count($ids), '?'));
                    $params = array_merge([$newStatus], array_map('intval', $ids));
                    $pdo->prepare("UPDATE projects SET status = ? WHERE projectId IN ($placeholders)")->execute($params);
                    $_SESSION['swal_success'] = count($ids) . " Project berhasil diubah statusnya menjadi $newStatus.";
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