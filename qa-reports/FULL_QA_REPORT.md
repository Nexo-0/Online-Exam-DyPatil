# Full Local QA Audit Report — DY Patil Polytechnic Online Examination System

> **Status Update (2026-12-28):** All confirmed defects below have been **remediated locally on branch `fix/question-bank-qa`**. See [FIX_IMPLEMENTATION_REPORT.md](FIX_IMPLEMENTATION_REPORT.md), [REGRESSION_TEST_RESULTS.md](REGRESSION_TEST_RESULTS.md), and [MIGRATION_AND_ROLLBACK_GUIDE.md](MIGRATION_AND_ROLLBACK_GUIDE.md). `online_exam_system` was not modified.

**Repository:** `Nexo-0/Online-Exam-DyPatil`  
**Branch Audited:** `deployment` (`cbf511a`)  
**Course:** `316313` — Emerging Trends in Computer Engineering and Information Technology  
**Date:** 2026-12-28  
**Mode:** Strictly read-only & disposable local testing (`oes_qa_audit_tmp`). **Zero application source files modified. Zero AWS access. Zero commits/pushes.**  
**Local Backup Taken:** `C:\xampp\backups\online_exam_system_pre_qa_20261228_101526.sql` (`40,207` bytes)

---

## Executive Summary

The core security foundation (PDO prepared statements, CSRF tokens, Argon2id/bcrypt, answer-key protection, server-side 3-strike `auto_submit`, Super Admin MFA/audit isolation, PHP `60/60` lint, JS syntax) is **solid**. However, **3 Critical/High functional bugs** directly explain the reported teacher problems — most notably the **`0/60` selection counter freeze after Hamilton Balanced / Random Pick**, which is caused by a synchronous `new window.bootstrap.Modal()` call executing **before** deferred `bootstrap.bundle.min.js` loads!

### Confirmed Bugs Summary

| Bug ID | Severity | Area | Short Summary |
|---|---|---|---|
| **BUG-MB-01** | **Critical** | `admin/master-bank.php:674` | Inline `new window.bootstrap.Modal(pmEl)` throws `TypeError` before `updateCount()` because Bootstrap is loaded with `defer` — leaves `#mbCount` stuck at `0 / 60` and `#mbSubmitBtn` disabled forever. |
| **BUG-UI-02** | **High** | `admin/users.php:450`, `superadmin/teachers.php:279` | Same `defer` + `new window.bootstrap.Modal()` crash breaks **Edit Student** and **Edit Teacher** modals on page load. |
| **BUG-CSV-01** | **High** | `admin/import-questions.php:154,290` | **Replace mode** treats overlapping active questions as skipped `active_dupes` instead of keeping them active — uploading an overlapping CSV either disables the Commit button (`0` new, `0` retired) or retires all existing active questions! |
| **BUG-MB-03** | **High** | `admin/master-bank.php:248` | Fractional `marks_per_question` (`0.25` step, e.g., `0.5` or `1.5`) is silently rounded to integer in `questions.marks` (`TINYINT UNSIGNED`). |
| **BUG-QUIZ-01** | **High** | `admin/quizzes.php:58-68` | `new_version` clone omits `passing_marks`, silently resetting copied exams to `NULL` (legacy `%` rule). |
| **BUG-CSV-02** | **Medium** | `admin/import-questions.php:99` | CSV `subject` column is completely ignored (uploading a `316314` CSV into `316313` succeeds silently). |
| **BUG-CSV-03** | **Medium** | `admin/import-questions.php:105,126` | Duplicate hash does not collapse punctuation/smart quotes (`"What is AI?"` vs `"What is AI"` pass as 2 questions); invalid `difficulty`, `marks`, `status` silently coerce instead of warning/rejecting. |
| **BUG-SUB-01** | **Medium** | `admin/subjects.php:73` | `allowed_topics` splits on commas (`/[\r\n,]+/`), corrupting any topic name containing a comma; no Edit Subject metadata form exists. |
| **BUG-SUB-02** | **Medium** | `includes/security.php:129` | Unit eligibility lookup is case-sensitive while topic lookup is case-insensitive (`unit i - ...` rejected). |
| **BUG-Q-01** | **Medium** | `admin/questions.php:39,322,326` | Bulk CSV button links to `?quiz=` (importer only reads `?subject=`); displays legacy `%` instead of `passing_marks`; POST guard omits `$attemptCount > 0` fallback; Edit/Delete buttons still shown active on locked exams. |
| **BUG-EXAM-01** | **Medium** | `take-exam.php:100,276` | Student exam header/cards use integer `questions.marks` instead of `quizzes.marks_per_question`. |
| **BUG-EXAM-02** | **Medium** | `take-exam.php:104` | No `FOR UPDATE` row lock / uniqueness guard prevents two simultaneous `in_progress` attempts on rapid double-click of **Begin Examination**. |
| **BUG-ENV-01** | **Medium** | `online_exam_system.schema_migrations` | Local DB's `schema_migrations` table lacks the `checksum` column added by the newer `deployment` branch's `includes/sql_runner.php` (requires running `php database/migrations/migrate.php` when approved). |
| **BUG-SEC-01** | **Medium** | `includes/auth.php:163-171` | `require_teacher()` calls `http_response_code(403)` then `redirect()` (which turns status into `302`); allows Super Admin full write access without checking `super_admin_mfa_ok`. |
| **BUG-SEC-02** | **Low** | `includes/auth.php:248` | `base_url()` uses `$_SERVER['HTTP_HOST']` without strict allow-list validation. |
| **BUG-MB-04** | **Low** | `admin/master-bank.php` | Manual checkbox selections are NOT persisted across refresh/navigation (only `auto_select` / `random_select` use `$_SESSION['_mb_draft_selection']`). |
| **BUG-QUIZ-02** | **Low** | `admin/quizzes.php:615` | Examinations list counts inactive + active questions (`COUNT(*) FROM questions`) rather than active only. |

### Suspected / Not Executed in Browser During This Read-Only Pass
- Full interactive multi-step browser clicking (e.g., live student exam taking on `online_exam_system`) was intentionally NOT run against the live local DB to keep it clean (`users=1`, `quizzes=0`, `master_questions=0`).
- Real `500`-row upload under slow network / `max_execution_time` on shared EC2 hosting.
- Concurrent `take-exam.php` double-start race (identified by static code audit).

### Automated & Static Validation Results
- **PHP lint:** `60 / 60` passed (`0` failed)
- **JS syntax (`assets/js/app.js`):** `exit 0`
- **Disposable DB QA suite (`oes_qa_audit_tmp`, dropped cleanly):** Core checks, Hamilton `60/60` unique allocation (`Unit I: 20, Unit II: 23, Unit III: 17`; `Easy: 24, Medium: 24, Hard: 12`), Random `60/60` unique, negative marking grading (`2.75 / 6`), and CSV cases 1–16 all executed and logged.

---

## Companion Reports
- [BUG_REPRODUCTION_STEPS.md](BUG_REPRODUCTION_STEPS.md)
- [DATABASE_AUDIT.md](DATABASE_AUDIT.md)
- [CSV_IMPORT_AUDIT.md](CSV_IMPORT_AUDIT.md)
- [EXAM_SELECTION_AUDIT.md](EXAM_SELECTION_AUDIT.md)
- [SECURITY_AUDIT.md](SECURITY_AUDIT.md)
- [UI_UX_RECOMMENDATIONS.md](UI_UX_RECOMMENDATIONS.md)
