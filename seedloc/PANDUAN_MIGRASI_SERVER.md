# Panduan Migrasi Server & Setup API SeedLoc

Panduan ini dibuat agar sistem **SeedLoc (Aplikasi Android, API Backend, dan Dashboard Admin)** dapat dipindahkan dengan mudah ke server/hosting/VPS baru atau jaringan lokal kantor tanpa kendala.

---

## 1. Pengaturan di Aplikasi Android (Flutter)

Aplikasi SeedLoc mendukung **2 cara mudah** untuk mengubah alamat server API:

### Cara A: Langsung dari Aplikasi (Tanpa Perlu Compile Ulang - Direkomendasikan)
1. Buka aplikasi SeedLoc di HP.
2. Buka menu **Pengaturan & Info**.
3. Pada kartu **Server & API Endpoint**, tekan tombol **Atur Alamat Server / API**.
4. Masukkan URL server baru:
   - Contoh Domain: `https://kantor-baru.com/api`
   - Contoh IP Lokal/LAN: `http://192.168.1.100/api`
   *(Aplikasi sudah mendukung protokol HTTP dan HTTPS tanpa diblokir oleh Android)*.
5. Masukkan **API Secret Key** jika ada perubahan di server.
6. Tekan tombol **Uji Koneksi Server** untuk memastikan HP terhubung dan server merespons (HTTP 200).
7. Tekan **Simpan**. Alamat server akan langsung tersimpan secara permanen.
*(Tersedia tombol "Reset Default" untuk mengembalikan ke setelan awal kapan saja)*.

### Cara B: Mengubah Nilai Default di Source Code
Buka file master konfigurasi:
`lib/config/app_config.dart`

Ubah nilai konstanta bawaan:
```dart
static const String defaultBaseUrl = 'https://seedloc.my.id/api';
static const String defaultApiKey = 'SeedLoc_Secret_Key_2025_Secure';
```
- Ubah `defaultBaseUrl` ke URL API server baru.
- Ubah `defaultApiKey` agar cocok dengan API key di server backend PHP.

---

## 2. Pengaturan di Sisi Server (PHP Backend & Database)

### A. Setup Database MySQL/MariaDB
1. Buat database baru di MySQL/MariaDB server Anda (contoh nama: `seedloc_db`).
2. Import file skema lengkap:
   `api/database.sql`
   File ini sudah otomatis mencakup seluruh tabel (projects, geotags, project_groups, santi_metadata, qr_blanks, monitoring_logs, qr_settings, export_log, dan admin_users).

### B. Akun Default Admin Dashboard
Setelah import `database.sql`, Anda dapat langsung login ke Dashboard Admin (`/Dashboard/admin/index.php`):
- **Username:** `admin`
- **Password:** `admin123`
*(Sangat disarankan segera mengganti password dari menu Manajemen User di Dashboard)*.

### C. Setup Koneksi Database PHP
Buka file `api/config.php` (dan `Dashboard/admin/config.php` jika menggunakan koneksi manual terpisah):
```php
define('DB_HOST', 'localhost');
define('DB_PORT', '3306');
define('DB_NAME', 'seedloc_db');
define('DB_USER', 'root');
define('DB_PASS', 'password_database_anda');
```

### D. Setup API Key (Opsional)
Jika Anda ingin mengganti kata sandi API:
1. Buka `api/index.php`, ubah baris:
   ```php
   $API_KEY_SECRET = 'SeedLoc_Secret_Key_2025_Secure';
   ```
2. Pastikan nilai di atas sama persis dengan `AppConfig.apiKey` di aplikasi Android.

### E. Izin Tulis Folder Uploads (Permissions)
Server web (Apache/Nginx/PHP) wajib memiliki hak akses tulis pada folder uploads:
```bash
chmod -R 775 api/uploads/
```
*(Atau jika menggunakan cPanel File Manager, pastikan Permissions folder `api/uploads` bernilai `755` atau `775`)*.

### F. Rekomendasi Konfigurasi PHP (`php.ini`)
Karena kamera smartphone menghasilkan foto beresolusi tinggi, pastikan nilai pada `php.ini` atau `.user.ini` mencukupi:
```ini
upload_max_filesize = 15M
post_max_size = 20M
memory_limit = 256M
max_execution_time = 120
```

### G. Ekstensi PHP yang Wajib Aktif
- `pdo_mysql` (koneksi database)
- `gd` (kompresi dan resize gambar otomatis)
- `json` & `curl`

---

## 3. Fitur Peta & Penggunaan Offline di Hutan

1. **Foto Watermark Stamping:** 
   100% mandiri dan tidak memerlukan internet. Begitu memotret pohon di tengah hutan lebat tanpa sinyal, aplikasi otomatis membuat visual peta topografi surveyor lengkap dengan elevasi kontur dan pin lokasi GPS presisi.
2. **Peta Interaktif (Tab Peta):**
   - Sebelum tim surveyor berangkat ke hutan, buka tab **Peta** saat masih di kantor/basecamp yang memiliki koneksi internet.
   - Gerakkan dan zoom ke area target plot survei.
   - Tile peta akan otomatis tersimpan dalam memori cache HP (bisa bertahan hingga 1 tahun) dan langsung tampil mulus saat offline di lapangan.
