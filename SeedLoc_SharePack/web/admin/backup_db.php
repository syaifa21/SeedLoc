<?php
// backup_db.php
session_start();
require_once 'config.php';
require_once 'functions.php';

// Auth Check
if (!isset($_SESSION['auth']) || $_SESSION['auth'] !== true) {
    die('Unauthorized Access.');
}

// Hanya Admin yang bisa backup
if (!is_admin()) {
    die('Hanya Admin Utama yang bisa melakukan backup database.');
}

set_time_limit(0);
ini_set('memory_limit', '1024M');

$db_name = defined('SEEDLOC_DB_NAME') ? SEEDLOC_DB_NAME : 'seedloc_db'; 
$filename = "backup_" . $db_name . "_" . date("Y-m-d_H-i-s") . ".sql";

header('Content-Type: application/octet-stream');
header("Content-Transfer-Encoding: Binary"); 
header("Content-disposition: attachment; filename=\"".$filename."\""); 

// Dapatkan daftar tabel
$tables = [];
$stmt = $pdo->query("SHOW TABLES");
while ($row = $stmt->fetch(PDO::FETCH_NUM)) {
    $tables[] = $row[0];
}

$output = "-- Database Backup for SeedLoc\n";
$output .= "-- Generated: " . date("Y-m-d H:i:s") . "\n\n";
$output .= "SET FOREIGN_KEY_CHECKS=0;\n\n";

foreach ($tables as $table) {
    $stmt = $pdo->query("SHOW CREATE TABLE `$table`");
    $row = $stmt->fetch(PDO::FETCH_NUM);
    
    $output .= "\n\n" . $row[1] . ";\n\n";
    
    // Dump Data
    $stmt = $pdo->query("SELECT * FROM `$table`");
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    if (count($rows) > 0) {
        $output .= "INSERT INTO `$table` VALUES \n";
        
        $row_count = count($rows);
        $i = 0;
        foreach ($rows as $r) {
            $vals = [];
            foreach ($r as $val) {
                if ($val === null) {
                    $vals[] = "NULL";
                } else {
                    $vals[] = $pdo->quote($val);
                }
            }
            $output .= "(" . implode(",", $vals) . ")";
            $output .= (++$i < $row_count) ? ",\n" : ";\n";
        }
    }
}

$output .= "\nSET FOREIGN_KEY_CHECKS=1;\n";

echo $output;
exit;
?>
