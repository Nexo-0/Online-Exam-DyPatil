# Bug Reproduction Steps — Local QA Audit

> **Status Update (2026-12-28):** All confirmed bugs documented below are **FIXED on branch `fix/question-bank-qa`** (except local DB Migration `011` + `checksum` column application on `online_exam_system`, intentionally deferred for owner approval). See [FIX_IMPLEMENTATION_REPORT.md](FIX_IMPLEMENTATION_REPORT.md).

Every confirmed bug listed below includes exact reproduction steps, expected vs actual behavior, evidence, root cause, recommended fix, and regression tests needed.

---

## BUG-MB-01 — Selection counter stuck at `0 / 60` and Lock button permanently disabled (**Critical**)
- **Affected:** `admin/master-bank.php:674-691`, `includes/footer.php:27`
- **Repro:**
  1. Create a 60-question draft for subject `316313` with ≥60 eligible active questions.
  2. Open `/admin/master-bank.php?quiz=<id>`.
  3. Click **Hamilton Balanced (60)** or **Random Pick (60)**.
- **Expected:** Badge updates to `60 / 60` (green) and **Verify & Lock 60-Question Snapshot** becomes enabled.
- **Actual:** Flash message says 60 questions were generated and all 60 checkboxes are `checked`, but badge remains **`0 / 60`** and button remains **`disabled`**.
- **Root Cause:** `includes/footer.php` loads `bootstrap.bundle.min.js` with `defer`. The inline `<script>` in `admin/master-bank.php` runs synchronously during parsing and calls `new window.bootstrap.Modal(pmEl)` at line 674 **before** `updateCount()` at line 691, throwing `TypeError: Cannot read properties of undefined (reading 'Modal')`.
- **Evidence:** Static trace verified by `qa_full_audit.php` (`[P4] MB_JS_0_60 BUG`).
- **Recommended Fix:** Wrap the inline script in `window.addEventListener('DOMContentLoaded', () => { ... })` AND guard `window.bootstrap?.Modal` lazily on button click. Call `updateCount()` independently of modal init.
- **Regression Test:** Headless Edge test verifying `#mbCount` reads `60 / 60` and `#mbSubmitBtn.disabled === false` on initial load after Hamilton Balanced and Random Pick, with zero console errors.

---

## BUG-UI-02 — Edit Student & Edit Teacher modals broken on page load (**High**)
- **Affected:** `admin/users.php:450`, `superadmin/teachers.php:279`
- **Repro:** Open `/admin/users.php` or `/superadmin/teachers.php` and click **Edit** on any account.
- **Expected:** Edit modal opens populated with account details.
- **Actual:** Inline script throws `TypeError: Cannot read properties of undefined (reading 'Modal')` because `bootstrap.bundle.min.js` is deferred; click listeners are never attached.
- **Evidence:** `git grep -n 'new window\.bootstrap'` confirmed exact lines.
- **Recommended Fix:** Wrap both scripts in `DOMContentLoaded` or instantiate `bootstrap.Modal.getOrCreateInstance(modalEl)` inside the click handler.
- **Regression Test:** Browser check opening both edit modals with zero console errors.

---

## BUG-CSV-01 — Replace mode skips overlapping active questions & retires them (**High**)
- **Affected:** `admin/import-questions.php:154-164, 290-300` (`validate_subject_csv`, commit handler)
- **Repro:**
  1. Seed active questions from `316313_master_500_questions.csv` (`255` eligible).
  2. Upload `316313_final_250_questions.csv` (`131` eligible overlap) in **Replace** mode.
- **Expected:** Overlapping valid questions remain active (in-place without overwriting content/key), while non-overlapping active questions are retired.
- **Actual:** All `131` overlapping rows are placed into `active_dupes` (skipped). UI displays `"No new questions or eligible retired questions found to import."` and disables commit! If even 1 new row is added, committing retires all `255` previous active rows and leaves only that 1 new row active!
- **Evidence:** `qa_full_audit.php` (`[P3] CSV_15_REPLACE BUG`).
- **Recommended Fix:** In `replace` mode, classify active matches as `"Keep Active (unchanged)"` with checkboxes (default checked), separate from merge-mode `active_dupes`.
- **Regression Test:** Replace `255` active rows with `131` overlapping + `5` new → result must be `136` active and `124` retired.

---

## BUG-MB-03 — Fractional `marks_per_question` rounded to integer on snapshot commit (**High**)
- **Affected:** `admin/master-bank.php:248`, `questions.marks` (`TINYINT UNSIGNED`)
- **Repro:** Create an exam with `60` Qs × `0.5` marks (`total = 30`), lock snapshot, inspect `questions.marks`.
- **Expected:** `questions.marks` reflects `0.50` (matching `quizzes.marks_per_question`).
- **Actual:** `max(1, (int) round(0.5))` writes `1` into `questions.marks`. *(Grading in `calculate_attempt_totals()` uses `quizzes.marks_per_question`, so final score is accurate, but `take-exam.php` displays wrong integer marks!)*
- **Recommended Fix:** Either migrate `questions.marks` to `DECIMAL(6,2)` or update all display/total queries (`take-exam.php`, `result.php`) to use `quizzes.marks_per_question`.
- **Regression Test:** Create `0.5` marks/Q exam, verify exam card & total marks show `0.5` and `30`.

---

## BUG-QUIZ-01 — `new_version` draft loses `passing_marks` (**High**)
- **Affected:** `admin/quizzes.php:58-68`
- **Repro:** Create an exam with `passing_marks = 35` (`60` Qs), click **Create New Version Draft**.
- **Expected:** Cloned draft preserves `passing_marks = 35`.
- **Actual:** `INSERT` omits `passing_marks`, leaving it `NULL` (silently reverting to legacy `passing_percent`).
- **Evidence:** `qa_full_audit.php` (`[P5] NV_PASS_MARKS BUG`).
- **Recommended Fix:** Add `passing_marks` column to the `new_version` `INSERT` statement.
- **Regression Test:** Clone exam with `passing_marks = 35` and assert cloned draft has `passing_marks === 35.00`.

---

## BUG-CSV-02 — CSV `subject` column silently ignored (**Medium**)
- **Affected:** `admin/import-questions.php:99`
- **Repro:** Upload a CSV whose `subject` column says `316314 Software Testing` while `316313` is selected in the dropdown.
- **Expected:** Warning or rejection flagging subject mismatch.
- **Actual:** Row accepted as `316313` with no warning.
- **Evidence:** `qa_full_audit.php` (`[P3] CSV_10_SUBJ BUG`).
- **Recommended Fix:** Compare CSV `subject` (if non-empty) against selected subject's `course_code` or `name`; flag mismatches as rejected or require explicit confirmation.

---

## BUG-CSV-03 — Weak punctuation duplicate normalization & silent field coercion (**Medium**)
- **Affected:** `admin/import-questions.php:37-41, 103-105`
- **Repro:**
  1. Upload `"What is supervised learning in AI?"` and `"What is supervised learning in AI"` in the same CSV.
  2. Upload a row with `difficulty = "extreme"`, `marks = "-5"`, `status = "inactive"`.
- **Expected:** Near-duplicate flagged for teacher review; invalid fields reported or rejected.
- **Actual:** Both questions enter `new_valid` (`2/2`); invalid row silently coerces to `difficulty=medium`, `marks=1`, `status=inactive` (invisible in active bank!).
- **Evidence:** `qa_full_audit.php` (`[P3] CSV_06b_PUNCT BUG`, `[P3] CSV_13_COERCE BUG`).
- **Recommended Fix:** Add a secondary punctuation-stripped similarity warning (flagged for review, never silently dropped); validate `difficulty`, `marks`, and `status` explicitly with preview warnings.

---

## BUG-SUB-01 — Topic comma splitting & missing Subject Edit UI (**Medium**)
- **Affected:** `admin/subjects.php:73`
- **Repro:** Enter a topic containing a comma (e.g., `3.1 Basics, Architecture & Types`) in `allowed_topics` and save.
- **Expected:** Stored as 1 topic string.
- **Actual:** `preg_split('/[\r\n,]+/', ...)` splits it into `["3.1 Basics", " Architecture & Types"]`.
- **Evidence:** `qa_full_audit.php` (`[P2] TOPIC_COMMA BUG`).
- **Recommended Fix:** Split strictly on newlines (`/\r\n|\r|\n/`) as the placeholder promises (`"One topic per line"`). Add an Edit Subject metadata form.

---

## BUG-SUB-02 — Case-sensitive unit matching (**Medium**)
- **Affected:** `includes/security.php:129`
- **Repro:** Check eligibility for `'unit i - introduction of ai and ml'`.
- **Expected:** Matches `Unit I - Introduction of AI and ML` consistently with case-insensitive topic matching.
- **Actual:** Returns `false` (`isset($rules[$u])` is case-sensitive).
- **Evidence:** `qa_full_audit.php` (`[P2] UNIT_CASE BUG`).
- **Recommended Fix:** Key `$rules` by `mb_strtolower(trim($unit))` while preserving display label.

---

## BUG-Q-01 — `admin/questions.php` wrong CSV link, legacy `%` label & locked-exam buttons (**Medium**)
- **Affected:** `admin/questions.php:39, 322, 326, 332`
- **Repro:** Open `/admin/questions.php?quiz=<id>` and click **Bulk CSV Import**.
- **Actual:** Links to `import-questions.php?quiz=<id>`, which only reads `$_GET['subject']` (subject dropdown stays blank). Header displays `passing_percent` instead of `passing_marks`. POST guard checks `is_published`/`is_locked_snapshot` without checking `attempts > 0`.

---

## BUG-EXAM-01 & BUG-EXAM-02 — Exam card marks & double-start race (**Medium**)
- **BUG-EXAM-01 (`take-exam.php:100,276`):** Displays `(int) $q['marks']` instead of `quizzes.marks_per_question`.
- **BUG-EXAM-02 (`take-exam.php:104`):** Creating an `in_progress` attempt lacks a `SELECT ... FOR UPDATE` check on `(user_id, quiz_id)` — simultaneous double-click could create two `in_progress` rows.

---

## BUG-ENV-01 — Local `schema_migrations` missing `checksum` column (**Medium**)
- **Affected:** Local DB `online_exam_system`
- **Evidence:** `Unknown column 'checksum' in 'SELECT'` during read-only query; resolved automatically when running `php database/migrations/migrate.php` (`sql_ensure_migrations_table`). Not run during this read-only audit.

---

## BUG-SEC-01 & BUG-SEC-02 — Auth helper hardening (**Medium / Low**)
- **BUG-SEC-01 (`includes/auth.php:163-171`):** `require_teacher()` sets `403` then redirects (`302`), and returns Super Admin without checking `super_admin_mfa_ok`.
- **BUG-SEC-02 (`includes/auth.php:248`):** `base_url()` reads `$_SERVER['HTTP_HOST']` without strict allow-list validation.
