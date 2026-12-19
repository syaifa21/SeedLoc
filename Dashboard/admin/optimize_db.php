<?php
// optimize_db.php - Jalankan SEKALI via browser (harus login admin): /admin/optimize_db.php
// Menambah index yang dibutuhkan dashboard. Aman dijalankan ulang (index yang sudah ada dilewati).
require_once 'config.php';
require_auth();
set_time_limit(600);

$indexes = [
    'geotags'  => [
        'idx_g_project'   => '(projectId)',
        'idx_g_timestamp' => '(timestamp)',
        'idx_g_proj_time' => '(projectId, timestamp)',
        'idx_g_condition' => '(`condition`)',
        'idx_g_location'  => '(locationName(100))',
        'idx_g_item'      => '(itemType(100))',
        'idx_g_latlng'    => '(latitude, longitude)',
        'idx_g_photo'     => '(photoPath(150))',
    ],
    'projects' => [
        'idx_p_group' => '(groupId)',
    ],
];

header('Content-Type: text/plain; charset=utf-8');
foreach ($indexes as $table => $list) {
    foreach ($list as $name => $cols) {
        try {
            $exists = $pdo->query("SHOW INDEX FROM `$table` WHERE Key_name = " . $pdo->quote($name))->rowCount();
            if ($exists) { echo "SKIP  $table.$name (sudah ada)\n"; continue; }
            $pdo->exec("ALTER TABLE `$table` ADD INDEX `$name` $cols");
            echo "OK    $table.$name\n";
        } catch (Exception $e) {
            echo "GAGAL $table.$name : " . $e->getMessage() . "\n";
        }
    }
    try { $pdo->exec("ANALYZE TABLE `$table`"); } catch (Exception $e) {}
}
echo "\nSelesai. Hapus file ini setelah dipakai.\n";
