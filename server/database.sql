-- ==============================================================================
-- Forafa-App Database Schema & Initial Seed Data (MySQL)
-- ==============================================================================
--
-- CATATAN: file ini TIDAK lagi membuat/memilih database sendiri.
-- Nama database berasal dari DB_DATABASE di server/.env (default
-- 'forafa_db', lihat server/src/config/config.php). setup.php sudah
-- membuat database itu (bila belum ada) dan memilihnya sebelum
-- mengeksekusi file ini, jadi jalankan selalu lewat setup.php:
--   php server/setup.php
-- Bila file ini diimpor manual (mysql < database.sql), pilih dulu
-- database tujuannya, mis. USE `nama_db`; tanpa itu impor gagal
-- dengan "No database selected".

-- ------------------------------------------------------------------------------
-- Table Cleanup
-- ------------------------------------------------------------------------------
SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS `policy_violations`;
DROP TABLE IF EXISTS `platform_policies`;
DROP TABLE IF EXISTS `identity_review_cases`;
DROP TABLE IF EXISTS `email_otps`;
DROP TABLE IF EXISTS `recommendation_results`;
DROP TABLE IF EXISTS `recommendation_rules`;
DROP TABLE IF EXISTS `notifications`;
DROP TABLE IF EXISTS `rate_limits`;
DROP TABLE IF EXISTS `interaction_participants`;
DROP TABLE IF EXISTS `voting_answers`;
DROP TABLE IF EXISTS `voting_questions`;
DROP TABLE IF EXISTS `response_identities`;
DROP TABLE IF EXISTS `responses`;
DROP TABLE IF EXISTS `interactions`;
DROP TABLE IF EXISTS `sessions`;
DROP TABLE IF EXISTS `users`;
SET FOREIGN_KEY_CHECKS = 1;

-- ------------------------------------------------------------------------------
-- 1. Table: users
-- ------------------------------------------------------------------------------
CREATE TABLE `users` (
  `id` VARCHAR(50) NOT NULL,
  `username` VARCHAR(50) NOT NULL,
  `email` VARCHAR(255) NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `role` VARCHAR(20) NOT NULL DEFAULT 'User',
  `warning_points` INT NOT NULL DEFAULT 0,
  `warning_level` INT NOT NULL DEFAULT 0,
  `account_status` VARCHAR(30) NOT NULL DEFAULT 'active',
  `suspended_until` DATETIME NULL,
  `last_violation_at` DATETIME NULL,
  `bio` VARCHAR(160) NULL,
  `avatar` TEXT NULL,
  `username_changed_at` DATETIME NULL,
  `email_changed_at` DATETIME NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_users_username` (`username`),
  UNIQUE KEY `uk_users_email` (`email`),
  CONSTRAINT `chk_users_role` CHECK (`role` IN ('Administrator', 'User')),
  CONSTRAINT `chk_users_username_len` CHECK (CHAR_LENGTH(`username`) >= 3),
  CONSTRAINT `chk_users_account_status` CHECK (`account_status` IN ('active', 'warned', 'restricted', 'suspended', 'banned'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------------------------
-- 2. Table: sessions
-- ------------------------------------------------------------------------------
CREATE TABLE `sessions` (
  `id` VARCHAR(64) NOT NULL,
  `user_id` VARCHAR(50) NOT NULL,
  `token_hash` VARCHAR(64) NOT NULL,
  `ip_address` VARCHAR(45) NULL,
  `user_agent` TEXT NULL,
  `payload` JSON NULL,
  `last_activity_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `expires_at` DATETIME NOT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_sessions_token_hash` (`token_hash`),
  KEY `idx_sessions_user_id` (`user_id`),
  KEY `idx_sessions_expires_at` (`expires_at`),
  CONSTRAINT `fk_sessions_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------------------------
-- 3. Table: interactions
-- ------------------------------------------------------------------------------
CREATE TABLE `interactions` (
  `id` VARCHAR(50) NOT NULL,
  `owner_id` VARCHAR(50) NOT NULL,
  `kind` VARCHAR(20) NOT NULL,
  `title` VARCHAR(255) NOT NULL,
  `description` TEXT NOT NULL,
  `slug` VARCHAR(100) NOT NULL,
  `active` TINYINT(1) NOT NULL DEFAULT 1,
  `start` VARCHAR(30) NULL,
  `end` VARCHAR(30) NULL,
  `start_at` DATETIME NULL,
  `end_at` DATETIME NULL,
  `options` JSON NOT NULL,
  `recommendation_enabled` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_interactions_slug` (`slug`),
  KEY `idx_interactions_owner_id` (`owner_id`),
  KEY `idx_interactions_period` (`start_at`, `end_at`),
  CONSTRAINT `fk_interactions_owner` FOREIGN KEY (`owner_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `chk_interactions_kind` CHECK (`kind` IN ('vote', 'feedback', 'anon')),
  CONSTRAINT `chk_interactions_title_len` CHECK (CHAR_LENGTH(TRIM(`title`)) >= 3),
  CONSTRAINT `chk_interactions_period` CHECK (`end_at` IS NULL OR `start_at` IS NULL OR `end_at` > `start_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------------------------
-- 4. Table: voting_questions (Pertanyaan Bertingkat & Percabangan Voting)
-- ------------------------------------------------------------------------------
CREATE TABLE `voting_questions` (
  `id` VARCHAR(50) NOT NULL,
  `interaction_id` VARCHAR(50) NOT NULL,
  `role_key` VARCHAR(50) NOT NULL DEFAULT 'custom',
  `title` VARCHAR(255) NOT NULL,
  `description` TEXT NULL,
  `options` JSON NOT NULL,
  `sort_order` INT NOT NULL DEFAULT 1,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `depends_on_question_id` VARCHAR(50) NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_voting_questions_interaction` (`interaction_id`),
  KEY `idx_voting_questions_sort_order` (`sort_order`),
  KEY `idx_voting_questions_is_active` (`is_active`),
  CONSTRAINT `fk_voting_questions_interaction` FOREIGN KEY (`interaction_id`) REFERENCES `interactions` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_voting_questions_depends` FOREIGN KEY (`depends_on_question_id`) REFERENCES `voting_questions` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------------------------
-- 5. Table: responses (Data Jawaban Voting / Masukan)
-- ------------------------------------------------------------------------------
CREATE TABLE `responses` (
  `id` VARCHAR(50) NOT NULL,
  `interaction_id` VARCHAR(50) NOT NULL,
  `name` VARCHAR(100) NULL,
  `choice` VARCHAR(255) NULL,
  `message` TEXT NULL,
  `status` VARCHAR(30) NOT NULL DEFAULT 'Baru',
  `reply` TEXT NULL,
  `shared` TINYINT(1) NOT NULL DEFAULT 0,
  `is_anonymous` TINYINT(1) NOT NULL DEFAULT 0,
  `identity_status` VARCHAR(30) NOT NULL DEFAULT 'verified',
  `user_id` VARCHAR(50) NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_responses_interaction_id` (`interaction_id`),
  KEY `idx_responses_is_anonymous` (`is_anonymous`),
  KEY `idx_responses_user_id` (`user_id`),
  KEY `idx_responses_identity_status` (`identity_status`),
  CONSTRAINT `fk_responses_interaction` FOREIGN KEY (`interaction_id`) REFERENCES `interactions` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_responses_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------------------------
-- 6. Table: response_identities (Pemisahan Data Identitas Pemilih & Anti-Kembar)
-- Catatan: Kolom `name` & `normalized_name` TIDAK unik agar dua orang kembar/bernama
-- sama tetap dapat berpartisipasi dengan `unique_identity_key` platform masing-masing.
-- ------------------------------------------------------------------------------
CREATE TABLE `response_identities` (
  `id` VARCHAR(50) NOT NULL,
  `response_id` VARCHAR(50) NOT NULL,
  `interaction_id` VARCHAR(50) NOT NULL,
  `unique_identity_key` VARCHAR(128) NULL,
  `identity_provider` VARCHAR(30) NOT NULL DEFAULT 'unverified',
  `name` VARCHAR(100) NULL,
  `normalized_name` VARCHAR(100) NULL,
  `is_anonymous` TINYINT(1) NOT NULL DEFAULT 0,
  `ip_hash` VARCHAR(64) NULL,
  `device_fingerprint` VARCHAR(64) NULL,
  `extra_attributes` JSON NULL,
  `verification_status` VARCHAR(30) NOT NULL DEFAULT 'verified',
  `duplicate_reason` VARCHAR(255) NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_response_identities_response` (`response_id`),
  UNIQUE KEY `uk_ri_platform_identity` (`interaction_id`, `unique_identity_key`),
  KEY `idx_response_identities_interaction` (`interaction_id`),
  KEY `idx_response_identities_is_anonymous` (`is_anonymous`),
  KEY `idx_ri_normalized_name` (`interaction_id`, `normalized_name`),
  KEY `idx_ri_verification_status` (`verification_status`),
  CONSTRAINT `fk_response_identities_response` FOREIGN KEY (`response_id`) REFERENCES `responses` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_response_identities_interaction` FOREIGN KEY (`interaction_id`) REFERENCES `interactions` (`id`) ON DELETE CASCADE,
  CONSTRAINT `chk_ri_provider` CHECK (`identity_provider` IN ('google', 'whatsapp', 'user', 'unverified', 'anonymous_unverified')),
  CONSTRAINT `chk_ri_verification_status` CHECK (`verification_status` IN ('verified', 'needs_manual_review', 'confirmed_distinct', 'confirmed_duplicate'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------------------------
-- 7. Table: voting_answers (Jawaban Granular Per Pertanyaan Kepengurusan)
-- ------------------------------------------------------------------------------
CREATE TABLE `voting_answers` (
  `id` VARCHAR(50) NOT NULL,
  `response_id` VARCHAR(50) NOT NULL,
  `question_id` VARCHAR(50) NOT NULL,
  `role_key` VARCHAR(50) NOT NULL,
  `choice` VARCHAR(255) NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_voting_answers_response` (`response_id`),
  KEY `idx_voting_answers_question` (`question_id`),
  CONSTRAINT `fk_voting_answers_response` FOREIGN KEY (`response_id`) REFERENCES `responses` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_voting_answers_question` FOREIGN KEY (`question_id`) REFERENCES `voting_questions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ------------------------------------------------------------------------------
-- 8. Table: email_otps (Kode verifikasi pendaftaran 5 digit via email)
-- ------------------------------------------------------------------------------
CREATE TABLE `email_otps` (
  `id` VARCHAR(50) NOT NULL,
  `email` VARCHAR(255) NOT NULL,
  `otp_hash` VARCHAR(64) NOT NULL,
  `verification_token` VARCHAR(64) NULL,
  `token_expires_at` DATETIME NULL,
  `attempts` INT NOT NULL DEFAULT 0,
  `status` VARCHAR(20) NOT NULL DEFAULT 'pending',
  `expires_at` DATETIME NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_email_otps_email` (`email`),
  KEY `idx_email_otps_token` (`verification_token`),
  KEY `idx_email_otps_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------------------------
-- 9. Table: interaction_participants (Satu Identitas = Satu Voting per Link)
-- ------------------------------------------------------------------------------
CREATE TABLE `interaction_participants` (
  `id` VARCHAR(50) NOT NULL,
  `interaction_id` VARCHAR(50) NOT NULL,
  `participant_type` VARCHAR(20) NOT NULL,
  `identifier_hash` VARCHAR(64) NOT NULL,
  `response_id` VARCHAR(50) NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_participant` (`interaction_id`, `participant_type`, `identifier_hash`),
  KEY `idx_participants_interaction` (`interaction_id`),
  KEY `idx_participants_response` (`response_id`),
  CONSTRAINT `fk_participants_interaction` FOREIGN KEY (`interaction_id`) REFERENCES `interactions` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_participants_response` FOREIGN KEY (`response_id`) REFERENCES `responses` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------------------------
-- 10. Table: recommendation_rules (Aturan IF-ELSE Rekomendasi Voting)
-- ------------------------------------------------------------------------------
CREATE TABLE `recommendation_rules` (
  `id` VARCHAR(50) NOT NULL,
  `interaction_id` VARCHAR(50) NOT NULL,
  `target_question_id` VARCHAR(50) NOT NULL,
  `conditions` JSON NOT NULL,
  `recommended_choice` VARCHAR(255) NOT NULL,
  `priority` INT NOT NULL DEFAULT 0,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_recommendation_rules_interaction` (`interaction_id`),
  KEY `idx_recommendation_rules_target` (`target_question_id`),
  KEY `idx_recommendation_rules_priority` (`priority`),
  CONSTRAINT `fk_recommendation_rules_interaction` FOREIGN KEY (`interaction_id`) REFERENCES `interactions` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_recommendation_rules_target` FOREIGN KEY (`target_question_id`) REFERENCES `voting_questions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------------------------
-- 11. Table: recommendation_results (Hasil Rekomendasi per Pengisian)
-- ------------------------------------------------------------------------------
CREATE TABLE `recommendation_results` (
  `id` VARCHAR(50) NOT NULL,
  `response_id` VARCHAR(50) NOT NULL,
  `interaction_id` VARCHAR(50) NOT NULL,
  `mode` VARCHAR(20) NOT NULL DEFAULT 'manual',
  `recommendations` JSON NULL,
  `matched_rule_ids` JSON NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_recommendation_results_response` (`response_id`),
  KEY `idx_recommendation_results_interaction` (`interaction_id`),
  CONSTRAINT `fk_recommendation_results_response` FOREIGN KEY (`response_id`) REFERENCES `responses` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_recommendation_results_interaction` FOREIGN KEY (`interaction_id`) REFERENCES `interactions` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------------------------
-- 12. Table: rate_limits (Penyimpanan Counter Rate Limiting)
-- ------------------------------------------------------------------------------
CREATE TABLE `rate_limits` (
  `key_hash` VARCHAR(64) NOT NULL,
  `hits` INT NOT NULL DEFAULT 1,
  `reset_at` DATETIME NOT NULL,
  PRIMARY KEY (`key_hash`),
  KEY `idx_rate_limits_reset` (`reset_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------------------------
-- 13. Table: notifications (Notifikasi Balasan untuk Pengisi)
-- ------------------------------------------------------------------------------
CREATE TABLE `notifications` (
  `id` VARCHAR(50) NOT NULL,
  `user_id` VARCHAR(50) NOT NULL,
  `response_id` VARCHAR(50) NULL,
  `interaction_id` VARCHAR(50) NULL,
  `type` VARCHAR(30) NOT NULL DEFAULT 'reply',
  `title` VARCHAR(255) NOT NULL,
  `message` TEXT NULL,
  `is_read` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_notifications_user` (`user_id`),
  KEY `idx_notifications_is_read` (`is_read`),
  CONSTRAINT `fk_notifications_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_notifications_response` FOREIGN KEY (`response_id`) REFERENCES `responses` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_notifications_interaction` FOREIGN KEY (`interaction_id`) REFERENCES `interactions` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------------------------
-- 14. Table: identity_review_cases (Pemeriksaan Manual Identitas Kembar / Data Sama)
-- ------------------------------------------------------------------------------
CREATE TABLE `identity_review_cases` (
  `id` VARCHAR(50) NOT NULL,
  `interaction_id` VARCHAR(50) NOT NULL,
  `response_id` VARCHAR(50) NOT NULL,
  `matched_response_id` VARCHAR(50) NULL,
  `match_type` VARCHAR(50) NOT NULL,
  `confidence_score` INT NOT NULL DEFAULT 50,
  `shared_attributes` JSON NULL,
  `status` VARCHAR(30) NOT NULL DEFAULT 'pending',
  `reviewer_id` VARCHAR(50) NULL,
  `review_note` TEXT NULL,
  `reviewed_at` DATETIME NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_irc_interaction` (`interaction_id`),
  KEY `idx_irc_response` (`response_id`),
  KEY `idx_irc_status` (`status`),
  CONSTRAINT `fk_irc_interaction` FOREIGN KEY (`interaction_id`) REFERENCES `interactions` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_irc_response` FOREIGN KEY (`response_id`) REFERENCES `responses` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_irc_matched_response` FOREIGN KEY (`matched_response_id`) REFERENCES `responses` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_irc_reviewer` FOREIGN KEY (`reviewer_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------------------------
-- 15. Table: platform_policies (Kebijakan Platform & Larangan AI di Database)
-- ------------------------------------------------------------------------------
CREATE TABLE `platform_policies` (
  `policy_key` VARCHAR(80) NOT NULL,
  `policy_value` VARCHAR(255) NOT NULL,
  `description` TEXT NULL,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`policy_key`),
  CONSTRAINT `chk_no_ai_integration` CHECK (`policy_key` != 'allow_ai_integration' OR `policy_value` = '0')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------------------------
-- 16. Table: policy_violations (Log Penolakan Penggunaan AI & Input Tidak Valid)
-- ------------------------------------------------------------------------------
CREATE TABLE `policy_violations` (
  `id` VARCHAR(50) NOT NULL,
  `violation_type` VARCHAR(50) NOT NULL,
  `endpoint` VARCHAR(150) NOT NULL,
  `field_name` VARCHAR(80) NULL,
  `reason` TEXT NOT NULL,
  `ip_hash` VARCHAR(64) NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_pv_type` (`violation_type`),
  KEY `idx_pv_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------------------------
-- 14. Table: user_violations (Riwayat Pelanggaran Pengguna & Aktor Publik)
-- ------------------------------------------------------------------------------
CREATE TABLE `user_violations` (
  `id` VARCHAR(50) NOT NULL,
  `user_id` VARCHAR(50) NULL,
  `actor_key` VARCHAR(128) NOT NULL,
  `violation_type` VARCHAR(60) NOT NULL,
  `severity` VARCHAR(20) NOT NULL DEFAULT 'medium',
  `points` INT NOT NULL DEFAULT 2,
  `warning_level_at_event` INT NOT NULL DEFAULT 0,
  `consequence_applied` VARCHAR(60) NOT NULL DEFAULT 'none',
  `endpoint` VARCHAR(150) NULL,
  `description` TEXT NOT NULL,
  `issued_by` VARCHAR(50) NULL,
  `is_resolved` TINYINT(1) NOT NULL DEFAULT 0,
  `resolved_note` TEXT NULL,
  `resolved_at` DATETIME NULL,
  `expires_at` DATETIME NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_uv_user_id` (`user_id`),
  KEY `idx_uv_actor_key` (`actor_key`),
  KEY `idx_uv_resolved` (`is_resolved`),
  KEY `idx_uv_created` (`created_at`),
  CONSTRAINT `fk_uv_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_uv_issuer` FOREIGN KEY (`issued_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  CONSTRAINT `chk_uv_severity` CHECK (`severity` IN ('low', 'medium', 'high', 'critical'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------------------------
-- 15. Table: user_sanctions (Status Peringatan & Sanksi Aktif Per Pengguna/Aktor)
-- ------------------------------------------------------------------------------
CREATE TABLE `user_sanctions` (
  `id` VARCHAR(50) NOT NULL,
  `user_id` VARCHAR(50) NULL,
  `actor_key` VARCHAR(128) NOT NULL,
  `total_points` INT NOT NULL DEFAULT 0,
  `warning_level` INT NOT NULL DEFAULT 0,
  `sanction_status` VARCHAR(30) NOT NULL DEFAULT 'active',
  `restricted_until` DATETIME NULL,
  `suspended_until` DATETIME NULL,
  `last_violation_at` DATETIME NULL,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_us_actor_key` (`actor_key`),
  KEY `idx_us_user_id` (`user_id`),
  KEY `idx_us_status` (`sanction_status`),
  CONSTRAINT `fk_us_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `chk_us_status` CHECK (`sanction_status` IN ('active', 'warned', 'restricted', 'suspended', 'banned'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------------------------
-- SEED DATA
-- ------------------------------------------------------------------------------

-- Seed Users (Passwords: admin12345, forafa123, budi12345)
INSERT INTO `users` (`id`, `username`, `email`, `password_hash`, `role`, `created_at`) VALUES
('u1', 'admin', 'admin@forafa.app', '$2y$10$jDdwQk2WUnbUM5XFJCQoB./vsH9.F7yOQnVCw.xKyB0vjKNvnJhce', 'Administrator', NOW() - INTERVAL 40 DAY),
('u2', 'forafa', 'rina@desa-mekar.id', '$2y$10$VqdpHBQQtsmxuT3D4Vv4C.quHuFIKvy66azOjkDe/wGUTmbzRywNC', 'User', NOW() - INTERVAL 33 DAY),
('u3', 'budi_rw', 'budi@rw05.id', '$2y$10$VqqUhYBx1T4VgjY/VFK25e8OBpWVsv17383couDyfUJK2sANEqQDK', 'User', NOW() - INTERVAL 25 DAY);

-- Seed Interactions
INSERT INTO `interactions` (`id`, `owner_id`, `kind`, `title`, `description`, `slug`, `active`, `start`, `end`, `start_at`, `end_at`, `options`, `created_at`) VALUES
('i1', 'u2', 'vote', 'Pilih nama taman baru RW 05', 'Warga memilih satu nama untuk taman yang baru diresmikan.', 'taman-rw05', 1, DATE_FORMAT(UTC_TIMESTAMP() - INTERVAL 3 DAY, '%Y-%m-%d'), DATE_FORMAT(UTC_TIMESTAMP() + INTERVAL 10 DAY, '%Y-%m-%d'), UTC_TIMESTAMP() - INTERVAL 3 DAY, UTC_TIMESTAMP() + INTERVAL 10 DAY, '["Taman Mekar Asri", "Taman Bhineka", "Taman Sudirman Hijau", "Taman Cahaya"]', NOW() - INTERVAL 3 DAY),
('i2', 'u2', 'feedback', 'Kritik & Saran layanan posyandu', 'Sampaikan masukan agar layanan posyandu semakin nyaman.', 'posyandu', 1, DATE_FORMAT(UTC_TIMESTAMP() - INTERVAL 14 DAY, '%Y-%m-%d'), DATE_FORMAT(UTC_TIMESTAMP() + INTERVAL 30 DAY, '%Y-%m-%d'), UTC_TIMESTAMP() - INTERVAL 14 DAY, UTC_TIMESTAMP() + INTERVAL 30 DAY, '["Jadwal", "Fasilitas", "Petugas"]', NOW() - INTERVAL 8 DAY),
('i3', 'u2', 'anon', 'Kotak suara warga', 'Tulis apa saja tanpa menampilkan identitas Anda.', 'kotak-suara', 1, DATE_FORMAT(UTC_TIMESTAMP() - INTERVAL 30 DAY, '%Y-%m-%d'), DATE_FORMAT(UTC_TIMESTAMP() + INTERVAL 60 DAY, '%Y-%m-%d'), UTC_TIMESTAMP() - INTERVAL 30 DAY, UTC_TIMESTAMP() + INTERVAL 60 DAY, '[]', NOW() - INTERVAL 16 DAY),
('i4', 'u3', 'vote', 'Pilih pengurus RT baru', 'Pemilihan lengkap kepengurusan RT periode 2026-2028.', 'pilih-ketua-rt', 1, DATE_FORMAT(UTC_TIMESTAMP() - INTERVAL 1 DAY, '%Y-%m-%d'), DATE_FORMAT(UTC_TIMESTAMP() + INTERVAL 7 DAY, '%Y-%m-%d'), UTC_TIMESTAMP() - INTERVAL 1 DAY, UTC_TIMESTAMP() + INTERVAL 7 DAY, '["Pak Suryo", "Bu Ratna", "Pak Hasan"]', NOW() - INTERVAL 1 DAY),
('i5', 'u3', 'feedback', 'Masukan kebersihan lingkungan', 'Sampaikan saran untuk program kebersihan RW.', 'kebersihan-rw', 1, DATE_FORMAT(UTC_TIMESTAMP() - INTERVAL 5 DAY, '%Y-%m-%d'), DATE_FORMAT(UTC_TIMESTAMP() + INTERVAL 25 DAY, '%Y-%m-%d'), UTC_TIMESTAMP() - INTERVAL 5 DAY, UTC_TIMESTAMP() + INTERVAL 25 DAY, '["Jadwal", "Peralatan", "Petugas"]', NOW() - INTERVAL 5 DAY);

-- Seed Voting Questions for i4 (Relasi Ketua, Wakil, Sekretaris, Bendahara)
INSERT INTO `voting_questions` (`id`, `interaction_id`, `role_key`, `title`, `description`, `options`, `sort_order`, `is_active`, `depends_on_question_id`, `created_at`) VALUES
('vq_1', 'i4', 'ketua', 'Pilih Ketua RT', 'Pilih kandidat terbaik untuk posisi Ketua RT', '["Pak Suryo", "Bu Ratna", "Pak Hasan"]', 1, 1, NULL, NOW() - INTERVAL 1 DAY),
('vq_2', 'i4', 'wakil', 'Pilih Wakil Ketua RT', 'Pilih kandidat untuk mendampingi Ketua RT (tidak boleh sama dengan pilihan Ketua)', '["Pak Suryo", "Bu Ratna", "Pak Hasan"]', 2, 1, 'vq_1', NOW() - INTERVAL 1 DAY),
('vq_3', 'i4', 'sekretaris', 'Pilih Sekretaris RT', 'Pilih penanggung jawab administrasi warga', '["Bu Ani", "Pak Joko", "Siti"]', 3, 1, 'vq_1', NOW() - INTERVAL 1 DAY),
('vq_4', 'i4', 'bendahara', 'Pilih Bendahara RT', 'Pilih pengelola keuangan warga (tidak boleh sama dengan pilihan Sekretaris)', '["Bu Dewi", "Pak Hendra", "Siti"]', 4, 1, 'vq_1', NOW() - INTERVAL 1 DAY);

-- Seed Responses (Jawaban Voting)
INSERT INTO `responses` (`id`, `interaction_id`, `name`, `choice`, `message`, `status`, `reply`, `shared`, `is_anonymous`, `created_at`) VALUES
('v0', 'i1', 'Budi', 'Taman Mekar Asri', NULL, 'Baru', NULL, 0, 0, NOW() - INTERVAL 50 HOUR),
('v1', 'i1', 'Sari', 'Taman Mekar Asri', NULL, 'Baru', NULL, 0, 0, NOW() - INTERVAL 45 HOUR),
('v2', 'i1', 'Dewi', 'Taman Bhineka', NULL, 'Baru', NULL, 0, 0, NOW() - INTERVAL 40 HOUR),
('v3', 'i1', 'Agus', 'Taman Mekar Asri', NULL, 'Baru', NULL, 0, 0, NOW() - INTERVAL 35 HOUR),
('v4', 'i1', 'Maya', 'Taman Sudirman Hijau', NULL, 'Baru', NULL, 0, 0, NOW() - INTERVAL 30 HOUR),
('v5', 'i1', NULL, 'Taman Bhineka', NULL, 'Baru', NULL, 0, 1, NOW() - INTERVAL 25 HOUR),
('v6', 'i1', NULL, 'Taman Mekar Asri', NULL, 'Baru', NULL, 0, 1, NOW() - INTERVAL 20 HOUR),
('v7', 'i1', 'Rizal', 'Taman Cahaya', NULL, 'Baru', NULL, 0, 0, NOW() - INTERVAL 15 HOUR),
('v8', 'i1', 'Tono', 'Taman Bhineka', NULL, 'Baru', NULL, 0, 0, NOW() - INTERVAL 10 HOUR),
('v9', 'i1', 'Putri', 'Taman Mekar Asri', NULL, 'Baru', NULL, 0, 0, NOW() - INTERVAL 6 HOUR),
('v10', 'i1', 'Yoga', 'Taman Sudirman Hijau', NULL, 'Baru', NULL, 0, 0, NOW() - INTERVAL 3 HOUR),
('v11', 'i1', 'Nia', 'Taman Mekar Asri', NULL, 'Baru', NULL, 0, 0, NOW() - INTERVAL 1 HOUR),

('f1', 'i2', 'Bu Ani', NULL, 'Jadwal posyandu sering bentrok dengan jam kerja, mohon ada sesi sore.', 'Baru', NULL, 0, 0, NOW() - INTERVAL 2 HOUR),
('f2', 'i2', 'Pak Dedi', NULL, 'Ruang tunggu kurang kursi untuk lansia.', 'Dibaca', NULL, 0, 0, NOW() - INTERVAL 20 HOUR),
('f3', 'i2', 'Mita', NULL, 'Petugas sangat ramah, terima kasih!', 'Selesai', 'Terima kasih atas apresiasinya, Bu Mita.', 1, 0, NOW() - INTERVAL 60 HOUR),
('f4', 'i2', 'Joko', NULL, 'Tolong tambah papan informasi jadwal imunisasi.', 'Diproses', 'Sedang kami siapkan minggu ini.', 1, 0, NOW() - INTERVAL 90 HOUR),

('a1', 'i3', NULL, NULL, 'Lampu jalan di gang mawar sudah seminggu mati.', 'Baru', NULL, 0, 1, NOW() - INTERVAL 4 HOUR),
('a2', 'i3', NULL, NULL, 'Iuran kebersihan sebaiknya dilaporkan terbuka tiap bulan.', 'Dibaca', NULL, 0, 1, NOW() - INTERVAL 30 HOUR),

('v20', 'i4', 'Wati', 'Ketua: Bu Ratna, Wakil: Pak Suryo, Sekretaris: Bu Ani, Bendahara: Bu Dewi', NULL, 'Baru', NULL, 0, 0, NOW() - INTERVAL 3 HOUR),
('v21', 'i4', NULL, 'Ketua: Pak Suryo, Wakil: Bu Ratna, Sekretaris: Siti, Bendahara: Bu Dewi', NULL, 'Baru', NULL, 0, 1, NOW() - INTERVAL 5 HOUR),
('v22', 'i4', 'Dwi', 'Ketua: Bu Ratna, Wakil: Pak Hasan, Sekretaris: Pak Joko, Bendahara: Pak Hendra', NULL, 'Baru', NULL, 0, 0, NOW() - INTERVAL 8 HOUR),

('fb10', 'i5', 'Pak Bambang', NULL, 'Perlu tambah tempat sampah di depan masjid.', 'Baru', NULL, 0, 0, NOW() - INTERVAL 6 HOUR);

-- Seed Response Identities (Data Identitas Terpisah)
INSERT INTO `response_identities` (`id`, `response_id`, `interaction_id`, `name`, `is_anonymous`, `created_at`) VALUES
('ri_v0', 'v0', 'i1', 'Budi', 0, NOW() - INTERVAL 50 HOUR),
('ri_v1', 'v1', 'i1', 'Sari', 0, NOW() - INTERVAL 45 HOUR),
('ri_v2', 'v2', 'i1', 'Dewi', 0, NOW() - INTERVAL 40 HOUR),
('ri_v3', 'v3', 'i1', 'Agus', 0, NOW() - INTERVAL 35 HOUR),
('ri_v4', 'v4', 'i1', 'Maya', 0, NOW() - INTERVAL 30 HOUR),
('ri_v5', 'v5', 'i1', 'Hendra', 1, NOW() - INTERVAL 25 HOUR),
('ri_v6', 'v6', 'i1', 'Lina', 1, NOW() - INTERVAL 20 HOUR),
('ri_v7', 'v7', 'i1', 'Rizal', 0, NOW() - INTERVAL 15 HOUR),
('ri_v8', 'v8', 'i1', 'Tono', 0, NOW() - INTERVAL 10 HOUR),
('ri_v9', 'v9', 'i1', 'Putri', 0, NOW() - INTERVAL 6 HOUR),
('ri_v10', 'v10', 'i1', 'Yoga', 0, NOW() - INTERVAL 3 HOUR),
('ri_v11', 'v11', 'i1', 'Nia', 0, NOW() - INTERVAL 1 HOUR),

('ri_f1', 'f1', 'i2', 'Bu Ani', 0, NOW() - INTERVAL 2 HOUR),
('ri_f2', 'f2', 'i2', 'Pak Dedi', 0, NOW() - INTERVAL 20 HOUR),
('ri_f3', 'f3', 'i2', 'Mita', 0, NOW() - INTERVAL 60 HOUR),
('ri_f4', 'f4', 'i2', 'Joko', 0, NOW() - INTERVAL 90 HOUR),

('ri_a1', 'a1', 'i3', NULL, 1, NOW() - INTERVAL 4 HOUR),
('ri_a2', 'a2', 'i3', NULL, 1, NOW() - INTERVAL 30 HOUR),

('ri_v20', 'v20', 'i4', 'Wati', 0, NOW() - INTERVAL 3 HOUR),
('ri_v21', 'v21', 'i4', 'Slamet', 1, NOW() - INTERVAL 5 HOUR),
('ri_v22', 'v22', 'i4', 'Dwi', 0, NOW() - INTERVAL 8 HOUR),

('ri_fb10', 'fb10', 'i5', 'Pak Bambang', 0, NOW() - INTERVAL 6 HOUR);

-- Seed Voting Answers for v20
INSERT INTO `voting_answers` (`id`, `response_id`, `question_id`, `role_key`, `choice`, `created_at`) VALUES
('va_v20_1', 'v20', 'vq_1', 'ketua', 'Bu Ratna', NOW() - INTERVAL 3 HOUR),
('va_v20_2', 'v20', 'vq_2', 'wakil', 'Pak Suryo', NOW() - INTERVAL 3 HOUR),
('va_v20_3', 'v20', 'vq_3', 'sekretaris', 'Bu Ani', NOW() - INTERVAL 3 HOUR),
('va_v20_4', 'v20', 'vq_4', 'bendahara', 'Bu Dewi', NOW() - INTERVAL 3 HOUR);
