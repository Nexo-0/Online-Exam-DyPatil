-- ============================================================
-- DY Patil Polytechnic, Ambi — Upgrade Migration 011
-- Fractional Marks Support on `questions` & `master_questions`
-- Additive & idempotent. Preserves all existing IDs, values & snapshots.
-- Rollback: database/migrations/011_decimal_question_marks_down.sql
-- ============================================================

SET NAMES utf8mb4;

ALTER TABLE `questions`
  MODIFY COLUMN `marks` DECIMAL(6,2) NOT NULL DEFAULT 1.00;

ALTER TABLE `master_questions`
  MODIFY COLUMN `marks` DECIMAL(6,2) NOT NULL DEFAULT 1.00;
