# UI/UX & Workflow Simplification Recommendations

> **Status Update (2026-12-28):** Priority fixes **BUG-MB-01**, **BUG-UI-02**, **BUG-CSV-01/02/03**, **BUG-QUIZ-01/02**, **BUG-SUB-01/02**, **BUG-Q-01**, **BUG-MB-03/04**, **BUG-EXAM-01/02**, and **BUG-SEC-01/02** have been **implemented on branch `fix/question-bank-qa`** (including Edit Subject modal, Create Exam preselection, `?quiz=` importer routing, and read-only locked snapshot view).

No changes were made during this read-only audit. These recommendations clarify the current confusing multi-path question workflow **without removing existing functionality**.

---

## 1. Current Confusing Question Workflows (Root Cause of Teacher Confusion)

Teachers currently encounter **three separate concepts** across **four pages**:

1. **`admin/subjects.php`** — manages canonical subjects, syllabus scope, active/retired counts, and links to CSV import/replace.
2. **`admin/import-questions.php`** — populates `master_questions` (requires `?subject=`).
3. **`admin/master-bank.php`** — selects `N` questions from `master_questions` and copies them into an **immutable exam snapshot** (`questions`/`options`).
4. **`admin/questions.php`** — edits/adds/deletes rows directly on `questions` for a specific exam **and** has a **Bulk CSV Import** button linking to `import-questions.php?quiz=<id>` (**broken preselection** — see **BUG-Q-01**!).

---

## 2. Recommended Guided 4-Step Workflow

Keep all existing pages and backend APIs intact, and add clear step indicators / smart links:

1. **Step 1 — Configure Subject & Syllabus** (`/admin/subjects.php`)
   - Add an **Edit Subject** form (name, department, semester, scheme).
   - Change topic restriction textarea to **newline-only** splitting (fix **BUG-SUB-01**).
2. **Step 2 — Import / Replace Question Bank** (`/admin/import-questions.php`)
   - Support `?quiz=<id>` by resolving the exam's `subject_id` automatically.
   - In **Replace** mode, show **"Keep Active (unchanged)"** instead of skipping overlapping active rows as duplicates (**BUG-CSV-01**).
   - Flag **subject mismatches**, **punctuation near-duplicates**, and **invalid difficulty/marks/status** clearly (**BUG-CSV-02**, **BUG-CSV-03**).
3. **Step 3 — Create Exam & Set Policies** (`/admin/quizzes.php`)
   - Fix `new_version` to copy `passing_marks` (**BUG-QUIZ-01**).
   - Make **`admin/quizzes.php`** show active snapshot count (`is_active = 1`) and link unpublished drafts straight to **Select & Lock Questions (`admin/master-bank.php?quiz=<id>`)**.
   - On published/locked exams, show `admin/questions.php` explicitly as **"View Locked Snapshot (Read-Only)"** and hide/disable Edit/Delete/Bulk Import buttons.
4. **Step 4 — Select, Verify & Lock Snapshot** (`/admin/master-bank.php`)
   - Fix the `defer` + `window.bootstrap.Modal` crash so **`#mbCount` and Lock button update instantly** (**BUG-MB-01**).
   - Add a clear summary strip showing Unit I / II / III counts right after Hamilton Balanced runs.
   - Clarify `Clear Pick` vs manual selection persistence (**BUG-MB-04**).

---

## 3. Priority Fix Order (Recommended)

1. **Immediate (Critical/High):** BUG-MB-01 (`master-bank.php` `0/60`), BUG-UI-02 (`users.php` & `teachers.php` modals), BUG-CSV-01 (`replace` mode), BUG-QUIZ-01 (`new_version` `passing_marks`).
2. **Next (Medium):** BUG-MB-03 (fractional `marks_per_question`), BUG-CSV-02 (`subject` mismatch), BUG-CSV-03 (near-dup & invalid field warnings), BUG-SUB-01/02 (comma & case matching), BUG-Q-01 (`questions.php` link/labels/buttons), BUG-EXAM-01/02, BUG-SEC-01.
3. **Polish (Low):** BUG-MB-04 (manual selection persistence), BUG-QUIZ-02 (active-only count), BUG-SEC-02 (host allow-list), and `php database/migrations/migrate.php` on local DB (**BUG-ENV-01**).
