-- ============================================================
-- Rollback for Migration 001 (use with caution — drops new audit tables)
-- Preserves original core tables & student/exam records.
-- ============================================================
SET FOREIGN_KEY_CHECKS = 0;

DROP TABLE IF EXISTS `answer_corrections`;
DROP TABLE IF EXISTS `exam_interruptions`;
DROP TABLE IF EXISTS `audit_logs`;
DROP TABLE IF EXISTS `login_attempts`;
DROP TABLE IF EXISTS `import_batches`;
DROP TABLE IF EXISTS `question_versions`;
DROP TABLE IF EXISTS `quiz_config_history`;
DROP TABLE IF EXISTS `system_settings`;

SET FOREIGN_KEY_CHECKS = 1;
