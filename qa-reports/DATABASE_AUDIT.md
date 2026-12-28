# Database Audit — Local MariaDB (`online_exam_system`)

> **Status Update (2026-12-28):** Additive Migration `011_decimal_question_marks.sql` (`DECIMAL(6,2)` on `questions.marks` & `master_questions.marks`) + rollback script are implemented and verified on disposable DB `oes_qa_reg_tmp`. Local `online_exam_system` remains untouched pending owner approval — see [MIGRATION_AND_ROLLBACK_GUIDE.md](MIGRATION_AND_ROLLBACK_GUIDE.md).

**Server:** `10.11.20-MariaDB` &middot; **PHP:** `8.2.37` (all required extensions OK: `pdo`, `pdo_mysql`, `mbstring`, `json`, `openssl`, `fileinfo`, `curl`, `ctype`)  
**Backup Taken:** `C:\xampp\backups\online_exam_system_pre_qa_20261228_101526.sql` (`40,207` bytes)  
**Mode:** Strictly read-only on `online_exam_system`. Disposable tests ran in `oes_qa_audit_tmp` (dropped cleanly).

---

## 1. Schema & Migration Status (`online_exam_system`)

- **Base tables:** `23`
- **Foreign keys:** `34` (all matched the allow-list in `cli/reset-fresh-db.php`)
- **Applied migrations (`10`):** `001` through `010` all recorded in `schema_migrations` (`2026-12-27`).
- **Finding (`BUG-ENV-01`, Medium):** Local `schema_migrations` lacks the additive `checksum CHAR(64)` column expected by the newer `deployment` branch's `includes/sql_runner.php`. No existing data is affected; running `php database/migrations/migrate.php` when approved adds it cleanly.

---

## 2. Current Row Counts (`online_exam_system`)

| Table | Rows | Notes |
|---|---:|---|
| `users` | `1` | Super Admin (`mfa_enabled = 1`) |
| `subjects` | `1` | `316313` (`is_active = 1`) |
| `subject_units` | `5` | Official MSBTE `316313` units (`14/16/12/12/16 = 70`) |
| `master_questions` | `0` | Clean post-reset state |
| `quizzes` | `0` | Clean post-reset state |
| `questions` / `options` | `0` / `0` | Clean post-reset state |
| `attempts` / `attempt_answers` | `0` / `0` | Clean post-reset state |
| `answer_corrections` / `exam_interruptions` / `retake_requests` | `0` | Clean post-reset state |
| `audit_logs` | `2` | Intact |
| `login_attempts` | `1` | Intact |
| `system_settings` | `16` | Baseline institutional defaults |

*(No orphaned rows, duplicate snapshot IDs, or broken FK references exist.)*

---

## 3. Course `316313` Syllabus Configuration Audit

| # | Unit Name | Weight | `is_active` | `syllabus_enabled` | Allowed Topics |
|---|---|---:|:---:|:---:|---|
| 1 | `Unit I - Introduction of AI and ML` | `14.00` | `1` | `1` | ALL |
| 2 | `Unit II - Internet of Things` | `16.00` | `1` | `1` | ALL |
| 3 | `Unit III - Blockchain Technology` | `12.00` | `1` | `1` | `3.1 Basics of Blockchain`, `3.2 Blockchain Architecture`, `3.3 Types of Blockchain` |
| 4 | `Unit IV - Immersive Technology and Sustainable Computing` | `12.00` | `1` | `0` | Excluded |
| 5 | `Unit V - Digital Forensics and Ethical Hacking` | `16.00` | `1` | `0` | Excluded |

**Consistency check vs CSV files on disk:** All 5 unit names and all 3 Unit III first-half topic names match the CSVs verbatim (`exact_dups = 0`, `punct_norm_dups = 0` in both files).

---

## 4. Schema-Level Observations

1. **`questions.marks` is `TINYINT UNSIGNED`**, while `quizzes.marks_per_question` is `DECIMAL(6,2)` (`0.25` step). See **BUG-MB-03**.
2. **`master_questions` has TWO unique hash indexes:** `(course_code, content_hash)` and `(subject_id, content_hash)`. Both store SHA-256 of whitespace-collapsed lowercase question text — **no** punctuation normalization.
3. **`question_content_hash()` in `includes/functions.php`** hashes `"{$quizId}|{$norm}"` (used by `questions`), which differs from `normalize_question_hash()` in `admin/import-questions.php` (hashes `"{$norm}"` without quiz/subject prefix).
4. **No `UNIQUE` constraint prevents multiple concurrent `in_progress` attempts** for the same `(user_id, quiz_id)` — see **BUG-EXAM-02**.
5. **`php.ini` defaults:** `upload_max_filesize = 40M`, `post_max_size = 40M`, `max_input_vars = 1000` (sufficient for 250–500 checkboxes, though 1,000-question manual submits would hit `max_input_vars`), `display_errors = 1` (overridden to `0` by `config/config.php` when `APP_DEBUG = false`).
