<?php
// target_config.php

$meta_candidates = [
    __DIR__ . '/../../api/metadata.php',
    __DIR__ . '/../api/metadata.php',
    __DIR__ . '/api/metadata.php',
    __DIR__ . '/metadata.php',
    dirname(dirname(__DIR__)) . '/api/metadata.php',
    dirname(__DIR__) . '/api/metadata.php'
];
$meta_file = null;
foreach ($meta_candidates as $cand) {
    if (file_exists($cand)) {
        $meta_file = $cand;
        break;
    }
}
$metadata = ($meta_file && file_exists($meta_file)) ? require $meta_file : [];

// Ambil daftar dari metadata
$locations = $metadata['locations'] ?? [];
$treeTypes = $metadata['treeTypes'] ?? [];

// 2. Generate Struktur Target secara Otomatis
$final_config = [];

foreach ($locations as $loc) {
    foreach ($treeTypes as $tree) {
        // Set Default Target = 0 (Atau ganti angka ini sesuai kebutuhan)
        // Format: $final_config['Nama Lokasi']['Nama Pohon'] = Jumlah Target;
        $final_config[$loc][$tree] = 0; 
    }
}

// 3. (Opsional) Override Manual jika ada target spesifik
// Contoh: $final_config['Cisantana']['Jati'] = 1000;

return $final_config;
?>