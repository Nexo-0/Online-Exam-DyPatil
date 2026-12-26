-- ============================================================
-- DY Patil Polytechnic, Ambi — Upgrade Migration 008
-- Pre-Production Active Question Bank Reset & Configurable Syllabus Scope
-- Strictly additive & idempotent. Zero deletes, zero truncates.
-- Preserves all 500 master_questions rows (deactivated to 'inactive'),
-- Quiz #6 locked 250-question snapshot, Quiz #2 legacy attempts,
-- all attempts, attempt_answers, answer_corrections, users & audit_logs.
-- ============================================================

SET NAMES utf8mb4;

-- 1) Add configurable syllabus-scope columns to subject_units
ALTER TABLE `subject_units`
  ADD COLUMN IF NOT EXISTS `syllabus_enabled`    TINYINT(1) NOT NULL DEFAULT 1 AFTER `is_active`,
  ADD COLUMN IF NOT EXISTS `allowed_topics_json` TEXT       NULL DEFAULT NULL  AFTER `syllabus_enabled`;

-- 2) Configure upcoming syllabus scope for Subject 316313:
--    Unit I   = complete (enabled, all topics allowed)
--    Unit II  = complete (enabled, all topics allowed)
--    Unit III = first half ONLY (enabled, configurable topic allow-list; editable in admin/subjects.php)
--    Unit IV  = excluded (disabled)
--    Unit V   = excluded (disabled)
UPDATE `subject_units` su
JOIN `subjects` s ON s.`id` = su.`subject_id`
SET su.`syllabus_enabled` = 1,
    su.`allowed_topics_json` = NULL
WHERE s.`course_code` = '316313'
  AND su.`unit_name` IN ('Unit I - Introduction of AI and ML', 'Unit II - Internet of Things');

UPDATE `subject_units` su
JOIN `subjects` s ON s.`id` = su.`subject_id`
SET su.`syllabus_enabled` = 1,
    su.`allowed_topics_json` = COALESCE(
      su.`allowed_topics_json`,
      '["3.1 Basics of Blockchain","3.2 Blockchain Architecture","3.3 Types of Blockchain"]'
    )
WHERE s.`course_code` = '316313'
  AND su.`unit_name` = 'Unit III - Blockchain Technology';

UPDATE `subject_units` su
JOIN `subjects` s ON s.`id` = su.`subject_id`
SET su.`syllabus_enabled` = 0
WHERE s.`course_code` = '316313'
  AND su.`unit_name` IN (
    'Unit IV - Immersive Technology and Sustainable Computing',
    'Unit V - Digital Forensics and Ethical Hacking'
  );

-- 3) Non-destructively retire all previously active master_questions (NEVER delete!)
--    All rows remain intact for historical foreign-key/snapshot reference.
UPDATE `master_questions`
SET `status` = 'inactive'
WHERE `status` = 'active';
