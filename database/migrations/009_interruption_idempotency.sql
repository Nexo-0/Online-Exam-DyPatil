-- ============================================================
-- DY Patil Polytechnic, Ambi — Upgrade Migration 009
-- Examination Interruption Idempotency & Violation Tracking
-- Strictly additive & idempotent. Zero deletes, zero data resets.
-- ============================================================

SET NAMES utf8mb4;

ALTER TABLE `exam_interruptions`
  ADD COLUMN IF NOT EXISTS `client_event_id`     VARCHAR(64) NULL DEFAULT NULL AFTER `event_type`,
  ADD COLUMN IF NOT EXISTS `counts_as_violation` TINYINT(1)  NOT NULL DEFAULT 0 AFTER `client_event_id`;

CREATE UNIQUE INDEX IF NOT EXISTS `uniq_ei_attempt_event`
  ON `exam_interruptions` (`attempt_id`, `client_event_id`);

CREATE INDEX IF NOT EXISTS `idx_ei_attempt_viol_time`
  ON `exam_interruptions` (`attempt_id`, `counts_as_violation`, `created_at`);
