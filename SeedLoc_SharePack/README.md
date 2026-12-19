# SeedLoc SharePack (Versi Siap Sebar — Tanpa QR)

Paket ini berisi **1 paket lengkap siap pakai** untuk instansi/kantor lain yang ingin menjalankan **SeedLoc** di server sendiri (**tanpa fitur QR / Plot Ukur Permanen**).

## Struktur Folder

```text
SeedLoc_SharePack/
├── database/
│   └── schema.sql            # Skema database MySQL/MariaDB bersih (tanpa tabel QR)
├── web/                      # Upload seluruh isi folder ini ke public_html / web root
│   ├── server_config.php     # ⭐ 1 FILE KONFIGURASI TERPUSAT (DB & API Key)
│   ├── index.php             # Dashboard Publik Peta & Statistik
│   ├── export.php            # Export CSV terpilih
│   ├── logo.png              # Logo instansi (silakan ganti dengan logo kantor Anda)
│   ├── public_group.json     # Pengaturan grup default Dashboard Publik
│   ├── api/                  # REST API untuk aplikasi Android
│   │   ├── config.php
│   │   ├── db.php
│   │   ├── index.php
│   │   ├── metadata.php
│   │   ├── .htaccess
│   │   └── uploads/          # Pastikan permission 755 atau 777
│   └── admin/                # Panel Admin (Projects, Mass Create, Grup, SANTI, Geotags, Galeri, Backup, App Update)
│       ├── index.php
│       ├── config.php
│       ├── actions.php
│       ├── functions.php
│       ├── fetch_data.php
│       ├── load_geotags.php
│       ├── app_update.php
│       ├── backup_db.php
│       ├── duplicates.php
│       ├── target_config.php
│       ├── targets.json
│       └── view_logs.php
└── mobile_app/               # Source code aplikasi Android (Flutter) tanpa fitur QR
```

---

## 1. Setup Database

1. Buat database baru di cPanel / MySQL / MariaDB (misal: `seedloc_db`).
2. Import file `database/schema.sql` melalui phpMyAdmin atau perintah CLI:
   ```bash
   mysql -u root -p seedloc_db < database/schema.sql
   ```
3. Akun Admin default:
   - **Username**: `admin`
   - **Password**: `admin123`
   > **Penting:** Segera ganti password melalui menu **Admin Users** setelah login pertama kali.

---

## 2. Setup Web Dashboard, Admin & API

1. Upload seluruh isi folder `web/` ke root domain/subdomain server Anda (mis. `public_html/`).
2. Buka dan edit **`web/server_config.php`**:
   ```php
   define('SEEDLOC_DB_HOST', 'localhost');
   define('SEEDLOC_DB_PORT', '3306');
   define('SEEDLOC_DB_NAME', 'nama_database_anda');
   define('SEEDLOC_DB_USER', 'user_database_anda');
   define('SEEDLOC_DB_PASS', 'password_database_anda');

   define('SEEDLOC_API_KEY', 'API_KEY_RAHASIA_ANDA');
   ```
3. Pastikan folder berikut memiliki izin tulis (*writable*, chmod `755` atau `777`):
   - `web/api/uploads/`
   - `web/admin/` (untuk upload file KML layer & `public_group.json`)
4. Akses di browser:
   - **Dashboard Publik**: `https://domainanda.com/`
   - **Admin Panel**: `https://domainanda.com/admin/`
   - **Cek Status API**: `https://domainanda.com/api/status`

---

## 3. Setup & Build Aplikasi Android (Flutter)

1. Buka folder `mobile_app/`.
2. Edit file **`mobile_app/lib/config/app_config.dart`**:
   ```dart
   static const String defaultBaseUrl = 'https://domainanda.com/api';
   static const String defaultApiKey  = 'API_KEY_RAHASIA_ANDA'; // Sama dengan server_config.php
   ```
   *(Pengguna juga tetap bisa mengubah URL API & API Key langsung dari menu **Pengaturan** di dalam aplikasi.)*
3. Jalankan perintah berikut untuk membangun APK:
   ```bash
   cd mobile_app
   flutter pub get
   flutter build apk --release
   ```
4. Hasil APK berada di:
   `mobile_app/build/app/outputs/flutter-apk/app-release.apk`
5. *(Opsional)* Upload APK tersebut lewat menu **Update Aplikasi (APK)** di Admin Panel agar petugas lapangan mendapat notifikasi pembaruan otomatis.
