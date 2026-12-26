-- ============================================================
-- DY Patil Polytechnic, Ambi — Upgrade Migration 005
-- Dynamic Exam Config, Negative Marking, Optional Correction Reason,
-- Enhanced Interruption Events & Safe Archiving of Legacy Demo Exam
-- Strictly additive & idempotent. Zero deletes or truncates.
-- ============================================================

SET NAMES utf8mb4;

-- 1) Dynamic examination configuration fields
ALTER TABLE `quizzes`
  ADD COLUMN IF NOT EXISTS `marks_per_question` DECIMAL(6,2) NOT NULL DEFAULT 1.00 AFTER `expected_question_count`,
  ADD COLUMN IF NOT EXISTS `negative_marking_enabled` TINYINT(1) NOT NULL DEFAULT 0 AFTER `marks_per_question`,
  ADD COLUMN IF NOT EXISTS `negative_marking_value` DECIMAL(6,2) NOT NULL DEFAULT 0.00 AFTER `negative_marking_enabled`,
  ADD COLUMN IF NOT EXISTS `selection_method` ENUM('manual','balanced_auto') NOT NULL DEFAULT 'manual' AFTER `negative_marking_value`;

-- 2) Support fractional marks / negative marking cleanly
ALTER TABLE `attempts`
  MODIFY COLUMN `score` DECIMAL(8,2) NOT NULL DEFAULT 0.00,
  MODIFY COLUMN `total_marks` DECIMAL(8,2) NOT NULL DEFAULT 0.00;

ALTER TABLE `answer_corrections`
  MODIFY COLUMN `previous_score` DECIMAL(8,2) NOT NULL DEFAULT 0.00,
  MODIFY COLUMN `new_score` DECIMAL(8,2) NOT NULL DEFAULT 0.00,
  MODIFY COLUMN `reason` TEXT NULL DEFAULT NULL;

-- 3) Expand exam_interruptions event types for full monitoring
ALTER TABLE `exam_interruptions`
  MODIFY COLUMN `event_type` ENUM(
    'tab_switch','window_blur','window_focus','fullscreen_exit',
    'visibility_hidden','session_terminated','session_resumed',
    'page_reload','network_offline','network_online','copy_attempt'
  ) NOT NULL;

-- 4) Archive legacy seed demo quiz #2 safely (preserves attempts #1, #34 and answer_corrections #1!)
-- Only #6 (Mcq Exam) remains the single active published development examination.
UPDATE `quizzes`
SET `is_published` = 0
WHERE `id` = 2 AND `title` = 'JavaScript Essentials';
