<?php
// sync_to_postgre.php
require_once 'config.php';

// Pastikan koneksi keduanya tersedia
if (!isset($pdo) || !isset($pg_pdo)) {
    die("Koneksi Database tidak lengkap.");
}

try {
    // 1. Ambil data yang belum disinkronkan dari MySQL
    $stmt = $pdo->query("SELECT * FROM geotags WHERE isSynced = 0 LIMIT 100");
    $rows = $stmt->fetchAll();

    if (empty($rows)) {
        echo "Semua data sudah sinkron.\n";
        exit;
    }

    // 2. Siapkan Query Insert untuk PostgreSQL
    $pg_sql = "INSERT INTO geotags (id, projectId, itemType, condition, details, locationName, latitude, longitude, photoPath, timestamp) 
               VALUES (:id, :projectId, :itemType, :condition, :details, :locationName, :latitude, :longitude, :photoPath, :timestamp)
               ON CONFLICT (id) DO UPDATE SET 
               condition = EXCLUDED.condition, 
               details = EXCLUDED.details,
               latitude = EXCLUDED.latitude,
               longitude = EXCLUDED.longitude";

    $pg_stmt = $pg_pdo->prepare($pg_sql);
    $update_mysql = $pdo->prepare("UPDATE geotags SET isSynced = 1 WHERE id = ?");

    $count = 0;
    foreach ($rows as $row) {
        // Eksekusi Insert ke PostgreSQL
        $pg_stmt->execute([
            ':id' => $row['id'],
            ':projectId' => $row['projectId'],
            ':itemType' => $row['itemType'],
            ':condition' => $row['condition'],
            ':details' => $row['details'],
            ':locationName' => $row['locationName'],
            ':latitude' => $row['latitude'],
            ':longitude' => $row['longitude'],
            ':photoPath' => $row['photoPath'],
            ':timestamp' => $row['timestamp']
        ]);

        // Tandai di MySQL bahwa sinkronisasi sukses
        $update_mysql->execute([$row['id']]);
        $count++;
    }

    echo "Berhasil sinkronisasi $count data ke PostgreSQL.\n";

} catch (Exception $e) {
    echo "Error saat sinkronisasi: " . $e->getMessage();
}