-- PERSAWI 2026 Backend - MariaDB Schema
-- Versi: 1.0.0
-- Target: MariaDB 10.5+ (VPS Nginx + MariaDB)

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ============================================================
-- Table: config (key-value)
-- ============================================================
CREATE TABLE IF NOT EXISTS `config` (
  `config_key` VARCHAR(64) NOT NULL,
  `config_value` TEXT DEFAULT NULL,
  `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`config_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Table: users
-- ============================================================
CREATE TABLE IF NOT EXISTS `users` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `username` VARCHAR(64) NOT NULL,
  `password` VARCHAR(255) DEFAULT '' COMMENT 'Legacy plaintext, dikosongkan setelah PBKDF2 hash',
  `role` ENUM('admin','media') NOT NULL DEFAULT 'media',
  `unit` VARCHAR(128) DEFAULT '',
  `nama` VARCHAR(128) DEFAULT '',
  `telepon` VARCHAR(32) DEFAULT '',
  `email` VARCHAR(128) DEFAULT '',
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `password_salt` VARCHAR(64) DEFAULT '',
  `password_hash` VARCHAR(128) DEFAULT '',
  `password_algo` VARCHAR(32) DEFAULT '',
  `must_change_password` TINYINT(1) NOT NULL DEFAULT 0,
  `failed_attempts` INT UNSIGNED NOT NULL DEFAULT 0,
  `locked_until` DATETIME DEFAULT NULL,
  `last_login_at` DATETIME DEFAULT NULL,
  `token_version` INT UNSIGNED NOT NULL DEFAULT 0,
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_username` (`username`),
  KEY `idx_role` (`role`),
  KEY `idx_unit` (`unit`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Table: media
-- ============================================================
CREATE TABLE IF NOT EXISTS `media` (
  `id` VARCHAR(64) NOT NULL,
  `timestamp` DATETIME DEFAULT NULL,
  `unit` VARCHAR(128) DEFAULT '',
  `uploader` VARCHAR(128) DEFAULT '',
  `kategori` VARCHAR(128) DEFAULT '',
  `filename` VARCHAR(255) DEFAULT '',
  `filetype` ENUM('image','video') NOT NULL DEFAULT 'image',
  `drive_url` TEXT DEFAULT NULL,
  `file_id` VARCHAR(255) DEFAULT '' COMMENT 'Tidak dipakai lagi (R2-only), tetap ada untuk migrasi',
  `keterangan` TEXT DEFAULT NULL,
  `task_id` VARCHAR(64) DEFAULT NULL,
  `storage_type` ENUM('r2') NOT NULL DEFAULT 'r2' COMMENT 'R2-only setelah migrasi; kolom tetap ada untuk kompatibilitas frontend',
  `batch_id` VARCHAR(64) DEFAULT '',
  `size_bytes` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `status` ENUM('published','pending','rejected','draft') NOT NULL DEFAULT 'published',
  `review_note` TEXT DEFAULT NULL,
  `reviewed_by` VARCHAR(64) DEFAULT '',
  `reviewed_at` DATETIME DEFAULT NULL,
  `deleted_at` DATETIME DEFAULT NULL,
  `deleted_by` VARCHAR(64) DEFAULT '',
  `updated_at` DATETIME DEFAULT NULL,
  `poster_url` TEXT DEFAULT NULL,
  `checksum` VARCHAR(255) DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `idx_unit` (`unit`),
  KEY `idx_task` (`task_id`),
  KEY `idx_batch` (`batch_id`),
  KEY `idx_status` (`status`),
  KEY `idx_deleted` (`deleted_at`),
  KEY `idx_timestamp` (`timestamp`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Table: rundown
-- ============================================================
CREATE TABLE IF NOT EXISTS `rundown` (
  `id` VARCHAR(64) NOT NULL,
  `tanggal` DATE NOT NULL,
  `jam` TIME NOT NULL,
  `judul` VARCHAR(255) NOT NULL,
  `kategori` VARCHAR(128) DEFAULT '',
  `lokasi` VARCHAR(255) DEFAULT '',
  `keterangan` TEXT DEFAULT NULL,
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME DEFAULT NULL,
  `assigned_units` TEXT DEFAULT NULL COMMENT 'Comma-separated unit names; kosong = semua unit',
  PRIMARY KEY (`id`),
  KEY `idx_tanggal` (`tanggal`),
  KEY `idx_kategori` (`kategori`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Table: task_progress
-- ============================================================
CREATE TABLE IF NOT EXISTS `task_progress` (
  `task_id` VARCHAR(64) NOT NULL,
  `unit` VARCHAR(128) NOT NULL,
  `status` VARCHAR(32) NOT NULL DEFAULT 'Belum',
  `completed_at` DATETIME DEFAULT NULL,
  `completed_by` VARCHAR(64) DEFAULT '',
  `media_id` VARCHAR(64) DEFAULT '',
  `keterangan` TEXT DEFAULT NULL,
  PRIMARY KEY (`task_id`, `unit`),
  KEY `idx_unit` (`unit`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Table: audit_log
-- ============================================================
CREATE TABLE IF NOT EXISTS `audit_log` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `timestamp` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `actor` VARCHAR(64) DEFAULT '',
  `role` VARCHAR(16) DEFAULT '',
  `action` VARCHAR(64) NOT NULL,
  `entity_type` VARCHAR(32) DEFAULT '',
  `entity_id` VARCHAR(64) DEFAULT '',
  `detail` TEXT DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_timestamp` (`timestamp`),
  KEY `idx_action` (`action`),
  KEY `idx_actor` (`actor`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Table: reminder_log
-- ============================================================
CREATE TABLE IF NOT EXISTS `reminder_log` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `task_id` VARCHAR(64) NOT NULL,
  `unit` VARCHAR(128) NOT NULL,
  `email` VARCHAR(128) DEFAULT '',
  `sent_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  `status` VARCHAR(16) DEFAULT 'sent',
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_task_unit` (`task_id`, `unit`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Table: album_stats
-- ============================================================
CREATE TABLE IF NOT EXISTS `album_stats` (
  `batch_id` VARCHAR(64) NOT NULL,
  `likes` INT UNSIGNED NOT NULL DEFAULT 0,
  `comments` INT UNSIGNED NOT NULL DEFAULT 0,
  `views` INT UNSIGNED NOT NULL DEFAULT 0,
  `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`batch_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Table: likes
-- ============================================================
CREATE TABLE IF NOT EXISTS `likes` (
  `batch_id` VARCHAR(64) NOT NULL,
  `visitor_id` VARCHAR(64) NOT NULL,
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`batch_id`, `visitor_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Table: comments
-- ============================================================
CREATE TABLE IF NOT EXISTS `comments` (
  `id` VARCHAR(64) NOT NULL,
  `batch_id` VARCHAR(64) NOT NULL,
  `item_id` VARCHAR(64) DEFAULT '',
  `visitor_id` VARCHAR(64) NOT NULL,
  `name` VARCHAR(40) NOT NULL,
  `text` TEXT NOT NULL,
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  `status` ENUM('published','rejected') NOT NULL DEFAULT 'published',
  PRIMARY KEY (`id`),
  KEY `idx_batch` (`batch_id`),
  KEY `idx_visitor` (`visitor_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Table: views
-- ============================================================
CREATE TABLE IF NOT EXISTS `views` (
  `batch_id` VARCHAR(64) NOT NULL,
  `visitor_id` VARCHAR(64) NOT NULL,
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`batch_id`, `visitor_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Table: sessions (placeholder untuk migrasi future; tidak dipakai oleh token stateless)
-- ============================================================
CREATE TABLE IF NOT EXISTS `sessions` (
  `session_id` VARCHAR(64) NOT NULL,
  `user_id` INT UNSIGNED DEFAULT NULL,
  `data` TEXT DEFAULT NULL,
  `expires_at` DATETIME DEFAULT NULL,
  PRIMARY KEY (`session_id`),
  KEY `idx_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Seed config default
-- ============================================================
INSERT INTO `config` (`config_key`, `config_value`) VALUES
  ('FOLDER_ID', 'TEMPEL_FOLDER_ID_DISINI'),
  ('EVENT_NAME', 'PERSAWI 2026'),
  ('EVENT_SUBTITLE', 'Perkemahan Santri Wahdah Islamiyah'),
  ('EVENT_SLOGAN', 'Tunas Muda Berjiwa Rabbani Menuju Luwu Timur Juara'),
  ('SEKOLAH', 'SDIT Insan Rabbani Malili'),
  ('USER_COUNTER', '0'),
  ('MAX_FILE_MB', '25'),
  ('MAX_R2_MB', '2048'),
  ('FORCE_R2_ALL', 'true'),
  ('GALLERY_PAGE_SIZE', '24'),
  ('DEFAULT_MEDIA_STATUS', 'published'),
  ('ENABLE_MODERATION', 'false'),
  ('REMINDER_ENABLED', 'false'),
  ('REMINDER_HOURS_BEFORE', '12'),
  ('STORAGE_QUOTA_MB_PER_UNIT', '0'),
  ('AUTH_ITERATIONS', '5000'),
  ('AUTH_MAX_ATTEMPTS', '5'),
  ('AUTH_LOCK_MINUTES', '15'),
  ('ENABLE_PWA', 'true')
ON DUPLICATE KEY UPDATE `config_value` = VALUES(`config_value`);

-- ============================================================
-- Seed users default
-- ============================================================
INSERT INTO `users` (`username`, `password`, `role`, `unit`, `nama`, `is_active`) VALUES
  ('admin', 'admin2026', 'admin', 'Koordinator YPWI', 'Akbar Irwansya', 1),
  ('malili1', 'media2026', 'media', 'SDIT Insan Rabbani Malili', 'Tim Media 1', 1)
ON DUPLICATE KEY UPDATE `username` = VALUES(`username`);

SET FOREIGN_KEY_CHECKS = 1;