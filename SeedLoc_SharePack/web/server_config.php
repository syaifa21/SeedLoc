<?php
/**
 * =========================================================================
 * KONFIGURASI TERPUSAT SERVER SEEDLOC (1 FILE UNTUK WEB, ADMIN & API)
 * =========================================================================
 * Kantor/instansi lain cukup mengedit file ini saja saat deploy di server.
 */

// 1. KONEKSI DATABASE MYSQL / MARIADB
if (!defined('SEEDLOC_DB_HOST')) define('SEEDLOC_DB_HOST', 'localhost');
if (!defined('SEEDLOC_DB_PORT')) define('SEEDLOC_DB_PORT', '3306');
if (!defined('SEEDLOC_DB_NAME')) define('SEEDLOC_DB_NAME', 'seedloc_db');        // <-- Ganti dengan nama database server Anda
if (!defined('SEEDLOC_DB_USER')) define('SEEDLOC_DB_USER', 'root');              // <-- Ganti dengan username database Anda
if (!defined('SEEDLOC_DB_PASS')) define('SEEDLOC_DB_PASS', '');                  // <-- Ganti dengan password database Anda

// 2. API KEY KEAMANAN (HARUS SAMA DENGAN DI APLIKASI FLUTTER: lib/config/app_config.dart)
if (!defined('SEEDLOC_API_KEY')) define('SEEDLOC_API_KEY', 'GANTI_DENGAN_API_KEY_RAHASIA_ANDA');

// 3. IDENTITAS INSTANSI (OPSIONAL)
if (!defined('SEEDLOC_APP_TITLE')) define('SEEDLOC_APP_TITLE', 'SeedLoc Smart Geotagging');
?>
