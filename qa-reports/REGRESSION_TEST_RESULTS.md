# Regression Test Results — Branch `fix/question-bank-qa`

**Date:** 2026-12-28  
**Environment:** Windows 11, PHP `8.2.37`, MariaDB `10.11.20`, Node `v26.15.0`, Microsoft Edge (headless CDP)  
**Isolation:** All destructive/integration/browser tests used disposable databases (`oes_qa_reg_tmp`, `oes_qa_browser_tmp`, `oes_qa_conc_tmp`, `oes_qa_sa_tmp`) dropped cleanly after completion (`tmp_dbs=NONE`). **`online_exam_system` was never modified.**

---

## 1. Static & Syntax Checks

| Command | Result |
|---|---|
| `php -l` across all repository PHP files | **PASS** — `61 / 61` passed (`0` failed) |
| `node --check assets/js/app.js` | **PASS** — `exit 0` |
| `docker compose --env-file .env.example config -q` | **PASS** — `exit 0` |

---

## 2. Automated Repeatable Regression Suite (`tests/qa_regression.php`)

Command: `C:\xampp\php\php.exe tests\qa_regression.php`  
Result: **`28 PASS, 0 FAIL`** (`exit 0`)

- `PASS [MIG_001_011]` — Fresh bootstrap applies Migrations `001`–`011` (`exit=0`)
- `PASS [MIG_011_DECIMAL]` — `questions.marks` & `master_questions.marks` = `decimal(6,2)`
- `PASS [MIG_011_ROLLBACK]` — `011_down.sql` rolls back cleanly to `tinyint` and re-applies to `decimal(6,2)`
- `PASS [SUB_UNIT_CASE]` — Case-insensitive unit lookup eligible
- `PASS [SUB_U3_EXCL]` — Unit III `3.4` excluded
- `PASS [SUB_NEWLINE_SPLIT]` — Topic split strictly on newlines + `edit_subject` present
- `PASS [CSV_SUBJECT_MISMATCH]` — Wrong `subject` column rejected (`Subject mismatch`)
- `PASS [CSV_STRICT_FIELDS]` — Invalid `difficulty`, negative `marks`, `status=draft`, and new `status=inactive` all rejected (`rej=4`)
- `PASS [CSV_NEAR_DUP_WARN]` — Punctuation near-duplicate flagged as warning without dropping (`new=2 warn=1`)
- `PASS [CSV_FRAC_MARKS_DB]` — Fractional `1.5` marks persisted accurately (`marks=1.5`)
- `PASS [CSV_REPLACE_ONLY_EXIST]` — Replace with only existing rows keeps `2` active, retires `0`
- `PASS [CSV_REPLACE_ONLY_NEW]` — Replace with only new row inserts `1`, retires `2` absent
- `PASS [CSV_REPLACE_MIXED]` — Replace mixed keeps `1` in-place, inserts `1` new, retires `1` absent
- `PASS [TX_ROLLBACK]` — Transaction rollback restores `status='active'`
- `PASS [QUIZ_NEW_VERSION_PM]` — `new_version` preserves `passing_marks`
- `PASS [QUIZ_LIST_ACTIVE_ONLY]` — Examinations list filters `is_active = 1`
- `PASS [MB_DEFER_SAFE]` — Lazy `bootstrap.Modal.getOrCreateInstance` (no synchronous `new window.bootstrap.Modal`)
- `PASS [MB_FRAC_MARKS_CODE]` — Integer rounding removed on snapshot insert
- `PASS [MB_MANUAL_PERSIST]` — Manual `sessionStorage` persistence implemented
- `PASS [UI_MODALS_DEFER_SAFE]` — `users.php` & `teachers.php` defer-safe
- `PASS [Q_IMPORT_ROUTING]` — `questions.php` routes to `?subject=` & checks `$quizAttemptCount > 0`
- `PASS [IMP_QUIZ_PARAM]` — `import-questions.php` resolves `?quiz=`
- `PASS [EXAM_DECIMAL_AND_LOCK]` — `take-exam.php` uses decimal marks & `users FOR UPDATE` start lock
- `PASS [SEC_HOST_VALID]` — `validate_http_host()` accepts allowed host, rejects spoofed & CRLF hosts
- `PASS [SEC_REQ_TEACHER_MFA_403]` — `require_teacher()` logs `unauthorized_teacher_access` & checks `super_admin_mfa_ok`
- `PASS [FRAC_FORMAT_HELPER]` — `format_score(4.5) === '4.5'`, `format_score(3.00) === '3'`, `format_score(1.25) === '1.25'`
- `PASS [FRAC_NO_INT_CASTS]` — `all_clean` across `exam-instructions.php`, `export.php`, `history.php`, `leaderboard.php`, `admin/questions.php`, `admin/retakes.php`, `superadmin/retakes.php`, `superadmin/test-lab.php`
- `PASS [FRAC_TEST_LAB_CALC]` — `superadmin/test-lab.php` honors `marks_per_question` and sums `(float) $r['marks']` (no `(int)` cast)

---

## 3. Real Headless Microsoft Edge Browser Verification (`run_browser_suite.mjs`)

Served on isolated `http://127.0.0.1:18099` (`OES_DB_NAME=oes_qa_browser_tmp`, `255` eligible `316313` Qs, `60`-Q draft exam with `0.50` marks/Q, `15` passing marks, plus published `3`-Q exam with `1.50` marks/Q = `4.5` total marks).

Result: **`ALL BROWSER SUITE CHECKS PASSED` (`exit 0`, `0` uncaught JS exceptions)**

- `PASS: Disposable oes_qa_browser_tmp seeded (SEEDED q_count=255 frac_quiz=2)`
- `PASS: Logged in to Teacher Admin`
- `PASS: Initial badge renders 0 / 60`
- `PASS: Initial lock button disabled`
- `PASS: Hamilton Balanced updates badge to 60 / 60 (badge=60 / 60)`
- `PASS: Hamilton Balanced enables Lock button (disabled=false)`
- `PASS: Preview modal opens cleanly`
- `PASS: Clear Pick resets badge to 0 / 60`
- `PASS: Manual toggle updates badge to 2 / 60`
- `PASS: Manual selection survives reload (2 / 60)`
- `PASS: Random Pick updates badge to 60 / 60 & enables Lock (badge=60 / 60 dis=false)`
- `PASS: admin/users.php loaded`
- `PASS: Logged in as Student`
- `PASS: exam-instructions.php displays exact fractional Total Marks 4.5 (got=4.5)`
- `PASS: Zero uncaught JS exceptions across all pages ([])`

---

## 4. Concurrent Examination Start Verification (`BUG-EXAM-02`)

Executed against isolated disposable database `oes_qa_conc_tmp` using **5 separate `php -S` worker processes** (`127.0.0.1:18101..18105`) and **5 distinct authenticated PHP sessions** for the **same student** (`CO6I-CONC`), firing **5 simultaneous `POST /take-exam.php?quiz=1` requests** via `curl_multi_init()` (bypassing PHP file-based session locking so all requests genuinely raced the MariaDB `SELECT id FROM users WHERE id = ? FOR UPDATE` transaction lock).

Result: **`13 PASS, 0 FAIL`** (`exit 0`, burst elapsed: `56.9 ms`, `oes_qa_conc_tmp` dropped cleanly)

- `PASS: Disposable DB initialized (001-011) (exit=0)`
- `PASS: All 5 PHP worker servers listening (18101,18102,18103,18104,18105)`
- `PASS: 5 separate sessions authenticated for same student`
- `PASS: All 5 simultaneous POSTs returned HTTP 200 with valid attempt_id & no errors (200,200,200,200,200)` — all `5` workers resolved to `attempt_id=1`
- `PASS: All 5 simultaneous POSTs resolved to the exact SAME attempt_id (ids=1,1,1,1,1)`
- `PASS: Exactly 1 row in attempts table (count=1)`
- `PASS: Attempt row state consistent (id=1, status=in_progress, num=1, total=3.00)`
- `PASS: Exactly 1 exam_started audit log entry (count=1)`
- `PASS: Zero orphaned attempt_answers rows (orphans=0)`
- `PASS: Subsequent POST resumes existing attempt (code=200, aid=1)`
- `PASS: Subsequent GET resumes existing attempt (code=200, aid=1)`
- `PASS: Final attempts count remains 1 after follow-up POST & GET (count=1)`
- `PASS: No PHP fatals/PDO errors in worker stderr logs (clean)`

---

## 5. Super Admin Login, TOTP MFA & Edit Teacher Modal (`BUG-UI-02`)

Executed in real headless Microsoft Edge (CDP) against isolated disposable database `oes_qa_sa_tmp` served on `http://127.0.0.1:18098` with real Argon2id credentials and real RFC 6238 TOTP MFA (`mfa_enabled = 1`).

Result: **`18 PASS, 0 FAIL`** (`exit 0`, `0` uncaught JS exceptions, `oes_qa_sa_tmp` and temp secret state file cleaned up)

- `PASS: Disposable oes_qa_sa_tmp seeded (SEEDED)`
- `PASS: Short-lived PHP server listening (http://127.0.0.1:18098)`
- `PASS: Unauthenticated GET /superadmin/teachers.php denied with HTTP 403 (status=403)`
- `PASS: Unauthenticated POST /superadmin/teachers.php denied with HTTP 403 (status=403)`
- `PASS: Student session authenticated (status=200)`
- `PASS: Student GET /superadmin/teachers.php denied with HTTP 403 (status=403)`
- `PASS: Student POST /superadmin/teachers.php denied with HTTP 403 (status=403)`
- `PASS: Teacher Admin session authenticated (status=200)`
- `PASS: Teacher Admin GET /superadmin/teachers.php denied with HTTP 403 (status=403)`
- `PASS: Teacher Admin POST /superadmin/teachers.php denied with HTTP 403 (status=403)`
- `PASS: Super Admin MFA challenge displayed`
- `PASS: Super Admin authenticated via real TOTP MFA (/superadmin/dashboard.php)`
- `PASS: Opened /superadmin/teachers.php`
- `PASS: Edit Teacher button rendered (count=1)`
- `PASS: Edit Teacher modal opens & pre-fills values ({"open":true,"name":"Original Teacher","email":"teacher@qa.local","dept":"CO"})`
- `PASS: Updated teacher rendered on page with confirmation`
- `PASS: Edit persisted to DB & audit log recorded ({"teacher":{"id":2,"name":"Updated QA Teacher","email":"teacher@qa.local","department":"IT","role":"teacher"},"edit_audit_count":1})`
- `PASS: Zero uncaught JS exceptions across Super Admin login, MFA, and Edit Teacher modal ([])`

---

## 6. Final Git Diff & Database Integrity Audit

- Branch confirmed: `fix/question-bank-qa` (no commits, pushes, merges, tags, or deploys).
- `git diff --check`: **PASS** (`exit 0`, zero whitespace/conflict issues).
- Migrations `001`–`010`: **PASS** (`git diff --stat -- 'database/migrations/*.sql'` empty; only new untracked `011_decimal_question_marks.sql` and `011_decimal_question_marks_down.sql` added).
- Secrets / unsafe operations scan (`git diff -U0` added lines + new SQL/PHP files): **PASS** — zero secrets, credentials, `TRUNCATE`, `DROP TABLE`, `var_dump`, `print_r`, `console.log`, `TODO`, or `FIXME` (only regex false positive was `DATE_ADD(` matching `dd(` case-insensitively).
- Untracked files confirmed clean: `011_decimal_question_marks.sql`, `011_decimal_question_marks_down.sql`, `qa-reports/*.md`, `tests/qa_regression.php`.
- Disposable databases remaining: **`NONE`**.
- Original `online_exam_system` intact: `users=1`, `subjects=1`, `subject_units=5`, `quizzes=0`, `master_questions=0`, `schema_migrations=10`, `audit_logs=2`, `login_attempts=1`.

---

## 7. Remaining / Not Executed in This Pass
- Full `docker build` (code changes are pure PHP/SQL; `docker compose config` passed).
- All fractional marks/score integer-cast defects identified across the repo (`exam-instructions.php`, `export.php`, `history.php`, `leaderboard.php`, `admin/questions.php`, `admin/retakes.php`, `superadmin/retakes.php`, `superadmin/test-lab.php`) were fixed and re-verified in this pass.
