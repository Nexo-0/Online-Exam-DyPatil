# Fix Implementation Report — Branch `fix/question-bank-qa`

**Date:** 2026-12-28  
**Branch:** `fix/question-bank-qa` (branched from `deployment` `cbf511a`)  
**Mode:** Strictly local remediation. **Zero pushes, merges, tags, deploys, or AWS actions.**  
**Local DB Backup Preserved:** `C:\xampp\backups\online_exam_system_pre_qa_20261228_101526.sql` (`40,207` bytes). Local `online_exam_system` was **not** modified.

---

## Summary of Fixes Implemented

| Bug ID | Severity | Status | Files Changed | What Was Fixed |
|---|---|---|---|---|
| **BUG-MB-01** | Critical | **FIXED & BROWSER-VERIFIED** | `admin/master-bank.php` | Wrapped inline script in `DOMContentLoaded`, called `updateCount()` immediately before modal wiring, and changed preview modal to lazy `window.bootstrap.Modal.getOrCreateInstance(pmEl)` inside the click handler. |
| **BUG-UI-02** | High | **FIXED & BROWSER-VERIFIED** | `admin/users.php`, `superadmin/teachers.php` | Wrapped edit modal scripts in `DOMContentLoaded` and switched to lazy `window.bootstrap.Modal.getOrCreateInstance(modalEl)`. Verified in headless Edge with real Super Admin login + TOTP MFA (`18 PASS, 0 FAIL`, `0` JS exceptions, DB update + audit log persisted, unauth/student/teacher GET & POST denied with `HTTP 403`). |
| **BUG-CSV-01** | High | **FIXED & TESTED** | `admin/import-questions.php` | Replace mode now classifies matching active questions into `keep_active` (retained in-place with original ID/content/key), shows all 5 distinct counts (`New to Insert`, `Keep Active`, `Retired (Reactivate)`, `Will Retire (Absent)`, `Rejected`), and retires **only** active questions absent from the uploaded CSV inside a single transaction. |
| **BUG-MB-03** | High | **FIXED & TESTED** | `database/migrations/011_decimal_question_marks.sql`, `011_decimal_question_marks_down.sql`, `database/migrations/migrate.php`, `install.php`, `includes/sql_runner.php`, `admin/master-bank.php`, `admin/questions.php`, `take-exam.php` | Added additive Migration `011` (`DECIMAL(6,2)` on `questions.marks` and `master_questions.marks`); removed `(int) round()` truncation on snapshot commit and display. |
| **BUG-QUIZ-01** | High | **FIXED & TESTED** | `admin/quizzes.php` | Included `passing_marks` in `new_version` clone `INSERT` so copied exams never revert to `NULL` legacy `%`. |
| **BUG-CSV-02** | Medium | **FIXED & TESTED** | `admin/import-questions.php` | Added `csv_subject_matches()` validating non-empty CSV `subject` values against selected canonical subject (`course_code` / `name`). Mismatches are rejected explicitly. |
| **BUG-CSV-03** | Medium | **FIXED & TESTED** | `admin/import-questions.php` | Rejected invalid `difficulty`, `marks` (must be `0.25–100`), `status` (`active`/`inactive`), and brand-new rows marked `inactive`. Added `strip_utf8_bom()` on data cells and punctuation/smart-quote near-duplicate **review warnings** (never silently dropped). |
| **BUG-SUB-01** | Medium | **FIXED & TESTED** | `admin/subjects.php` | Added `edit_subject` POST handler + **Edit Subject** modal; switched `allowed_topics` split strictly to newlines (`/\r\n|\r|\n/`) preserving commas inside topic names; added direct **Create Exam** button (`?action=new&subject=<id>`). |
| **BUG-SUB-02** | Medium | **FIXED & TESTED** | `includes/security.php` | Added case-insensitive fallback for unit names in `is_question_syllabus_eligible()`, consistent with topic matching. |
| **BUG-Q-01** | Medium | **FIXED & TESTED** | `admin/questions.php`, `admin/import-questions.php` | Importer now resolves `?quiz=<id>` to its `subject_id`; `admin/questions.php` routes to `?subject=<id>`, enforces `attempts > 0` in `$quizImmutable`, displays absolute `passing_marks` (or legacy `%`), labels locked exams **Read-Only Snapshot**, and hides mutation buttons when locked. |
| **BUG-EXAM-01** | Medium | **FIXED & TESTED** | `take-exam.php` | Uses `quizzes.marks_per_question` (`format_score()`) consistently for displayed question marks and initial attempt `total_marks`. |
| **BUG-EXAM-02** | Medium | **FIXED & CONCURRENCY-VERIFIED** | `take-exam.php` | Wrapped new-attempt creation in a transaction locking `users.id` (`FOR UPDATE`) and re-checking `in_progress` attempts inside the lock. Verified with `5` simultaneous `POST /take-exam.php` requests across `5` separate `php -S` workers and `5` distinct sessions (`13 PASS, 0 FAIL`, single `attempt_id=1`, `1` `attempts` row, `1` `exam_started` audit log, `0` orphans). |
| **BUG-SEC-01** | Medium | **FIXED & TESTED** | `includes/auth.php` | `require_teacher()` now returns real `HTTP 403` (JSON or HTML) instead of `302` redirect for unauthorized roles, logs `unauthorized_teacher_access`, and verifies `SUPERADMIN_EMAIL` pin + `super_admin_mfa_ok` when `mfa_enabled = 1`. |
| **BUG-SEC-02** | Low | **FIXED & TESTED** | `config/config.php`, `includes/auth.php` | Added `validate_http_host()` + optional `APP_ALLOWED_HOSTS` (`OES_ALLOWED_HOSTS`) allow-list in `base_url()`. |
| **BUG-MB-04** | Low | **FIXED & BROWSER-VERIFIED** | `admin/master-bank.php` | Added `sessionStorage` persistence for manual checkbox selections keyed by `quizId`, cleared automatically on `auto_select`, `random_select`, `clear_draft_selection`, and snapshot lock; added flash message on `clear_draft_selection`. |
| **BUG-QUIZ-02** | Low | **FIXED & TESTED** | `admin/quizzes.php` | Examinations list `qcount` subquery filters `AND is_active = 1`. |
| **BUG-FRAC-01** | Medium | **FIXED & BROWSER-VERIFIED** | `exam-instructions.php`, `export.php`, `history.php`, `leaderboard.php`, `admin/questions.php`, `admin/retakes.php`, `superadmin/retakes.php`, `superadmin/test-lab.php` | Replaced remaining `(int)` casts on marks/scores/total marks with `format_score()`; honored `marks_per_question` on `exam-instructions.php` and `superadmin/test-lab.php` (fixing integer truncation in Test Lab total calculation); updated `admin/questions.php` marks input to accept decimal `step="0.25"` (`0.25–100`). Verified `exam-instructions.php` renders exact `4.5` in headless Edge and `FRAC_NO_INT_CASTS` passes across all 8 files. |

---

## Unresolved / Pending Items & Known Risks

1. **Local DB Migration `011` + `checksum` column (`BUG-ENV-01`):** Intentionally **not** applied to `online_exam_system` during this task to preserve local DB untouched. Run `php database/migrations/migrate.php` when ready after reviewing [MIGRATION_AND_ROLLBACK_GUIDE.md](MIGRATION_AND_ROLLBACK_GUIDE.md).
2. **Browser limitation (unchanged):** Standard browsers cannot physically lock tabs, block OS shortcuts, or prevent `Escape` from exiting fullscreen.
3. **Git release:** Final `git diff` audit passed (`diff-check-exit=0`, Migrations `001`–`010` untouched, zero secrets/unsafe ops, zero leftover disposable DBs). Verified changes ready for local commit on `fix/question-bank-qa` (no push/merge/deploy).
