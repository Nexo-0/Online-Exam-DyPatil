-- ============================================================
-- DY Patil Polytechnic, Ambi — Upgrade Migration 010
-- 1. Reactivate Subject 316313 (accidentally toggled inactive).
-- 2. Add nullable `passing_marks` to `quizzes` for absolute passing marks.
--    Historical exams stay NULL so their original `passing_percent` rule is preserved.
-- Strictly additive & idempotent. Zero deletes, zero historical overwrites.
-- ============================================================

SET NAMES utf8mb4;

UPDATE `subjects`
SET `is_active` = 1
WHERE `course_code` = '316313' AND `is_active` = 0;

ALTER TABLE `quizzes`
  ADD COLUMN IF NOT EXISTS `passing_marks` DECIMAL(8,2) NULL DEFAULT NULL AFTER `passing_percent`;
