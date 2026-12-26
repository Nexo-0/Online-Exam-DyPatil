-- ============================================================
-- DY Patil Polytechnic, Ambi — Upgrade Migration 003
-- Snapshot Provenance Links & Safe Exam Versioning
-- Strictly additive & idempotent. Zero deletes or truncates.
-- ============================================================

SET NAMES utf8mb4;

-- 1) Add index on questions.master_question_id for fast cross-exam usage checks
CREATE INDEX IF NOT EXISTS `idx_questions_mq` ON `questions` (`master_question_id`);

-- 2) Backfill master_question_id for imported questions matching master_questions text exactly
UPDATE `questions` q
JOIN `master_questions` m
  ON LOWER(TRIM(q.`text`)) = LOWER(TRIM(m.`question`))
SET q.`master_question_id` = m.`id`
WHERE q.`master_question_id` IS NULL;

-- 3) Accurately mark already-published exams that have recorded attempts as snapshot-locked
UPDATE `quizzes` q
SET q.`is_locked_snapshot` = 1
WHERE q.`is_published` = 1
  AND q.`is_locked_snapshot` = 0
  AND EXISTS (SELECT 1 FROM `attempts` a WHERE a.`quiz_id` = q.`id`);

-- 4) Align expected_question_count for small legacy quizzes that already have attempts (e.g. 3-Q demo)
UPDATE `quizzes` q
SET q.`expected_question_count` = (SELECT COUNT(*) FROM `questions` qs WHERE qs.`quiz_id` = q.`id` AND qs.`is_active` = 1)
WHERE q.`is_locked_snapshot` = 1
  AND (SELECT COUNT(*) FROM `questions` qs WHERE qs.`quiz_id` = q.`id` AND qs.`is_active` = 1) > 0
  AND (SELECT COUNT(*) FROM `questions` qs WHERE qs.`quiz_id` = q.`id` AND qs.`is_active` = 1) <> q.`expected_question_count`;
