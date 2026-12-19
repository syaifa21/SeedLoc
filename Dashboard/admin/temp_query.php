<?php
require 'config.php';
$stmt = $pdo->query('SHOW CREATE TABLE geotags');
print_r($stmt->fetch());
