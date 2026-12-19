<?php
// api/metadata.php - SANTI (Satu Sumber Data Inti)

// Daftar Master Data
// Edit file ini untuk menambah/mengurangi Lokasi atau Jenis Pohon
// Perubahan otomatis berlaku untuk APLIKASI dan WEBSITE ADMIN

$meta = [
    'treeTypes' => [
        'Puspa (Schima wallichii)',
        'Salam (Syzygium polyanthum)',
        'Aren (Arenga pinnata)',
        'Kiteja (Cinnamomum iners)',
        'Picung/Kluwek (Pangium edule)',
        'Manglid (Magnolia blumei)',
        'Peutag (Syzygium acuminatissimum)',
        'Saninten (Castanopsis argentea)',
        'Kemiri (Aleurites mollucana)',
        'Huru (Litsea sp)',
        'Beringin (Ficus benjamina)',
        'Solatri (Callophyllum soulattri)',
        'Kiputih (Terennoides wallichi)',
        'Lainnya'
    ],
    'locations' => [
        'Sayangkaak', 
        'Simpangangin', 
        'K2', 
        'K5', 
        'Batu Ngadapang', 
        'Lainnya'
    ]
];

// Jika file ini diakses langsung melalui HTTP request browser/APK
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