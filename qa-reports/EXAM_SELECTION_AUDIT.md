# Question Bank & Exam Selection Audit (`admin/master-bank.php`)

> **Status Update (2026-12-28):** **BUG-MB-01** (`0/60` defer crash), **BUG-MB-03** (fractional marks), and **BUG-MB-04** (manual reload persistence) are **FIXED and browser-verified** in headless Microsoft Edge (`0` uncaught JS exceptions).

**Core Finding:** The backend Hamilton Balanced allocator, Random CSPRNG picker, duplicate-ID prevention, cross-subject isolation, and snapshot-locking SQL transactions all **PASS**. The reported **`0/60` bug is a confirmed frontend JavaScript crash caused by `defer` on `bootstrap.bundle.min.js`.**

---

## 1. Confirmed Root Cause of `0 / 60` After Hamilton Balanced / Random Pick

- **File:** `admin/master-bank.php:674-691` + `includes/footer.php:27`
- **Mechanism:**
  1. Teacher clicks **Hamilton Balanced (60)** or **Random Pick (60)**.
  2. Server picks 60 unique eligible IDs, stores them in `$_SESSION['_mb_draft_selection'][$selectedQuizId]`, redirects back, and renders all `60` checkboxes with `checked`.
  3. HTML badge at line `503` renders hardcoded initial text `0 / 60`, and `#mbSubmitBtn` renders `disabled`.
  4. Inline `<script>` at the bottom of `admin/master-bank.php` executes **synchronously** during HTML parsing — **before** `<script src="...bootstrap.bundle.min.js" defer></script>` in `includes/footer.php`.
  5. Line `674` calls `const pm = new window.bootstrap.Modal(pmEl);` → throws **`TypeError: Cannot read properties of undefined (reading 'Modal')`**.
  6. Execution aborts **before** `updateCount()` on line `691` runs!
  7. Result: Flash says *"generated 60 eligible questions"*, checkboxes are checked, **yet badge stays `0 / 60` and Lock button stays `disabled` forever!**

*(Same bug hits `admin/users.php:450` and `superadmin/teachers.php:279` — **BUG-UI-02**.)*

---

## 2. Backend Selection Tests Executed (Disposable DB `oes_qa_audit_tmp`, `255` Eligible `316313` Qs)

| Test | Result | Evidence |
|---|---|---|
| Hamilton Balanced (`60` Qs) | **PASS** | `picked = 60`, `unique = 60`, `shortfall = 0` — Units: `I: 20, II: 23, III: 17` (exact proportional match to weights `14:16:12`!); Difficulties: `Easy: 24, Medium: 24, Hard: 12` (`40/40/20`!). |
| Random Pick CSPRNG (`60` Qs) | **PASS** | `unique = 60` (`0` duplicates). |
| Duplicate MQ IDs in commit | **PASS (Code audit)** | `array_unique(array_map('intval', $_POST['mq_ids'] ?? []))` enforces unique count `=== $targetCount`. |
| Cross-subject / inactive / out-of-syllabus rejection | **PASS (Code audit)** | Server queries `WHERE id IN (...) AND subject_id = ? AND status = 'active'` and re-runs `is_question_syllabus_eligible()`, logging `cross_subject_selection_blocked` / `ineligible_question_selection_blocked`. |
| Snapshot locking & post-insert verification | **PASS (Code audit)** | Uses `SELECT ... FOR UPDATE`, verifies exact question count, `4` options per question, and `1` correct answer inside transaction before setting `is_locked_snapshot = 1`. |
| Manual checkbox persistence across refresh | **GAP (Low)** | **BUG-MB-04:** Only `auto_select` / `random_select` persist in `$_SESSION['_mb_draft_selection']`; manual checkbox toggles are lost if the teacher refreshes or navigates away. |
| Fractional `marks_per_question` on snapshot commit | **BUG (High)** | **BUG-MB-03:** Line `248` rounds `marks_per_question` to `int` inside `questions.marks` (`TINYINT UNSIGNED`). |
| `max_input_vars = 1000` check | **PASS** | Selecting up to `250` checkboxes stays safely under `1000`. |

---

## 3. Recommended Fixes (After Audit Approval)

1. Wrap inline scripts in `admin/master-bank.php`, `admin/users.php`, and `superadmin/teachers.php` in `DOMContentLoaded` and initialize `bootstrap.Modal.getOrCreateInstance(...)` lazily on click.
2. Add optional AJAX/session save (or `sessionStorage` synced cleanly on load) if manual selections must survive page reloads.
3. Align `questions.marks` storage/display with `quizzes.marks_per_question` (fractional support).
