-- ============================================================
-- DY Patil Polytechnic, Ambi — Upgrade Migration 012
-- Remove Unreferenced Automatically Seeded Subject 316313
--
-- Fresh installations apply Migrations 001..012 in order; this removes the
-- predefined Subject 316313 and its 5 syllabus units ONLY when completely
-- unreferenced (zero master_questions, zero quizzes, zero import_batches)
-- and not created manually by an administrator (`created_by IS NULL`).
--
-- Already-installed databases with ANY dependent questions, exams, or import
-- history are left completely untouched. Historical migrations 006, 008, and
-- 010 remain immutable so migration history and checksums stay valid.
-- ============================================================

SET NAMES utf8mb4;

DELETE su
FROM `subject_units` su
JOIN `subjects` s ON s.`id` = su.`subject_id`
WHERE s.`course_code` = '316313'
  AND s.`created_by` IS NULL
  AND NOT EXISTS (SELECT 1 FROM `master_questions` mq WHERE mq.`subject_id` = s.`id`)
  AND NOT EXISTS (SELECT 1 FROM `quizzes` q WHERE q.`subject_id` = s.`id`)
  AND NOT EXISTS (SELECT 1 FROM `import_batches` ib WHERE ib.`subject_id` = s.`id`);

DELETE s
FROM `subjects` s
WHERE s.`course_code` = '316313'
  AND s.`created_by` IS NULL
  AND NOT EXISTS (SELECT 1 FROM `master_questions` mq WHERE mq.`subject_id` = s.`id`)
  AND NOT EXISTS (SELECT 1 FROM `quizzes` q WHERE q.`subject_id` = s.`id`)
  AND NOT EXISTS (SELECT 1 FROM `import_batches` ib WHERE ib.`subject_id` = s.`id`);
