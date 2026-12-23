<?php
function get_photo_url($path, $base) {
    $path = trim($path ?? '');
    if (empty($path)) return '';
    // Jika path sudah berupa URL lengkap (http/https), pakai itu
    if (strpos($path, 'http') === 0) return $path;
    // Jika path relatif, gabungkan dengan base URL API
    return $base . $path;
}
function build_url($params = []) {
    $current = $_GET;
 
    $reset_triggers = ['search', 'condition', 'projectId', 'locationName', 'itemType', 'has_photo', 'is_duplicate', 'entry_type'];
    foreach($reset_triggers as $trigger) {
        if(isset($params[$trigger]) && !isset($params['page'])) {
            unset($current['page']);
        }
    }
    $query = array_merge($current, $params);
    return '?' . http_build_query($query);
}
// --- CHECKPOINT DOWNLOAD ---
// Kunci cakupan (scope) sebuah export agar checkpoint tidak tercampur:
//   'all' = tanpa filter, 'p12' = Project #12, 'g3' = Grup #3, null = ada filter lain (tidak dilacak).
function export_scope_key() {
    $in = $_REQUEST;
    $active = [];
    foreach (['search','condition','projectId','groupId','locationName','itemType','has_photo','start_date','end_date','is_duplicate','entry_type'] as $k) {
        if (!empty($in[$k]) && $in[$k] != 'all') $active[] = $k;
    }
    if (!$active) return 'all';
    if (in_array('projectId', $active, true)) {
        // groupId "sticky" dari session tidak relevan jika project sudah dipilih
        $others = array_diff($active, ['projectId', 'groupId']);
        return $others ? null : 'p' . (int)$in['projectId'];
    }
    if ($active === ['groupId']) return 'g' . (int)$in['groupId'];
    return null;
}
function ensure_3mode_columns($pdo) {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        if ($pdo->query("SHOW COLUMNS FROM geotags LIKE 'activityMode'")->rowCount() === 0) {
            $pdo->exec("ALTER TABLE geotags ADD COLUMN activityMode varchar(32) NOT NULL DEFAULT 'penanaman'");
        }
        if ($pdo->query("SHOW COLUMNS FROM geotags LIKE 'plotNumber'")->rowCount() === 0) {
            $pdo->exec("ALTER TABLE geotags ADD COLUMN plotNumber varchar(64) NOT NULL DEFAULT ''");
        }
        if ($pdo->query("SHOW COLUMNS FROM geotags LIKE 'subType'")->rowCount() === 0) {
            $pdo->exec("ALTER TABLE geotags ADD COLUMN subType varchar(64) NOT NULL DEFAULT ''");
        }
        if ($pdo->query("SHOW COLUMNS FROM geotags LIKE 'countQty'")->rowCount() === 0) {
            $pdo->exec("ALTER TABLE geotags ADD COLUMN countQty int(11) DEFAULT NULL");
        }
        if ($pdo->query("SHOW COLUMNS FROM monitoring_logs LIKE 'plotNumber'")->rowCount() === 0) {
            $pdo->exec("ALTER TABLE monitoring_logs ADD COLUMN plotNumber varchar(64) NOT NULL DEFAULT ''");
        }
        $pCols = [];
        $stP = $pdo->query("SHOW COLUMNS FROM projects");
        while ($pr = $stP->fetch(PDO::FETCH_ASSOC)) {
            $pCols[strtolower($pr['Field'])] = true;
        }
        $pAdds = [];
        if (empty($pCols['areaha']))        $pAdds[] = "ADD COLUMN areaHa varchar(64) NOT NULL DEFAULT ''";
        if (empty($pCols['desakecamatan'])) $pAdds[] = "ADD COLUMN desaKecamatan varchar(255) NOT NULL DEFAULT ''";
        if (!empty($pAdds)) {
            $pdo->exec("ALTER TABLE projects " . implode(", ", $pAdds));
        }
    } catch (Throwable $e) {}
}

function get_unified_geotags_base_sql($pdo) {
    // Pastikan schema tabel penunjang sudah ada
    if (function_exists('qr_ensure_schema')) {
        qr_ensure_schema($pdo);
    }
    ensure_3mode_columns($pdo);
    $cutoff = function_exists('qr_legacy_cutoff') ? qr_legacy_cutoff($pdo) : 0;

    return "(
        SELECT 
            'geotag' AS source_table,
            g.id AS raw_id,
            CONCAT('G-', g.id) AS display_id,
            g.id AS id,
            g.id AS geotag_id,
            COALESCE(qb.id, CASE WHEN g.id <= $cutoff THEN g.id ELSE NULL END) AS qrId,
            g.projectId,
            g.itemType,
            g.locationName,
            g.latitude,
            g.longitude,
            g.timestamp,
            g.`condition`,
            g.photoPath,
            g.details,
            COALESCE(p.officers, '-') AS officers,
            COALESCE(NULLIF(g.activityMode, ''), 'penanaman') AS activityMode,
            COALESCE(g.plotNumber, '') AS plotNumber,
            COALESCE(g.subType, '') AS subType,
            g.countQty,
            g.heightCm,
            g.diameterCm,
            CASE
                WHEN g.activityMode = 'pemantauan' THEN 'Pemantauan'
                WHEN g.activityMode = 'penilaian' THEN 'Penilaian'
                ELSE 'Penanaman'
            END AS entry_type,
            CONCAT('g_', g.id) AS composite_id
        FROM geotags g
        LEFT JOIN projects p ON g.projectId = p.projectId
        LEFT JOIN qr_blanks qb ON qb.geotagId = g.id

        UNION ALL

        SELECT 
            'monitoring' AS source_table,
            m.id AS raw_id,
            CONCAT('M-', m.id) AS display_id,
            m.id AS id,
            m.geotagId AS geotag_id,
            m.qrId AS qrId,
            m.projectId,
            COALESCE(g.itemType, 'Pohon') AS itemType,
            COALESCE(g.locationName, p.locationName, '-') AS locationName,
            COALESCE(m.latitude, g.latitude) AS latitude,
            COALESCE(m.longitude, g.longitude) AS longitude,
            m.timestamp,
            COALESCE(m.`condition`, g.`condition`, '-') AS `condition`,
            m.photoPath,
            m.details,
            COALESCE(p.officers, '-') AS officers,
            'pemantauan' AS activityMode,
            COALESCE(m.plotNumber, '') AS plotNumber,
            'Tanaman' AS subType,
            NULL AS countQty,
            m.heightCm,
            m.diameterCm,
            'Pemantauan' AS entry_type,
            CONCAT('m_', m.id) AS composite_id
        FROM monitoring_logs m
        LEFT JOIN geotags g ON m.geotagId = g.id
        LEFT JOIN projects p ON m.projectId = p.projectId
    )";
}

// Semua varian ZIP dianggap satu jenis; CSV/KML/GeoJSON/PDF masing-masing punya checkpoint sendiri.
function export_type_key($type) {
    $type = (string)$type;
    if (strpos($type, 'download_zip') === 0) return 'zip';
    return preg_replace('/[^a-z0-9_]/', '', strtolower($type)) ?: 'csv';
}
function buildWhere($table, $pdo) {
    $where = []; 
    $p = [];

    $input = $_REQUEST; 

    if (!empty($input['search'])) { 
        $raw = trim($input['search']);
        if (is_numeric($raw)) {
            if ($table == 'geotags') {
                $where[] = "(geotags.id = ? OR geotags.projectId = ? OR geotags.qrId = ? OR geotags.geotag_id = ?)";
                $p = array_merge($p, [$raw, $raw, $raw, $raw]);
            } elseif ($table == 'projects') {
                $where[] = "(projectId = ?)"; 
                $p[] = $raw;
            }
        } 
        // Jika input teks, cari menggunakan LIKE
        else {
            $s = "%{$raw}%";
            if ($table == 'geotags') { 
                $where[] = "(geotags.itemType LIKE ? OR geotags.locationName LIKE ? OR geotags.details LIKE ? OR geotags.plotNumber LIKE ? OR geotags.officers LIKE ? OR projects.officers LIKE ?)"; 
                $p = array_merge($p, [$s, $s, $s, $s, $s, $s]);
            } 
            elseif ($table == 'projects') { 
                $where[] = "(activityName LIKE ? OR locationName LIKE ? OR officers LIKE ?)"; 
                $p = array_merge($p, [$s, $s, $s]);
            }
        }
    }

    // --- 2. FILTERING STANDARD (Geotags) ---
    if ($table == 'geotags') {
        // Filter Mode Kegiatan (Penanaman vs Pemantauan vs Penilaian)
        if (!empty($input['entry_type']) && $input['entry_type'] !== 'all') {
            if ($input['entry_type'] === 'tanam' || $input['entry_type'] === 'penanaman') {
                $where[] = "(COALESCE(NULLIF(geotags.activityMode, ''), 'penanaman') = 'penanaman')";
            } elseif ($input['entry_type'] === 'monitoring' || $input['entry_type'] === 'pemantauan') {
                $where[] = "(geotags.activityMode = 'pemantauan')";
            } elseif ($input['entry_type'] === 'penilaian') {
                $where[] = "(geotags.activityMode = 'penilaian')";
            }
        }

        // Filter Kondisi
        if (!empty($input['condition']) && $input['condition'] != 'all') { 
            $where[] = "geotags.`condition`=?"; $p[] = $input['condition']; 
        }

        // Filter Nomor Plot
        if (!empty($input['plot_number']) && $input['plot_number'] !== 'all') {
            $where[] = "geotags.plotNumber = ?"; $p[] = $input['plot_number'];
        }

        // Filter Sub-Tipe / Fase Penilaian
        if (!empty($input['sub_type']) && $input['sub_type'] !== 'all') {
            $where[] = "geotags.subType = ?"; $p[] = $input['sub_type'];
        }

        // Filter Petugas / Surveyor
        if (!empty($input['officer_filter']) && $input['officer_filter'] !== 'all') {
            $where[] = "(COALESCE(NULLIF(geotags.officerName, ''), projects.officers, '') LIKE ?)";
            $p[] = '%' . $input['officer_filter'] . '%';
        }

        // Filter Status QR (Dengan QR vs Tanpa QR)
        if (!empty($input['qr_status']) && $input['qr_status'] !== 'all') {
            if ($input['qr_status'] === 'with_qr') {
                $where[] = "((geotags.qrToken IS NOT NULL AND geotags.qrToken != '') OR EXISTS (SELECT 1 FROM qr_blanks qbf WHERE qbf.geotagId = geotags.id))";
            } elseif ($input['qr_status'] === 'no_qr') {
                $where[] = "((geotags.qrToken IS NULL OR geotags.qrToken = '') AND NOT EXISTS (SELECT 1 FROM qr_blanks qbf WHERE qbf.geotagId = geotags.id))";
            }
        }

        // Filter Ukuran (Tinggi / Diameter)
        if (!empty($input['size_filter']) && $input['size_filter'] !== 'all') {
            if ($input['size_filter'] === 'h_lt_50') {
                $where[] = "(geotags.heightCm IS NOT NULL AND geotags.heightCm < 50)";
            } elseif ($input['size_filter'] === 'h_50_100') {
                $where[] = "(geotags.heightCm IS NOT NULL AND geotags.heightCm >= 50 AND geotags.heightCm <= 100)";
            } elseif ($input['size_filter'] === 'h_gt_100') {
                $where[] = "(geotags.heightCm IS NOT NULL AND geotags.heightCm > 100)";
            } elseif ($input['size_filter'] === 'd_lt_10') {
                $where[] = "(geotags.diameterCm IS NOT NULL AND geotags.diameterCm < 10)";
            } elseif ($input['size_filter'] === 'd_gte_10') {
                $where[] = "(geotags.diameterCm IS NOT NULL AND geotags.diameterCm >= 10)";
            }
        }
        
        // Filter Project ID
        if (!empty($input['projectId']) && $input['projectId'] != 'all') { 
            $where[] = "geotags.projectId=?"; $p[] = $input['projectId']; 
        }

        // Batas ID untuk export bertahap (checkpoint): hanya data baru (> since_id) dan snapshot (<= max_id)
        if (!empty($input['since_id']) && ctype_digit((string)$input['since_id'])) {
            $where[] = "geotags.id > ?"; $p[] = (int)$input['since_id'];
        }
        if (!empty($input['max_id']) && ctype_digit((string)$input['max_id'])) {
            $where[] = "geotags.id <= ?"; $p[] = (int)$input['max_id'];
        }
        
        // Filter Group ID (Grup Manual) - Diresolusi ke ID project agar pakai Index DB cepat
        if (!empty($input['groupId']) && $input['groupId'] !== 'all') { 
            try {
                $stG = $pdo->prepare("SELECT projectId FROM projects WHERE groupId = ?");
                $stG->execute([$input['groupId']]);
                $pids = $stG->fetchAll(PDO::FETCH_COLUMN);
                if (!empty($pids)) {
                    $inPlaceholders = implode(',', array_fill(0, count($pids), '?'));
                    $where[] = "geotags.projectId IN ($inPlaceholders)";
                    foreach ($pids as $pid) {
                        $p[] = $pid;
                    }
                } else {
                    $where[] = "1=0"; // Tidak ada project di grup ini
                }
            } catch (Throwable $e) {
                $where[] = "geotags.projectId IN (SELECT projectId FROM projects WHERE groupId=?)"; 
                $p[] = $input['groupId']; 
            }
        }
        
        // Filter Lokasi
        if (!empty($input['locationName']) && $input['locationName'] != 'all') { 
            $where[] = "geotags.locationName=?"; $p[] = $input['locationName']; 
        }
        
        // Filter Jenis Pohon
        if (!empty($input['itemType']) && $input['itemType'] != 'all') { 
            $where[] = "geotags.itemType=?"; $p[] = $input['itemType']; 
        }
        
        // Filter Status Foto
        if (!empty($input['has_photo']) && $input['has_photo'] != 'all') {
            if ($input['has_photo'] == 'yes') { 
                $where[] = "(geotags.photoPath IS NOT NULL AND geotags.photoPath != '')"; 
            } else { 
                $where[] = "(geotags.photoPath IS NULL OR geotags.photoPath = '')"; 
            }
        }

        // Filter Tanggal
        if (!empty($input['start_date']) && !empty($input['end_date'])) { 
            $where[] = "geotags.timestamp >= ? AND geotags.timestamp < DATE_ADD(?, INTERVAL 1 DAY)"; 
            $p[] = $input['start_date']; 
            $p[] = $input['end_date']; 
        }

        // --- 3. FILTER DUPLIKAT ---
        if (!empty($input['is_duplicate']) && $input['is_duplicate'] != 'all') {
            if ($input['is_duplicate'] == 'exact') {
                $where[] = "EXISTS (SELECT 1 FROM geotags g2 WHERE g2.latitude = geotags.latitude AND g2.longitude = geotags.longitude AND g2.id != geotags.id)";
            } elseif ($input['is_duplicate'] == 'near') {
                $where[] = "EXISTS (SELECT 1 FROM geotags g2 WHERE g2.latitude BETWEEN geotags.latitude - 0.00002 AND geotags.latitude + 0.00002 AND g2.longitude BETWEEN geotags.longitude - 0.00002 AND geotags.longitude + 0.00002 AND g2.id != geotags.id)";
            } elseif ($input['is_duplicate'] == 'photo') {
                $where[] = "geotags.photoPath != '' AND geotags.photoPath IS NOT NULL AND EXISTS (SELECT 1 FROM geotags g2 WHERE g2.photoPath = geotags.photoPath AND g2.photoPath != '' AND g2.id != geotags.id)";
            }
        }
    }
    return [$where, $p];
}

function export_data($pdo, $ids, $type, $base_url, $photo_dir, $full_query = null) {
    // 1. Matikan buffering & set unlimited time
    if (function_exists('apache_setenv')) @apache_setenv('no-gzip', 1);
    @ini_set('zlib.output_compression', 0);
    @ini_set('implicit_flush', 1);
    while (ob_get_level()) ob_end_clean();
    set_time_limit(0); 
    ini_set('memory_limit', '1024M');

    // 2. Siapkan Query
    // Mode checkpoint: urut ASC supaya data yang terunduh selalu "dari ID terkecil sampai ID X"
    $tracking = !empty($_REQUEST['since_id']) || !empty($_REQUEST['max_id']);
    $orderDir = $tracking ? 'ASC' : 'DESC';
    $base_sql = get_unified_geotags_base_sql($pdo);

    if (is_array($full_query) && isset($full_query['custom_where'])) {
        $sql = "SELECT geotags.*, projects.officers 
                FROM $base_sql AS geotags 
                LEFT JOIN projects ON geotags.projectId = projects.projectId " . $full_query['custom_where'] . " 
                ORDER BY geotags.timestamp $orderDir, geotags.raw_id $orderDir";
        $params = $full_query['params'];
        $prefix = "Filtered_";
    } else {
        if(empty($ids)) return;
        $geoIds = [];
        $monIds = [];
        foreach ($ids as $val) {
            $val = trim((string)$val);
            if (strpos($val, 'm_') === 0) {
                $monIds[] = (int)substr($val, 2);
            } else {
                $geoIds[] = (int)ltrim($val, 'g_');
            }
        }
        $unionParts = [];
        $params = [];
        $cutoff = function_exists('qr_legacy_cutoff') ? qr_legacy_cutoff($pdo) : 0;
        
        if (!empty($geoIds)) {
            $phG = implode(',', array_fill(0, count($geoIds), '?'));
            $unionParts[] = "SELECT 'geotag' AS source_table, g.id AS raw_id, CONCAT('G-', g.id) AS display_id, g.id AS id, g.id AS geotag_id, COALESCE(qb.id, CASE WHEN g.id <= $cutoff THEN g.id ELSE NULL END) AS qrId, g.projectId, g.itemType, g.locationName, g.latitude, g.longitude, g.timestamp, g.condition, g.photoPath, g.details, COALESCE(p.officers, '-') AS officers, COALESCE(NULLIF(g.activityMode, ''), 'penanaman') AS activityMode, COALESCE(g.plotNumber, '') AS plotNumber, COALESCE(g.subType, '') AS subType, g.countQty, g.heightCm, g.diameterCm, CASE WHEN g.activityMode='pemantauan' THEN 'Pemantauan' WHEN g.activityMode='penilaian' THEN 'Penilaian' ELSE 'Penanaman' END AS entry_type FROM geotags g LEFT JOIN projects p ON g.projectId = p.projectId LEFT JOIN qr_blanks qb ON qb.geotagId = g.id WHERE g.id IN ($phG)";
            $params = array_merge($params, $geoIds);
        }
        if (!empty($monIds)) {
            $phM = implode(',', array_fill(0, count($monIds), '?'));
            $unionParts[] = "SELECT 'monitoring' AS source_table, m.id AS raw_id, CONCAT('M-', m.id) AS display_id, m.id AS id, m.geotagId AS geotag_id, m.qrId AS qrId, m.projectId, COALESCE(g.itemType, 'Pohon') AS itemType, COALESCE(g.locationName, p.locationName, '-') AS locationName, COALESCE(m.latitude, g.latitude) AS latitude, COALESCE(m.longitude, g.longitude) AS longitude, m.timestamp, COALESCE(m.condition, g.condition, '-') AS condition, m.photoPath, m.details, COALESCE(p.officers, '-') AS officers, 'pemantauan' AS activityMode, COALESCE(m.plotNumber, '') AS plotNumber, 'Tanaman' AS subType, NULL AS countQty, m.heightCm, m.diameterCm, 'Pemantauan' AS entry_type FROM monitoring_logs m LEFT JOIN geotags g ON m.geotagId = g.id LEFT JOIN projects p ON m.projectId = p.projectId WHERE m.id IN ($phM)";
            $params = array_merge($params, $monIds);
        }
        
        if (empty($unionParts)) return;
        $sql = implode(" UNION ALL ", $unionParts) . " ORDER BY timestamp DESC, raw_id DESC";
        $prefix = "Selected_";
    }

    try {
        // [KUNCI ANTI-TIMEOUT] Gunakan Unbuffered Query
        // Ini memaksa PHP mengambil data satu per satu dari MySQL, bukan sekaligus load ke RAM
        $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        // --- A. EXPORT CSV (STREAMING) ---
        if ($type === 'csv') {
            header('Content-Type: text/csv; charset=utf-8'); 
            header('Content-Disposition: attachment; filename="'.$prefix.'Data_100k_'.date('YmdHis').'.csv"');
            
            $out = fopen('php://output', 'w'); 
            fputs($out, "\xEF\xBB\xBF"); // BOM UTF-8
            
            // Header Lengkap (Mendukung 3 Mode: Penanaman, Pemantauan, Penilaian)
            fputcsv($out, ['ID', 'Mode Kegiatan', 'No. Plot', 'Sub-Tipe / Fase', 'QR Code', 'ID Bibit Asal', 'ProjectID', 'Petugas', 'Lat', 'Lng', 'Lokasi', 'Tinggi (cm)', 'Diameter (mm)', 'Jumlah', 'Waktu', 'Jenis Pohon/Objek', 'Kondisi', 'Keterangan', 'Photo URL']);
            
            // Loop One-by-One (Hemat RAM)
            $count = 0;
            while($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
                fputcsv($out, [
                    $r['display_id'] ?? ('#' . $r['id']),
                    $r['entry_type'] ?? 'Penanaman',
                    $r['plotNumber'] ?? '',
                    $r['subType'] ?? '',
                    !empty($r['qrId']) ? '#' . $r['qrId'] : '-',
                    !empty($r['geotag_id']) ? '#' . $r['geotag_id'] : ('#' . $r['id']),
                    $r['projectId'],
                    $r['officers'] ?? '-',
                    $r['latitude'],
                    $r['longitude'],
                    $r['locationName'],
                    $r['heightCm'] ?? '',
                    $r['diameterCm'] ?? '',
                    $r['countQty'] ?? '',
                    $r['timestamp'],
                    $r['itemType'],
                    $r['condition'],
                    $r['details'],
                    get_photo_url($r['photoPath'], $base_url)
                ]);

                // Flush setiap 1000 baris agar browser tetap loading (tidak diam)
                $count++;
                if($count % 1000 == 0) {
                    fflush($out);
                    flush();
                }
            }
            fclose($out);
            
            // Kembalikan setting MySQL (Penting!)
            $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
            exit;
        }
        
        // --- B. EXPORT KML (STREAMING) ---
        elseif ($type === 'kml') {
            header('Content-Type: application/vnd.google-earth.kml+xml'); 
            header('Content-Disposition: attachment; filename="'.$prefix.'Map_100k_'.date('YmdHis').'.kml"');
            
            // Stream XML header langsung
            echo '<?xml version="1.0" encoding="UTF-8"?>';
            echo '<kml xmlns="http://www.opengis.net/kml/2.2"><Document><name>Export SeedLoc</name>';
            flush();

            $count = 0;
            while($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $qrInfo = !empty($r['qrId']) ? "QR: #{$r['qrId']}\n" : "";
                $bibitInfo = !empty($r['geotag_id']) ? "Bibit Asal: #{$r['geotag_id']}\n" : "";
                $desc = "Tipe Entri: {$r['entry_type']}\n{$qrInfo}{$bibitInfo}Jenis: {$r['itemType']}\nKondisi: {$r['condition']}\nPetugas: " . ($r['officers'] ?? '-') . "\nWaktu: {$r['timestamp']}\nKeterangan: " . ($r['details'] ?? '-');
                // Escape XML Special Char
                $dispId = $r['display_id'] ?? ('#' . $r['id']);
                $safeName = htmlspecialchars("{$dispId} [{$r['entry_type']}] - {$r['itemType']}");
                $safeDesc = htmlspecialchars($desc);
                
                echo "<Placemark><name>{$safeName}</name><description>{$safeDesc}</description><Point><coordinates>{$r['longitude']},{$r['latitude']}</coordinates></Point></Placemark>";
                
                $count++;
                if($count % 500 == 0) flush(); // Dorong ke browser
            } 
            echo '</Document></kml>';
            
            $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
            exit;
        }

        // --- C. EXPORT ZIP (TIDAK BISA STREAMING PENUH) ---
        // ZIP butuh file temporary karena header ZIP ditulis di akhir file.
        // Untuk 100k foto, ini SANGAT BERAT. Disarankan pakai Client-Side.
        elseif ($type === 'download_zip') {
            // Kita matikan unbuffered khusus ZIP karena logic ZIP butuh temporary file
            $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
            
            if (!class_exists('ZipArchive')) throw new Exception("Extension ZipArchive mati.");
            
            $zip = new ZipArchive(); 
            $zipName = $prefix.'Photos_'.date('YmdHis').'.zip'; 
            
            // Pastikan folder temp server cukup besar
            $temp = tempnam(sys_get_temp_dir(), 'zip');
            if ($zip->open($temp, ZipArchive::CREATE)!==TRUE) throw new Exception("Gagal buat temp ZIP.");
            
            $count = 0;
            $lastIncludedId = 0;
            $truncated = false;
            while($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $path = $r['photoPath'];
                if(empty($path)) continue; 
                
                // Limitasi server side: Hanya proses 2000 foto pertama agar server tidak hang
                // Jika butuh full 100k, WAJIB pakai Client Side Export
                if($count >= 2000) { $truncated = true; break; }
                
                $lastIncludedId = max($lastIncludedId, (int)$r['id']);
                
                $path = $r['photoPath'];
                if(empty($path)) continue; 

                        // 1. Bersihkan Nama Lokasi, Jenis & Details (Ganti spasi/simbol jadi underscore lalu hapus underscore berlebih)
                        $cleanLoc  = preg_replace('/_+/', '_', preg_replace('/[^A-Za-z0-9]/', '_', $r['locationName'] ?? ''));
                        $cleanType = preg_replace('/_+/', '_', preg_replace('/[^A-Za-z0-9]/', '_', $r['itemType'] ?? 'Pohon'));
                        $cleanDetails = preg_replace('/_+/', '_', preg_replace('/[^A-Za-z0-9]/', '_', $r['details'] ?? ''));

                        // 2. Format Tanggal (Y-m-d)
                        $date = date('Y-m-d', strtotime($r['timestamp']));

                        // 3. Ambil Ekstensi File Asli (jpg/png)
                        $ext = pathinfo($path, PATHINFO_EXTENSION) ?: 'jpg';

                        // 4. SUSUN NAMA FINAL: Jenis__Details__ID.ext (contoh: Aren__Arenga_pinnata__1231.jpg)
                        if (!empty($cleanDetails)) {
                            $nameInZip = $cleanType . '__' . $cleanDetails . '__' . $r['id'] . '.' . $ext;
                        } else {
                            $nameInZip = $cleanType . '__' . $r['id'] . '.' . $ext;
                        }

                if(strpos($path, 'http') === 0) { 
                    $content = @file_get_contents($path); 
                    if($content) $zip->addFromString($nameInZip, $content); 
                } else { 
                    $localFile = $photo_dir . basename($path); 
                    $cleanRelPath = ltrim(str_replace('uploads/', '', $path), '/'); 
                    $localFile2 = $photo_dir . $cleanRelPath;

                    if(file_exists($localFile)) $zip->addFile($localFile, $nameInZip);
                    elseif(file_exists($localFile2)) $zip->addFile($localFile2, $nameInZip);
                }
                $count++;
            }
            $zip->close();
            
            if ($count == 0 && $stmt->rowCount() > 0) throw new Exception("Tidak ada foto valid (atau limit tercapai).");

            $scopeHeader = export_scope_key() ?: 'none';
            $typeHeader = export_type_key($type) ?: 'zip';
            header('Content-Type: application/zip'); 
            header('Content-Disposition: attachment; filename="'.$zipName.'"'); 
            header('Content-Length: ' . filesize($temp));
            header('X-Export-Last-Id: ' . $lastIncludedId);
            header('X-Export-Scope: ' . $scopeHeader);
            header('X-Export-Type: ' . $typeHeader);
            header('Access-Control-Expose-Headers: X-Export-Last-Id, X-Export-Scope, X-Export-Type');
            readfile($temp); 
            unlink($temp); 
            exit;
        } 

    } catch (Exception $e) {
        $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true); // Reset
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
        exit;
    }
}

?>