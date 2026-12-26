-- ============================================================
-- DY Patil Polytechnic, Ambi — Upgrade Migration 007
-- Part 3: Examination Administration Cleanup
-- Strictly additive & idempotent. Zero deletes, zero rewrites,
-- preserves all 500 master_questions, Quiz #6 snapshot, historical
-- attempts, answers, and answer_corrections.
-- ============================================================

SET NAMES utf8mb4;

-- 1) Item A: Assign Quiz #13 (unit test 1, 0 Qs, 0 attempts) to subject 316313
UPDATE `quizzes` q
JOIN `subjects` s ON s.`course_code` = '316313'
SET q.`subject_id` = s.`id`
WHERE q.`id` = 13 AND q.`course_code` = '316313' AND q.`subject_id` IS NULL;

-- 2) Items E & F: Soft-delete & roll-no / email release columns on users
ALTER TABLE `users`
  ADD COLUMN IF NOT EXISTS `deleted_at`       TIMESTAMP    NULL DEFAULT NULL AFTER `suspended_at`,
  ADD COLUMN IF NOT EXISTS `deleted_by`       INT UNSIGNED NULL DEFAULT NULL AFTER `deleted_at`,
  ADD COLUMN IF NOT EXISTS `original_roll_no` VARCHAR(40)  NULL DEFAULT NULL AFTER `deleted_by`,
  ADD COLUMN IF NOT EXISTS `original_email`   VARCHAR(120) NULL DEFAULT NULL AFTER `original_roll_no`;

CREATE INDEX IF NOT EXISTS `idx_users_deleted_at` ON `users` (`deleted_at`);

-- 3) Items D & G: Per-exam policy flags & archival columns on quizzes
ALTER TABLE `quizzes`
  ADD COLUMN IF NOT EXISTS `allow_retake_requests` TINYINT(1)   NOT NULL DEFAULT 1    AFTER `max_attempts`,
  ADD COLUMN IF NOT EXISTS `policy_locked`         TINYINT(1)   NOT NULL DEFAULT 0    AFTER `is_locked_snapshot`,
  ADD COLUMN IF NOT EXISTS `is_archived`           TINYINT(1)   NOT NULL DEFAULT 0    AFTER `is_published`,
  ADD COLUMN IF NOT EXISTS `archived_at`           TIMESTAMP    NULL DEFAULT NULL     AFTER `is_archived`,
  ADD COLUMN IF NOT EXISTS `archived_by`           INT UNSIGNED NULL DEFAULT NULL     AFTER `archived_at`;

CREATE INDEX IF NOT EXISTS `idx_quizzes_archived` ON `quizzes` (`is_archived`, `is_published`);

-- Mark currently published exams (e.g., Quiz #6) as policy-locked (immutable to Teacher Admin)
UPDATE `quizzes`
SET `policy_locked` = 1
WHERE `is_published` = 1 AND `policy_locked` = 0;

-- 4) Ensure Super Admin MFA pending/rotation tracking stays cleanly server-side (optional timestamp)
ALTER TABLE `users`
  ADD COLUMN IF NOT EXISTS `mfa_enabled_at` TIMESTAMP NULL DEFAULT NULL AFTER `mfa_enabled`,
  ADD COLUMN IF NOT EXISTS `mfa_reset_at`   TIMESTAMP NULL DEFAULT NULL AFTER `mfa_enabled_at`;
