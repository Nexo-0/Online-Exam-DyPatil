-- ============================================================
-- Rollback for Migration 011 (Only safe if no fractional marks exist!)
-- Review SELECT id, marks FROM questions WHERE marks <> FLOOR(marks)
-- and master_questions before running manually.
-- ============================================================

SET NAMES utf8mb4;

ALTER TABLE `questions`
  MODIFY COLUMN `marks` TINYINT UNSIGNED NOT NULL DEFAULT 1;

ALTER TABLE `master_questions`
  MODIFY COLUMN `marks` TINYINT UNSIGNED NOT NULL DEFAULT 1;
