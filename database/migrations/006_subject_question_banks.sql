-- ============================================================
-- DY Patil Polytechnic, Ambi — Upgrade Migration 006
-- Canonical Subject-Wise Question Bank Isolation
-- Strictly additive & idempotent. Zero deletes, zero rewrites,
-- preserves all 500 questions, Quiz #6 snapshot, Quiz #2 legacy
-- attempts, all attempt_answers, and answer_corrections.
-- ============================================================

SET NAMES utf8mb4;

-- 1) Canonical subjects table
CREATE TABLE IF NOT EXISTS `subjects` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `course_code` VARCHAR(30)  NOT NULL,
  `name`        VARCHAR(150) NOT NULL,
  `department`  VARCHAR(100) DEFAULT 'Computer Engineering',
  `semester`    VARCHAR(30)  DEFAULT NULL,
  `scheme`      VARCHAR(30)  DEFAULT NULL,
  `is_active`   TINYINT(1)   NOT NULL DEFAULT 1,
  `created_by`  INT UNSIGNED DEFAULT NULL,
  `created_at`  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_subjects_code` (`course_code`),
  KEY `idx_subjects_active` (`is_active`),
  CONSTRAINT `fk_subjects_creator` FOREIGN KEY (`created_by`) REFERENCES `users`(`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2) Subject-specific unit configuration & official syllabus weightages
CREATE TABLE IF NOT EXISTS `subject_units` (
  `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `subject_id`      INT UNSIGNED NOT NULL,
  `unit_name`       VARCHAR(120) NOT NULL,
  `weightage_marks` DECIMAL(6,2) NOT NULL DEFAULT 1.00,
  `sort_order`      SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `is_active`       TINYINT(1)   NOT NULL DEFAULT 1,
  `created_at`      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`      TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_su_subject_unit` (`subject_id`, `unit_name`),
  KEY `idx_su_subject_order` (`subject_id`, `sort_order`),
  CONSTRAINT `fk_su_subject` FOREIGN KEY (`subject_id`) REFERENCES `subjects`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3) Add nullable subject_id columns (non-destructive)
ALTER TABLE `master_questions`
  ADD COLUMN IF NOT EXISTS `subject_id` INT UNSIGNED NULL AFTER `id`;

ALTER TABLE `quizzes`
  ADD COLUMN IF NOT EXISTS `subject_id` INT UNSIGNED NULL AFTER `id`;

ALTER TABLE `import_batches`
  ADD COLUMN IF NOT EXISTS `subject_id` INT UNSIGNED NULL AFTER `quiz_id`;

-- 4) Seed canonical subject 316313 (MSBTE K Scheme, Semester 6)
INSERT IGNORE INTO `subjects` (`course_code`, `name`, `department`, `semester`, `scheme`, `is_active`)
VALUES (
  '316313',
  'Emerging Trends in Computer Engineering and Information Technology',
  'Computer Engineering',
  'Semester 6',
  'K Scheme',
  1
);

-- 5) Seed official MSBTE 316313 unit weightages (14 / 16 / 12 / 12 / 16 = 70 marks)
INSERT IGNORE INTO `subject_units` (`subject_id`, `unit_name`, `weightage_marks`, `sort_order`)
SELECT s.`id`, u.`unit_name`, u.`weightage_marks`, u.`sort_order`
FROM `subjects` s
JOIN (
  SELECT 'Unit I - Introduction of AI and ML' AS `unit_name`, 14.00 AS `weightage_marks`, 1 AS `sort_order`
  UNION ALL SELECT 'Unit II - Internet of Things', 16.00, 2
  UNION ALL SELECT 'Unit III - Blockchain Technology', 12.00, 3
  UNION ALL SELECT 'Unit IV - Immersive Technology and Sustainable Computing', 12.00, 4
  UNION ALL SELECT 'Unit V - Digital Forensics and Ethical Hacking', 16.00, 5
) u
WHERE s.`course_code` = '316313';

-- 6) Backfill all 500 existing master_questions to subject 316313 (no duplication, no text rewrite)
UPDATE `master_questions` mq
JOIN `subjects` s ON s.`course_code` = '316313'
SET mq.`subject_id` = s.`id`
WHERE mq.`course_code` = '316313' AND mq.`subject_id` IS NULL;

-- 7) Associate Quiz #6 ONLY with subject 316313 (Quiz #2 intentionally stays NULL as legacy/unassigned)
UPDATE `quizzes` q
JOIN `subjects` s ON s.`course_code` = '316313'
SET q.`subject_id` = s.`id`, q.`course_code` = '316313'
WHERE q.`id` = 6 AND q.`subject_id` IS NULL;

-- 8) Indexes & Foreign Keys (strictly RESTRICT delete so subjects with questions/exams cannot vanish)
CREATE INDEX IF NOT EXISTS `idx_mq_subject_status` ON `master_questions` (`subject_id`, `status`);
CREATE UNIQUE INDEX IF NOT EXISTS `uniq_mq_subject_hash` ON `master_questions` (`subject_id`, `content_hash`);
CREATE INDEX IF NOT EXISTS `idx_quizzes_subject` ON `quizzes` (`subject_id`);

ALTER TABLE `master_questions`
  ADD CONSTRAINT `fk_mq_subject` FOREIGN KEY (`subject_id`) REFERENCES `subjects`(`id`) ON DELETE RESTRICT;

ALTER TABLE `quizzes`
  ADD CONSTRAINT `fk_quizzes_subject` FOREIGN KEY (`subject_id`) REFERENCES `subjects`(`id`) ON DELETE RESTRICT;
