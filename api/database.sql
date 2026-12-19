-- Database Schema Lengkap: SeedLoc
-- Digunakan untuk setup database awal / migrasi ke server baru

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

-- 3. Data Geotags (Pohon & Bibit)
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
  `serverId` int(11) DEFAULT NULL,
  `qrToken` varchar(255) DEFAULT NULL,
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

-- Akun default: username 'admin', password 'admin123'
INSERT IGNORE INTO `admin_users` (`id`, `username`, `password_hash`, `role`) 
VALUES (1, 'admin', '$2y$12$wuWjixtmjE9Hb0E8VLJkhOqAgLFjz99D5ZAcD.Ims3qFaM7OvJEU2', 'Admin');

-- 5. Master Metadata Jenis Pohon & Lokasi (SANTI)
CREATE TABLE IF NOT EXISTS `santi_metadata` (
  `id` int(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `type` varchar(50) NOT NULL,
  `name` varchar(255) NOT NULL,
  `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY `uq_type_name` (`type`, `name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Data default jenis pohon & lokasi
INSERT IGNORE INTO `santi_metadata` (`type`, `name`) VALUES 
('treeTypes', 'Saninten (Castanopsis argentea)'),
('treeTypes', 'Puspa (Schima wallichii)'),
('treeTypes', 'Lainnya'),
('locations', 'Sayangkaak'),
('locations', 'Simpangangin'),
('locations', 'Lainnya');

-- 6. Booking QR Code Blanko (Plot Ukur Permanen)
CREATE TABLE IF NOT EXISTS `qr_blanks` (
  `id` int(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `projectId` int(11) NOT NULL,
  `status` varchar(10) NOT NULL DEFAULT 'unused',
  `geotagId` int(11) DEFAULT NULL,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `used_at` datetime DEFAULT NULL,
  `used_by` varchar(255) DEFAULT NULL,
  KEY `idx_qr_project` (`projectId`),
  KEY `idx_qr_geotag` (`geotagId`),
  KEY `idx_qr_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 7. Log Pemantauan Berkala (Timeseries Monitoring)
CREATE TABLE IF NOT EXISTS `monitoring_logs` (
  `id` int(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `qrId` int(11) NOT NULL,
  `geotagId` int(11) NOT NULL,
  `projectId` int(11) NOT NULL,
  `latitude` double DEFAULT NULL,
  `longitude` double DEFAULT NULL,
  `timestamp` varchar(50) NOT NULL,
  `condition` varchar(50) DEFAULT NULL,
  `details` text,
  `photoPath` varchar(500) DEFAULT '',
  `deviceId` varchar(255) NOT NULL DEFAULT '',
  `heightCm` double DEFAULT NULL,
  `diameterCm` double DEFAULT NULL,
  `officerName` varchar(100) NOT NULL DEFAULT '',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY `uq_monitor_once` (`qrId`, `deviceId`, `timestamp`),
  KEY `idx_mon_geotag` (`geotagId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 8. Pengaturan QR & Cutoff
CREATE TABLE IF NOT EXISTS `qr_settings` (
  `k` varchar(50) NOT NULL PRIMARY KEY,
  `v` varchar(255) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 9. Log Ekspor Data
CREATE TABLE IF NOT EXISTS `export_log` (
  `id` int(11) NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `scope` varchar(20) NOT NULL,
  `type` varchar(20) NOT NULL,
  `mode` varchar(12) NOT NULL DEFAULT 'full',
  `since_id` int(11) NOT NULL DEFAULT 0,
  `last_id` int(11) NOT NULL DEFAULT 0,
  `row_count` int(11) NOT NULL DEFAULT 0,
  `admin` varchar(100) DEFAULT NULL,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  KEY `idx_export_scope` (`scope`, `type`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

SET FOREIGN_KEY_CHECKS = 1;
