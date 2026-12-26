-- ============================================================
-- DY Patil Polytechnic, Ambi — Upgrade Migration 001 (Additive)
-- Safe for existing databases: preserves ALL existing students,
-- quizzes, questions, options, attempts, and feedback.
--
-- Run via CLI: php database/migrations/migrate.php
-- Rollback:    database/migrations/001_dypatil_upgrade_down.sql
-- ============================================================

SET NAMES utf8mb4;

-- 1) Expand users table for RBAC, academic metadata, MFA & lockout
ALTER TABLE `users`
  MODIFY COLUMN `role` ENUM('student','teacher','admin','super_admin') NOT NULL DEFAULT 'student',
  ADD COLUMN IF NOT EXISTS `roll_no` VARCHAR(40) DEFAULT NULL AFTER `mobile`,
  ADD COLUMN IF NOT EXISTS `department` VARCHAR(100) DEFAULT NULL AFTER `roll_no`,
  ADD COLUMN IF NOT EXISTS `year_semester` VARCHAR(40) DEFAULT NULL AFTER `department`,
  ADD COLUMN IF NOT EXISTS `mfa_secret` VARCHAR(128) DEFAULT NULL AFTER `is_active`,
  ADD COLUMN IF NOT EXISTS `mfa_enabled` TINYINT(1) NOT NULL DEFAULT 0 AFTER `mfa_secret`,
  ADD COLUMN IF NOT EXISTS `mfa_recovery_codes` TEXT DEFAULT NULL AFTER `mfa_enabled`,
  ADD COLUMN IF NOT EXISTS `last_login_at` TIMESTAMP NULL DEFAULT NULL AFTER `mfa_recovery_codes`,
  ADD COLUMN IF NOT EXISTS `last_login_ip` VARCHAR(45) DEFAULT NULL AFTER `last_login_at`,
  ADD COLUMN IF NOT EXISTS `suspended_reason` VARCHAR(255) DEFAULT NULL AFTER `last_login_ip`,
  ADD COLUMN IF NOT EXISTS `suspended_at` TIMESTAMP NULL DEFAULT NULL AFTER `suspended_reason`;

-- 2) Expand quizzes table for integrity policy, scheduling & metadata
ALTER TABLE `quizzes`
  ADD COLUMN IF NOT EXISTS `subject` VARCHAR(100) DEFAULT NULL AFTER `tag`,
  ADD COLUMN IF NOT EXISTS `instructions` TEXT DEFAULT NULL AFTER `intro`,
  ADD COLUMN IF NOT EXISTS `max_tab_switches` TINYINT UNSIGNED NOT NULL DEFAULT 3 AFTER `passing_percent`,
  ADD COLUMN IF NOT EXISTS `integrity_policy` ENUM('log','warn','flag','auto_submit') NOT NULL DEFAULT 'warn' AFTER `max_tab_switches`,
  ADD COLUMN IF NOT EXISTS `require_fullscreen` TINYINT(1) NOT NULL DEFAULT 0 AFTER `integrity_policy`,
  ADD COLUMN IF NOT EXISTS `max_attempts` SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER `require_fullscreen`,
  ADD COLUMN IF NOT EXISTS `shuffle_questions` TINYINT(1) NOT NULL DEFAULT 0 AFTER `max_attempts`,
  ADD COLUMN IF NOT EXISTS `shuffle_options` TINYINT(1) NOT NULL DEFAULT 0 AFTER `shuffle_questions`,
  ADD COLUMN IF NOT EXISTS `show_answers_after` TINYINT(1) NOT NULL DEFAULT 1 AFTER `shuffle_options`,
  ADD COLUMN IF NOT EXISTS `starts_at` TIMESTAMP NULL DEFAULT NULL AFTER `is_published`,
  ADD COLUMN IF NOT EXISTS `ends_at` TIMESTAMP NULL DEFAULT NULL AFTER `starts_at`;

-- 3) Expand questions table for full 250-MCQ bank structure & deduplication
ALTER TABLE `questions`
  ADD COLUMN IF NOT EXISTS `explanation` TEXT DEFAULT NULL AFTER `text`,
  ADD COLUMN IF NOT EXISTS `subject` VARCHAR(100) DEFAULT NULL AFTER `explanation`,
  ADD COLUMN IF NOT EXISTS `unit` VARCHAR(80) DEFAULT NULL AFTER `subject`,
  ADD COLUMN IF NOT EXISTS `topic` VARCHAR(100) DEFAULT NULL AFTER `unit`,
  ADD COLUMN IF NOT EXISTS `difficulty` ENUM('easy','medium','hard') NOT NULL DEFAULT 'medium' AFTER `topic`,
  ADD COLUMN IF NOT EXISTS `is_active` TINYINT(1) NOT NULL DEFAULT 1 AFTER `marks`,
  ADD COLUMN IF NOT EXISTS `version` INT UNSIGNED NOT NULL DEFAULT 1 AFTER `is_active`,
  ADD COLUMN IF NOT EXISTS `content_hash` CHAR(64) DEFAULT NULL AFTER `version`,
  ADD COLUMN IF NOT EXISTS `updated_by` INT UNSIGNED DEFAULT NULL AFTER `position`,
  ADD COLUMN IF NOT EXISTS `updated_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER `created_at`;

CREATE INDEX IF NOT EXISTS `idx_questions_active` ON `questions` (`quiz_id`, `is_active`);
CREATE INDEX IF NOT EXISTS `idx_questions_hash` ON `questions` (`content_hash`);
CREATE INDEX IF NOT EXISTS `idx_questions_subject` ON `questions` (`subject`);

-- 4) Expand attempts table for integrity monitoring, corrections & autosave
ALTER TABLE `attempts`
  ADD COLUMN IF NOT EXISTS `status` ENUM('in_progress','submitted','auto_submitted','flagged') NOT NULL DEFAULT 'submitted' AFTER `time_taken_sec`,
  ADD COLUMN IF NOT EXISTS `resubmission_count` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `status`,
  ADD COLUMN IF NOT EXISTS `interruption_count` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `resubmission_count`,
  ADD COLUMN IF NOT EXISTS `is_flagged` TINYINT(1) NOT NULL DEFAULT 0 AFTER `interruption_count`,
  ADD COLUMN IF NOT EXISTS `has_admin_correction` TINYINT(1) NOT NULL DEFAULT 0 AFTER `is_flagged`,
  ADD COLUMN IF NOT EXISTS `integrity_hash` CHAR(64) DEFAULT NULL AFTER `has_admin_correction`,
  ADD COLUMN IF NOT EXISTS `exam_session_token` VARCHAR(64) DEFAULT NULL AFTER `integrity_hash`,
  ADD COLUMN IF NOT EXISTS `last_saved_at` TIMESTAMP NULL DEFAULT NULL AFTER `started_at`;

-- 5) Expand attempt_answers table to preserve original student response
ALTER TABLE `attempt_answers`
  ADD COLUMN IF NOT EXISTS `original_option_id` INT UNSIGNED DEFAULT NULL AFTER `selected_option_id`,
  ADD COLUMN IF NOT EXISTS `original_is_correct` TINYINT(1) DEFAULT NULL AFTER `is_correct`,
  ADD COLUMN IF NOT EXISTS `is_corrected` TINYINT(1) NOT NULL DEFAULT 0 AFTER `original_is_correct`,
  ADD COLUMN IF NOT EXISTS `corrected_at` TIMESTAMP NULL DEFAULT NULL AFTER `is_corrected`,
  ADD COLUMN IF NOT EXISTS `corrected_by` INT UNSIGNED DEFAULT NULL AFTER `corrected_at`,
  ADD COLUMN IF NOT EXISTS `saved_at` TIMESTAMP NULL DEFAULT NULL AFTER `corrected_by`;

-- Backfill original_option_id / original_is_correct for historical rows without overwriting
UPDATE `attempt_answers`
SET `original_option_id` = `selected_option_id`,
    `original_is_correct` = `is_correct`
WHERE `original_is_correct` IS NULL;

-- 6) Privileged post-submission answer correction audit trail (append-only)
CREATE TABLE IF NOT EXISTS `answer_corrections` (
  `id`                   INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `attempt_id`           INT UNSIGNED NOT NULL,
  `attempt_answer_id`    INT UNSIGNED NOT NULL,
  `question_id`          INT UNSIGNED NOT NULL,
  `previous_option_id`   INT UNSIGNED DEFAULT NULL,
  `corrected_option_id`  INT UNSIGNED DEFAULT NULL,
  `previous_is_correct`  TINYINT(1) NOT NULL DEFAULT 0,
  `corrected_is_correct` TINYINT(1) NOT NULL DEFAULT 0,
  `previous_score`       INT UNSIGNED NOT NULL DEFAULT 0,
  `new_score`            INT UNSIGNED NOT NULL DEFAULT 0,
  `reason`               TEXT NOT NULL,
  `corrected_by`         INT UNSIGNED NOT NULL,
  `ip_address`           VARCHAR(45) DEFAULT NULL,
  `hmac_signature`       CHAR(64) NOT NULL,
  `created_at`           TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_ac_attempt` (`attempt_id`),
  KEY `idx_ac_question` (`question_id`),
  KEY `idx_ac_actor` (`corrected_by`),
  CONSTRAINT `fk_ac_attempt` FOREIGN KEY (`attempt_id`) REFERENCES `attempts`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ac_question` FOREIGN KEY (`question_id`) REFERENCES `questions`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ac_actor` FOREIGN KEY (`corrected_by`) REFERENCES `users`(`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7) Examination interruption logs
CREATE TABLE IF NOT EXISTS `exam_interruptions` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `attempt_id`  INT UNSIGNED DEFAULT NULL,
  `user_id`     INT UNSIGNED NOT NULL,
  `quiz_id`     INT UNSIGNED NOT NULL,
  `event_type`  ENUM('tab_switch','window_blur','fullscreen_exit','visibility_hidden','session_terminated','session_resumed','copy_attempt') NOT NULL,
  `details`     VARCHAR(255) DEFAULT NULL,
  `client_time` VARCHAR(40) DEFAULT NULL,
  `ip_address`  VARCHAR(45) DEFAULT NULL,
  `created_at`  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_ei_attempt` (`attempt_id`),
  KEY `idx_ei_user_quiz` (`user_id`, `quiz_id`),
  KEY `idx_ei_created` (`created_at`),
  CONSTRAINT `fk_ei_attempt` FOREIGN KEY (`attempt_id`) REFERENCES `attempts`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ei_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ei_quiz` FOREIGN KEY (`quiz_id`) REFERENCES `quizzes`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8) System-wide immutable audit logs
CREATE TABLE IF NOT EXISTS `audit_logs` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `actor_id`    INT UNSIGNED DEFAULT NULL,
  `actor_role`  VARCHAR(30) NOT NULL DEFAULT 'system',
  `action`      VARCHAR(100) NOT NULL,
  `entity_type` VARCHAR(60) NOT NULL,
  `entity_id`   INT UNSIGNED DEFAULT NULL,
  `before_json` LONGTEXT DEFAULT NULL,
  `after_json`  LONGTEXT DEFAULT NULL,
  `reason`      TEXT DEFAULT NULL,
  `ip_address`  VARCHAR(45) DEFAULT NULL,
  `user_agent`  VARCHAR(255) DEFAULT NULL,
  `created_at`  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_al_actor` (`actor_id`),
  KEY `idx_al_action` (`action`),
  KEY `idx_al_entity` (`entity_type`, `entity_id`),
  KEY `idx_al_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 9) Login attempts (rate limiting & security monitoring)
CREATE TABLE IF NOT EXISTS `login_attempts` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `email`      VARCHAR(120) NOT NULL,
  `ip_address` VARCHAR(45) NOT NULL,
  `portal`     VARCHAR(20) NOT NULL DEFAULT 'student',
  `succeeded`  TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_la_lookup` (`portal`, `email`, `ip_address`, `created_at`),
  KEY `idx_la_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 10) CSV Import batch history
CREATE TABLE IF NOT EXISTS `import_batches` (
  `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `quiz_id`         INT UNSIGNED NOT NULL,
  `uploaded_by`     INT UNSIGNED DEFAULT NULL,
  `filename`        VARCHAR(255) NOT NULL,
  `total_rows`      INT UNSIGNED NOT NULL DEFAULT 0,
  `valid_rows`      INT UNSIGNED NOT NULL DEFAULT 0,
  `inserted_rows`   INT UNSIGNED NOT NULL DEFAULT 0,
  `duplicate_rows`  INT UNSIGNED NOT NULL DEFAULT 0,
  `failed_rows`     INT UNSIGNED NOT NULL DEFAULT 0,
  `status`          ENUM('previewed','committed','rolled_back','failed') NOT NULL DEFAULT 'committed',
  `error_summary`   LONGTEXT DEFAULT NULL,
  `created_at`      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_ib_quiz` (`quiz_id`),
  CONSTRAINT `fk_ib_quiz` FOREIGN KEY (`quiz_id`) REFERENCES `quizzes`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ib_user` FOREIGN KEY (`uploaded_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 11) Question version history
CREATE TABLE IF NOT EXISTS `question_versions` (
  `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `question_id`   INT UNSIGNED NOT NULL,
  `version`       INT UNSIGNED NOT NULL,
  `snapshot_json` LONGTEXT NOT NULL,
  `change_note`   VARCHAR(255) DEFAULT NULL,
  `changed_by`    INT UNSIGNED DEFAULT NULL,
  `created_at`    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_qv_question` (`question_id`),
  CONSTRAINT `fk_qv_question` FOREIGN KEY (`question_id`) REFERENCES `questions`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_qv_user` FOREIGN KEY (`changed_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 12) Quiz configuration change history
CREATE TABLE IF NOT EXISTS `quiz_config_history` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `quiz_id`     INT UNSIGNED NOT NULL,
  `field_name`  VARCHAR(60) NOT NULL,
  `old_value`   VARCHAR(255) DEFAULT NULL,
  `new_value`   VARCHAR(255) DEFAULT NULL,
  `reason`      VARCHAR(255) DEFAULT NULL,
  `changed_by`  INT UNSIGNED DEFAULT NULL,
  `created_at`  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_qch_quiz` (`quiz_id`),
  CONSTRAINT `fk_qch_quiz` FOREIGN KEY (`quiz_id`) REFERENCES `quizzes`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_qch_user` FOREIGN KEY (`changed_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 13) Global system settings
CREATE TABLE IF NOT EXISTS `system_settings` (
  `setting_key`   VARCHAR(80) NOT NULL,
  `setting_value` TEXT NOT NULL,
  `updated_by`    INT UNSIGNED DEFAULT NULL,
  `updated_at`    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`setting_key`),
  CONSTRAINT `fk_ss_user` FOREIGN KEY (`updated_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `system_settings` (`setting_key`, `setting_value`) VALUES
  ('institution_name', 'DY Patil Polytechnic, Ambi'),
  ('default_passing_percent', '50'),
  ('default_max_tab_switches', '3'),
  ('default_integrity_policy', 'warn'),
  ('require_superadmin_mfa', '1'),
  ('expected_bulk_bank_size', '250');
