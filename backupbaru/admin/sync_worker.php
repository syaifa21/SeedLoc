<?php
// sync_worker.php - Versi Migrasi Data Lama & Baru
require_once 'config.php';

// Path Log Absolut
$log_file = __DIR__ . '/sync_log.txt';

function write_log($message, $file) {
    $timestamp = date('Y-m-d H:i:s');
    $log_entry = "[$timestamp] $message" . PHP_EOL;
    if (!file_exists($file)) { @touch($file); @chmod($file, 0666); }
    @file_put_contents($file, $log_entry, FILE_APPEND);
}

echo "<h2><i class='fas fa-database'></i> Migrasi Data MySQL -> PostgreSQL</h2>";

// Cek Koneksi PostgreSQL
if (!$pg_pdo) {
    die("<b style='color:red;'>Gagal: PostgreSQL tidak terhubung. Cek config.php.</b>");
}

// FITUR TAMBAHAN: Reset via URL (contoh: sync_worker.php?reset=1)
if (isset($_GET['reset']) && $_GET['reset'] == '1') {
    $pdo->query("UPDATE geotags SET isSynced = 0");
    echo "<p style='color:blue;'>Semua data di MySQL telah di-reset untuk sinkronisasi ulang.</p>";
}

try {
    // 1. Ambil data yang belum sinkron (isSynced = 0)
    // Untuk migrasi awal, kita naikkan limitnya menjadi 500 agar lebih cepat
    $limit = 10000;
    $stmt = $pdo->query("SELECT * FROM geotags WHERE isSynced = 0 LIMIT $limit");
    $rows = $stmt->fetchAll();
    $total = count($rows);

    echo "Status: <b>Mengecek data baru/lama...</b><br>";
    echo "Ditemukan: <b>$total data</b> yang siap dipindahkan.<br><hr>";

    if ($total === 0) {
        echo "<span style='color:green;'>Semua data sudah ada di PostgreSQL.</span><br>";
        echo "Jika ingin mengirim ulang data lama, klik: <a href='?reset=1'>Reset & Sync Ulang</a>";
        exit;
    }

    // 2. Query Insert PostgreSQL (Case Sensitive Fix)
    $sql = "INSERT INTO geotags (id, projectid, itemtype, condition, details, locationname, latitude, longitude, photopath, timestamp, issynced) 
            VALUES (:id, :proj, :type, :cond, :det, :loc, :lat, :lng, :path, :ts, 1)
            ON CONFLICT (id) DO UPDATE SET 
            condition = EXCLUDED.condition, 
            details = EXCLUDED.details,
            latitude = EXCLUDED.latitude,
            longitude = EXCLUDED.longitude,
            issynced = 1";

    $pg_stmt = $pg_pdo->prepare($sql);
    $update_mysql = $pdo->prepare("UPDATE geotags SET isSynced = 1 WHERE id = ?");

    $success_count = 0;
    foreach ($rows as $r) {
        try {
            $pg_stmt->execute([
                ':id'   => $r['id'],
                ':proj' => $r['projectId'],
                ':type' => $r['itemType'],
                ':cond' => $r['condition'],
                ':det'  => $r['details'],
                ':loc'  => $r['locationName'],
                ':lat'  => $r['latitude'],
                ':lng'  => $r['longitude'],
                ':path' => $r['photoPath'],
                ':ts'   => $r['timestamp']
            ]);

            $update_mysql->execute([$r['id']]);
            $success_count++;
            
            // Tampilkan indikator setiap 10 data agar tidak memenuhi layar
            if ($success_count % 10 == 0) echo "Processing... ($success_count/$total)<br>";

        } catch (Exception $e_row) {
            echo "<span style='color:red;'>Gagal di ID #{$r['id']}: {$e_row->getMessage()}</span><br>";
            write_log("ROW_ERROR ID {$r['id']}: " . $e_row->getMessage(), $log_file);
        }
    }

    $msg = "MIGRASI SELESAI: $success_count data berhasil dipindahkan.";
    echo "<h3 style='color:green;'>$msg</h3>";
    write_log($msg, $log_file);

} catch (Exception $e) {
    $err = "FATAL ERROR: " . $e->getMessage();
    echo "<h3 style='color:red;'>$err</h3>";
    write_log($err, $log_file);
}