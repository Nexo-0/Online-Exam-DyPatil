-- ============================================================
-- DY Patil Polytechnic, Ambi — Upgrade Migration 004
-- Official vs ADMIN_TEST Separation (Additive & Idempotent)
-- Preserves ALL genuine student attempts and timestamps untouched.
-- ============================================================

SET NAMES utf8mb4;

ALTER TABLE `users`
  ADD COLUMN IF NOT EXISTS `is_test_account` TINYINT(1) NOT NULL DEFAULT 0 AFTER `is_active`;

ALTER TABLE `attempts`
  ADD COLUMN IF NOT EXISTS `attempt_type` ENUM('OFFICIAL','ADMIN_TEST') NOT NULL DEFAULT 'OFFICIAL' AFTER `status`,
  ADD COLUMN IF NOT EXISTS `is_admin_test` TINYINT(1) NOT NULL DEFAULT 0 AFTER `attempt_type`;

CREATE INDEX IF NOT EXISTS `idx_attempts_type_status` ON `attempts` (`attempt_type`, `status`);
