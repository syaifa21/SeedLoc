-- =========================================================================
-- Database Schema Bersih: SeedLoc SharePack (TANPA Fitur QR)
-- Import file ini ke MySQL / MariaDB (mis. lewat phpMyAdmin) saat instalasi
-- =========================================================================

SET FOREIGN_KEY_CHECKS = 0;

-- 1. Grup Proyek
CREATE TABLE IF NOT EXISTS `project_groups` (
  `id` int(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `name` varchar(255) NOT NULL,
  `description` text DEFAULT NULL,
  `created_at` timestamp DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 2. Master Proyek
CREATE TABLE IF NOT EXISTS `projects` (
  `projectId` int(11) NOT NULL PRIMARY KEY,
  `activityName` varchar(255) NOT NULL,
  `locationName` varchar(255) NOT NULL,
  `officers` text NOT NULL,
  `status` varchar(50) DEFAULT 'Active',
  `groupId` int(11) DEFAULT NULL,
  `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
  KEY `idx_proj_group` (`groupId`),
  FOREIGN KEY (`groupId`) REFERENCES `project_groups`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 3. Data Geotags (Titik Pohon & Bibit)
CREATE TABLE IF NOT EXISTS `geotags` (
  `id` int(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `projectId` int(11) NOT NULL,
  `latitude` double NOT NULL,
  `longitude` double NOT NULL,
  `locationName` varchar(255) NOT NULL,
  `timestamp` varchar(50) NOT NULL,
  `itemType` varchar(255) NOT NULL,
  `condition` varchar(50) NOT NULL,
  `details` text NOT NULL,
  `photoPath` varchar(500) DEFAULT '',
  `isSynced` tinyint(1) DEFAULT 1,
  `deviceId` varchar(255) NOT NULL,
  `heightCm` double DEFAULT NULL,
  `diameterCm` double DEFAULT NULL,
  `officerName` varchar(100) NOT NULL DEFAULT '',
  `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
  KEY `idx_projectId` (`projectId`),
  KEY `idx_isSynced` (`isSynced`),
  KEY `idx_timestamp` (`timestamp`),
  FOREIGN KEY (`projectId`) REFERENCES `projects`(`projectId`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 4. User Admin Dashboard
CREATE TABLE IF NOT EXISTS `admin_users` (
  `id` int(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `username` varchar(100) NOT NULL UNIQUE,
  `password_hash` varchar(255) NOT NULL,
  `role` varchar(50) NOT NULL DEFAULT 'Admin',
  `created_at` timestamp DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Akun login default: username 'admin', password 'admin123' (SEGERA GANTI SETELAH LOGIN!)
INSERT IGNORE INTO `admin_users` (`id`, `username`, `password_hash`, `role`)
VALUES (1, 'admin', '$2y$12$wuWjixtmjE9Hb0E8VLJkhOqAgLFjz99D5ZAcD.Ims3qFaM7OvJEU2', 'Admin');

-- 5. Master Metadata Jenis Pohon & Lokasi (SANTI) per Group Project
CREATE TABLE IF NOT EXISTS `santi_metadata` (
  `id` int(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `groupId` int(11) NOT NULL DEFAULT 0,
  `type` varchar(50) NOT NULL,
  `name` varchar(255) NOT NULL,
  `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY `uq_group_type_name` (`groupId`, `type`, `name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Data contoh awal (bisa diubah dari Admin Panel -> Kelola Metadata SANTI)
INSERT IGNORE INTO `santi_metadata` (`groupId`, `type`, `name`) VALUES
(0, 'treeTypes', 'Mahoni'),
(0, 'treeTypes', 'Jati'),
(0, 'treeTypes', 'Sengon'),
(0, 'treeTypes', 'Trembesi'),
(0, 'treeTypes', 'Lainnya'),
(0, 'locations', 'Blok A'),
(0, 'locations', 'Blok B'),
(0, 'locations', 'Lainnya');

-- 6. Manajemen Rilis Update Aplikasi Android (APK)
CREATE TABLE IF NOT EXISTS `app_versions` (
  `id` int(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `versionCode` int(11) NOT NULL,
  `versionName` varchar(32) NOT NULL,
  `apkFileName` varchar(255) NOT NULL DEFAULT '',
  `apkUrl` varchar(512) NOT NULL DEFAULT '',
  `fileSize` bigint DEFAULT 0,
  `sha256` varchar(64) DEFAULT '',
  `changelog` text,
  `forceUpdate` tinyint(1) DEFAULT 0,
  `isActive` tinyint(1) DEFAULT 1,
  `createdAt` timestamp DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

SET FOREIGN_KEY_CHECKS = 1;
