<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);

require '../api/db.php';

echo "<h1>Diagnostic Database SeedLoc</h1>";

try {
    echo "Mengecek kolom 'groupId' pada tabel 'projects'...<br>";
    $check_col = $pdo->query("SHOW COLUMNS FROM projects LIKE 'groupId'");

    if ($check_col->rowCount() == 0) {
        echo "<span style='color:red;'>Kolom 'groupId' BELUM ADA!</span><br>";
        echo "Mencoba membuat kolom 'groupId' secara otomatis...<br>";

        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $res = $pdo->exec("ALTER TABLE projects ADD COLUMN groupId INT NULL");

        echo "<span style='color:green;'>Berhasil membuat kolom 'groupId'!</span><br>";
    } else {
        echo "<span style='color:green;'>Kolom 'groupId' SUDAH ADA. Database aman!</span><br>";
    }

    // Coba jalankan query yang gagal
    echo "<hr>Mencoba query untuk mengambil Project...<br>";
    $projects = $pdo->query("SELECT projectId, activityName FROM projects ORDER BY projectId DESC LIMIT 5000")->fetchAll(PDO::FETCH_ASSOC);
    echo "Berhasil mengambil " . count($projects) . " project!<br>";
    echo "<pre>" . print_r($projects, true) . "</pre>";

} catch (Exception $e) {
    echo "<h3><span style='color:red;'>ERROR FATAL:</span></h3>";
    echo "<b>Pesan Error:</b> " . $e->getMessage() . "<br><br>";
    echo "Jika error ini bertuliskan 'Access denied' atau 'command denied', artinya User Database Anda di cPanel tidak memiliki izin 'ALTER'.<br>";
    echo "Silakan atur perizinan (privileges) User Database Anda di menu MySQL Databases cPanel, centang 'ALL PRIVILEGES'.";
}
