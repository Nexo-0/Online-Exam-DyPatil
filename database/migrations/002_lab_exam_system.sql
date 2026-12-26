-- ============================================================
-- DY Patil Polytechnic, Ambi — Upgrade Migration 002
-- Course 316313 Laboratory Examination & Batch Scheduling
-- Additive & idempotent: preserves ALL existing tables and data.
-- ============================================================

SET NAMES utf8mb4;

-- 1) Users: ensure unique roll_no support & allow nullable email for roll-only accounts
ALTER TABLE `users`
  MODIFY COLUMN `email` VARCHAR(120) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `registration_source` ENUM('self','admin','csv','seed') NOT NULL DEFAULT 'self' AFTER `year_semester`,
  ADD COLUMN IF NOT EXISTS `must_change_password` TINYINT(1) NOT NULL DEFAULT 0 AFTER `registration_source`;

CREATE UNIQUE INDEX IF NOT EXISTS `uniq_users_roll_no` ON `users` (`roll_no`);

-- 2) Quizzes: keep duration configurable / undecided (NULL allowed), add published lock & course_code
ALTER TABLE `quizzes`
  MODIFY COLUMN `duration_minutes` INT UNSIGNED DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `course_code` VARCHAR(30) DEFAULT NULL AFTER `subject`,
  ADD COLUMN IF NOT EXISTS `is_locked_snapshot` TINYINT(1) NOT NULL DEFAULT 0 AFTER `is_published`,
  ADD COLUMN IF NOT EXISTS `expected_question_count` SMALLINT UNSIGNED NOT NULL DEFAULT 250 AFTER `is_locked_snapshot`,
  ADD COLUMN IF NOT EXISTS `shuffle_questions` TINYINT(1) NOT NULL DEFAULT 1 AFTER `expected_question_count`,
  ADD COLUMN IF NOT EXISTS `shuffle_options` TINYINT(1) NOT NULL DEFAULT 1 AFTER `shuffle_questions`;

-- 3) Attempts: server-authoritative deadline, batch linkage, persisted shuffle order
CREATE TABLE IF NOT EXISTS `exam_batches` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `quiz_id`     INT UNSIGNED NOT NULL,
  `name`        VARCHAR(80)  NOT NULL,
  `lab_name`    VARCHAR(80)  DEFAULT NULL,
  `capacity`    SMALLINT UNSIGNED DEFAULT NULL,
  `starts_at`   DATETIME     NOT NULL,
  `ends_at`     DATETIME     NOT NULL,
  `is_active`   TINYINT(1)   NOT NULL DEFAULT 1,
  `created_by`  INT UNSIGNED DEFAULT NULL,
  `created_at`  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_batches_quiz` (`quiz_id`),
  KEY `idx_batches_window` (`starts_at`, `ends_at`),
  CONSTRAINT `fk_batches_quiz` FOREIGN KEY (`quiz_id`) REFERENCES `quizzes`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_batches_creator` FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `batch_students` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `batch_id`    INT UNSIGNED NOT NULL,
  `user_id`     INT UNSIGNED NOT NULL,
  `assigned_by` INT UNSIGNED DEFAULT NULL,
  `assigned_at` TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_batch_student` (`batch_id`, `user_id`),
  KEY `idx_bs_user` (`user_id`),
  CONSTRAINT `fk_bs_batch` FOREIGN KEY (`batch_id`) REFERENCES `exam_batches`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_bs_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_bs_actor` FOREIGN KEY (`assigned_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `attempts`
  ADD COLUMN IF NOT EXISTS `batch_id` INT UNSIGNED DEFAULT NULL AFTER `quiz_id`,
  ADD COLUMN IF NOT EXISTS `deadline_at` DATETIME DEFAULT NULL AFTER `started_at`,
  ADD COLUMN IF NOT EXISTS `attempt_number` SMALLINT UNSIGNED NOT NULL DEFAULT 1 AFTER `resubmission_count`,
  ADD COLUMN IF NOT EXISTS `retake_request_id` INT UNSIGNED DEFAULT NULL AFTER `attempt_number`,
  ADD COLUMN IF NOT EXISTS `auto_submit_reason` VARCHAR(40) DEFAULT NULL AFTER `status`,
  ADD COLUMN IF NOT EXISTS `question_order_json` LONGTEXT DEFAULT NULL AFTER `exam_session_token`,
  ADD COLUMN IF NOT EXISTS `option_order_json` LONGTEXT DEFAULT NULL AFTER `question_order_json`;

CREATE INDEX IF NOT EXISTS `idx_attempts_user_quiz_status` ON `attempts` (`user_id`, `quiz_id`, `status`);
CREATE INDEX IF NOT EXISTS `idx_attempts_batch` ON `attempts` (`batch_id`);

-- 4) Master Question Bank (separate from published exam snapshots)
CREATE TABLE IF NOT EXISTS `master_questions` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `course_code`  VARCHAR(30)  NOT NULL DEFAULT '316313',
  `question`     TEXT         NOT NULL,
  `option_a`     VARCHAR(500) NOT NULL,
  `option_b`     VARCHAR(500) NOT NULL,
  `option_c`     VARCHAR(500) NOT NULL,
  `option_d`     VARCHAR(500) NOT NULL,
  `correct_answer` CHAR(1)    NOT NULL,
  `explanation`  TEXT         DEFAULT NULL,
  `subject`      VARCHAR(150) NOT NULL,
  `unit`         VARCHAR(100) NOT NULL,
  `topic`        VARCHAR(150) NOT NULL,
  `difficulty`   ENUM('easy','medium','hard') NOT NULL DEFAULT 'medium',
  `marks`        TINYINT UNSIGNED NOT NULL DEFAULT 1,
  `status`       ENUM('active','inactive') NOT NULL DEFAULT 'active',
  `content_hash` CHAR(64)     NOT NULL,
  `created_by`   INT UNSIGNED DEFAULT NULL,
  `updated_by`   INT UNSIGNED DEFAULT NULL,
  `created_at`   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_mq_hash` (`course_code`, `content_hash`),
  KEY `idx_mq_unit` (`course_code`, `unit`),
  KEY `idx_mq_diff` (`course_code`, `difficulty`),
  KEY `idx_mq_status` (`course_code`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Track provenance of exam questions linked from master bank (snapshot remains immutable in `questions`/`options`)
ALTER TABLE `questions`
  ADD COLUMN IF NOT EXISTS `master_question_id` INT UNSIGNED DEFAULT NULL AFTER `quiz_id`;

-- 5) Retake Requests (strictly separate from Super Admin answer correction)
CREATE TABLE IF NOT EXISTS `retake_requests` (
  `id`                INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`           INT UNSIGNED NOT NULL,
  `quiz_id`           INT UNSIGNED NOT NULL,
  `attempt_id`        INT UNSIGNED NOT NULL,
  `reason`            TEXT         NOT NULL,
  `status`            ENUM('pending','approved','rejected','used') NOT NULL DEFAULT 'pending',
  `decided_by`        INT UNSIGNED DEFAULT NULL,
  `decided_role`      VARCHAR(30)  DEFAULT NULL,
  `decision_note`     TEXT         DEFAULT NULL,
  `decided_at`        TIMESTAMP    NULL DEFAULT NULL,
  `overridden_by`     INT UNSIGNED DEFAULT NULL,
  `override_note`     TEXT         DEFAULT NULL,
  `overridden_at`     TIMESTAMP    NULL DEFAULT NULL,
  `new_attempt_id`    INT UNSIGNED DEFAULT NULL,
  `created_at`        TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_rr_user_quiz` (`user_id`, `quiz_id`),
  KEY `idx_rr_status` (`status`),
  CONSTRAINT `fk_rr_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_rr_quiz` FOREIGN KEY (`quiz_id`) REFERENCES `quizzes`(`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_rr_attempt` FOREIGN KEY (`attempt_id`) REFERENCES `attempts`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6) Registration Rate Limiting & Fixed Institutional Settings
CREATE TABLE IF NOT EXISTS `registration_attempts` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `ip_address` VARCHAR(45)  NOT NULL,
  `roll_no`    VARCHAR(40)  DEFAULT NULL,
  `succeeded`  TINYINT(1)   NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_reg_ip_time` (`ip_address`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Ensure attempt_answers has unique (attempt_id, question_id) for safe idempotent autosave upserts
-- (Dedup safe check skipped here; migrate.php handles safely)
ALTER TABLE `attempt_answers`
  ADD UNIQUE INDEX IF NOT EXISTS `uniq_aa_attempt_question` (`attempt_id`, `question_id`);

INSERT IGNORE INTO `system_settings` (`setting_key`, `setting_value`) VALUES
  ('institution_name', 'DY Patil Polytechnic, Ambi'),
  ('fixed_department', 'Computer Engineering'),
  ('fixed_academic_year', '2025-26'),
  ('fixed_course_code', '316313'),
  ('fixed_subject_name', 'Emerging Trends in Computer Engineering and Information Technology'),
  ('registration_open', '0'),
  ('registration_closes_at', ''),
  ('default_max_attempts', '1'),
  ('max_duration_minutes', '240'),
  ('min_duration_minutes', '10'),
  ('allow_student_retake_request', '1');
