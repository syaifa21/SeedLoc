<?php
// api/metadata.php - Master Data Awal SANTI (Dapat diubah melalui Admin Panel -> Master SANTI)

$meta = [
    'treeTypes' => [
        'Mahoni',
        'Jati',
        'Sengon',
        'Trembesi',
        'Lainnya',
    ],
    'locations' => [
        'Blok A',
        'Blok B',
        'Lainnya',
    ]
];

if (php_sapi_name() !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization, X-API-KEY');
    echo json_encode([
        'success' => true,
        'data' => [
            'treeTypes' => array_values(array_unique(array_filter($meta['treeTypes']))),
            'locations' => array_values(array_unique(array_filter($meta['locations'])))
        ]
    ]);
    exit;
}

return $meta;
?>
