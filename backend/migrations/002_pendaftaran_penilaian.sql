-- PERSAWI 2026 - Migrasi 002: Registrasi Peserta + Penilaian Lomba
-- Target: MariaDB 10.5+ (VPS Nginx + MariaDB)
-- Menjalankan: mysql -u persawi -p persawi_db < 002_pendaftaran_penilaian.sql

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ============================================================
-- 1. Ubah role ENUM: tambah pendamping + juri
-- ============================================================
ALTER TABLE `users`
  MODIFY COLUMN `role` ENUM('admin','media','pendamping','juri') NOT NULL DEFAULT 'media';

-- ============================================================
-- 2. Tabel: competitions (daftar lomba + rubrik kriteria)
-- ============================================================
CREATE TABLE IF NOT EXISTS `competitions` (
  `id` VARCHAR(64) NOT NULL,
  `nama` VARCHAR(128) NOT NULL,
  `kategori` VARCHAR(64) NOT NULL DEFAULT 'Kegiatan_Lomba',
  `criteria` TEXT DEFAULT NULL COMMENT 'JSON array: [{name, max_score}]',
  `description` TEXT DEFAULT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_kategori` (`kategori`),
  KEY `idx_is_active` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4mb4 COLLATE=utf8mb4mb4_unicode_ci;

-- ============================================================
-- 3. Tabel: registrations (kontingen / sekolah)
-- ============================================================
CREATE TABLE IF NOT EXISTS `registrations` (
  `id` VARCHAR(64) NOT NULL,
  `sekolah` VARCHAR(200) NOT NULL,
  `pendamping_nama` VARCHAR(128) NOT NULL,
  `pendamping_telepon` VARCHAR(32) NOT NULL,
  `user_id` INT UNSIGNED DEFAULT NULL COMMENT 'FK ke users.id (role pendamping)',
  `status` ENUM('draft','submitted','verified','rejected') NOT NULL DEFAULT 'draft',
  `notes` TEXT DEFAULT NULL,
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_sekolah` (`sekolah`),
  KEY `idx_user_id` (`user_id`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4mb4 COLLATE=utf8mb4mb4_unicode_ci;

-- ============================================================
-- 4. Tabel: participants (data siswa)
-- ============================================================
CREATE TABLE IF NOT EXISTS `participants` (
  `id` VARCHAR(64) NOT NULL,
  `registration_id` VARCHAR(64) NOT NULL,
  `nama` VARCHAR(128) NOT NULL,
  `kelas` VARCHAR(32) NOT NULL,
  `ukuran_baju` VARCHAR(16) NOT NULL DEFAULT '',
  `foto_url` VARCHAR(500) DEFAULT NULL,
  `surat_izin_url` VARCHAR(500) DEFAULT NULL,
  `kartu_keluarga_url` VARCHAR(500) DEFAULT NULL,
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_registration` (`registration_id`),
  KEY `idx_nama` (`nama`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4mb4 COLLATE=utf8mb4mb4_unicode_ci;

-- ============================================================
-- 5. Tabel: participant_lomba (M:N siswa <-> lomba)
-- ============================================================
CREATE TABLE IF NOT EXISTS `participant_lomba` (
  `participant_id` VARCHAR(64) NOT NULL,
  `competition_id` VARCHAR(64) NOT NULL,
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`participant_id`, `competition_id`),
  KEY `idx_competition` (`competition_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4mb4 COLLATE=utf8mb4mb4_unicode_ci;

-- ============================================================
-- 6. Tabel: teams (regu per lomba, di bawah kontingen)
-- ============================================================
CREATE TABLE IF NOT EXISTS `teams` (
  `id` VARCHAR(64) NOT NULL,
  `registration_id` VARCHAR(64) NOT NULL,
  `competition_id` VARCHAR(64) NOT NULL,
  `nama` VARCHAR(128) NOT NULL,
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_registration` (`registration_id`),
  KEY `idx_competition` (`competition_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4mb4 COLLATE=utf8mb4mb4_unicode_ci;

-- ============================================================
-- 7. Tabel: team_members (anggota team)
-- ============================================================
CREATE TABLE IF NOT EXISTS `team_members` (
  `team_id` VARCHAR(64) NOT NULL,
  `participant_id` VARCHAR(64) NOT NULL,
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`team_id`, `participant_id`),
  KEY `idx_participant` (`participant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4mb4 COLLATE=utf8mb4mb4_unicode_ci;

-- ============================================================
-- 8. Tabel: competition_schedule (jadwal lomba)
-- ============================================================
CREATE TABLE IF NOT EXISTS `competition_schedule` (
  `id` VARCHAR(64) NOT NULL,
  `competition_id` VARCHAR(64) NOT NULL,
  `tanggal` DATE NOT NULL,
  `jam` TIME NOT NULL,
  `lokasi` VARCHAR(200) NOT NULL DEFAULT '',
  `keterangan` TEXT DEFAULT NULL,
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_competition` (`competition_id`),
  KEY `idx_tanggal` (`tanggal`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4mb4 COLLATE=utf8mb4mb4_unicode_ci;

-- ============================================================
-- 9. Tabel: scores (nilai per kriteria, 3 level scope)
-- ============================================================
CREATE TABLE IF NOT EXISTS `scores` (
  `id` VARCHAR(64) NOT NULL,
  `competition_id` VARCHAR(64) NOT NULL,
  `scope` ENUM('siswa','team','kontingen') NOT NULL DEFAULT 'siswa',
  `participant_id` VARCHAR(64) DEFAULT NULL,
  `team_id` VARCHAR(64) DEFAULT NULL,
  `registration_id` VARCHAR(64) DEFAULT NULL,
  `juri_id` INT UNSIGNED DEFAULT NULL COMMENT 'FK ke users.id (role juri)',
  `criteria_scores` TEXT DEFAULT NULL COMMENT 'JSON: {"Kriteria A": 85, "Kriteria B": 90}',
  `total` DECIMAL(6,2) NOT NULL DEFAULT 0,
  `is_published` TINYINT(1) NOT NULL DEFAULT 0,
  `notes` TEXT DEFAULT NULL,
  `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_competition` (`competition_id`),
  KEY `idx_scope` (`scope`),
  KEY `idx_participant` (`participant_id`),
  KEY `idx_team` (`team_id`),
  KEY `idx_registration` (`registration_id`),
  KEY `idx_juri` (`juri_id`),
  KEY `idx_published` (`is_published`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4mb4 COLLATE=utf8mb4mb4_unicode_ci;

-- ============================================================
-- 10. Tabel: juri_assignments (juri di-assign ke lomba tertentu)
-- ============================================================
CREATE TABLE IF NOT EXISTS `juri_assignments` (
  `juri_id` INT UNSIGNED NOT NULL,
  `competition_id` VARCHAR(64) NOT NULL,
  `assigned_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`juri_id`, `competition_id`),
  KEY `idx_competition` (`competition_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4mb4 COLLATE=utf8mb4mb4_unicode_ci;

-- ============================================================
-- 11. Config baru
-- ============================================================
INSERT INTO `config` (`config_key`, `config_value`) VALUES
  ('PENDAFTARAN_ENABLED', 'true'),
  ('PENDAFTARAN_DEADLINE', '2026-12-10'),
  ('MAX_SISWA_PER_KONTINGEN', '50'),
  ('MAX_FILE_MB_PENDAFTARAN', '5'),
  ('UPLOAD_DIR', '/var/www/persawi/uploads')
ON DUPLICATE KEY UPDATE `config_value` = VALUES(`config_value`);

-- ============================================================
-- 12. Seed competitions (daftar lomba awal PERSAWI)
-- ============================================================
INSERT INTO `competitions` (`id`, `nama`, `kategori`, `criteria`, `description`, `is_active`) VALUES
  ('COMP-LKBB', 'Lomba Ketangkasan Baris Berbaris (LKBB)', 'Kegiatan_Lomba',
   '[{"name":"Kerapian Baris","max_score":30},{"name":"Kekompakan","max_score":30},{"name":"Kreativitas Yel","max_score":20},{"name":"Timing/Waktu","max_score":20}]',
   'Dinilai per regu/kontingen', 1),
  ('COMP-PIONERING', 'Pionering', 'Kegiatan_Lomba',
   '[{"name":"Konstruksi","max_score":40},{"name":"Kerapian","max_score":30},{"name":"Kreativitas","max_score":30}]',
   'Dinilai per regu/kontingen', 1),
  ('COMP-MHQ', 'Musabaqah Hifdzil Qur''an (MHQ)', 'Kegiatan_Lomba',
   '[{"name":"Tajwid","max_score":40},{"name":"Makhraj","max_score":30},{"name":"Nada/Ikhfa","max_score":30}]',
   'Dinilai per siswa', 1),
  ('COMP-CCI', 'Cerdas Cermat Islam (CCI)', 'Kegiatan_Lomba',
   '[{"name":"Kecepatan","max_score":30},{"name":"Ketepatan Jawaban","max_score":50},{"name":"Kedisiplinan","max_score":20}]',
   'Dinilai per tim/kontingen', 1),
  ('COMP-ADZAN', 'Adzan', 'Kegiatan_Lomba',
   '[{"name":"Tajwid","max_score":40},{"name":"Makhraj","max_score":30},{"name":"Nada","max_score":30}]',
   'Dinilai per siswa', 1),
  ('COMP-MASAK', 'Memasak / Tata Boga Rimba', 'Makan_Bersama',
   '[{"name":"Rasa","max_score":40},{"name":"Tampilan","max_score":30},{"name":"Kreativitas","max_score":30}]',
   'Dinilai per tim/kontingen', 1),
  ('COMP-PENTAS', 'Pentas Seni', 'Kegiatan_Lomba',
   '[{"name":"Konsep/Rasa","max_score":40},{"name":"Ekspresi","max_score":30},{"name":"Kreativitas","max_score":30}]',
   'Dinilai per regu/kontingen', 1),
  ('COMP-JELAJAH', 'Penjelajahan / Tadabbur Alam', 'Kegiatan_Lomba',
   '[{"name":"Kerjasama Tim","max_score":40},{"name":"Ketepatan Rute","max_score":30},{"name":"Kreativitas","max_score":30}]',
   'Dinilai per regu/kontingen', 1),
  ('COMP-OPERASI', 'Operasi Semut (Bakti Sosial)', 'Candid_Lainnya',
   '[{"name":"Kepedulian","max_score":40},{"name":"Kerjasama","max_score":30},{"name":"Kreativitas","max_score":30}]',
   'Dinilai per kontingen', 1),
  ('COMP-TESTIMONI', 'Testimoni Perjalanan', 'Keberangkatan_Kedatangan',
   '[{"name":"Kreativitas","max_score":50},{"name":"Konten","max_score":50}]',
   'Dinilai per kontingen', 1)
ON DUPLICATE KEY UPDATE
  `nama` = VALUES(`nama`), `criteria` = VALUES(`criteria`), `description` = VALUES(`description`);

SET FOREIGN_KEY_CHECKS = 1;

-- ============================================================
-- Selesai. Verifikasi:
--   SELECT COUNT(*) FROM competitions;  -- harus 10
--   SELECT COLUMN_TYPE FROM information_schema.columns
--     WHERE table_schema='persawi_db' AND table_name='users' AND column_name='role';
-- ============================================================