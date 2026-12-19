<?php
require 'config.php';
$stmt = $pdo->query('SELECT id, itemType, details FROM geotags LIMIT 5');
$data = $stmt->fetchAll(PDO::FETCH_ASSOC);
file_put_contents('geotags_sample.json', json_encode($data, JSON_PRETTY_PRINT));
echo "OK";
