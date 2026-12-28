# CSV Import Audit (`admin/import-questions.php`)

> **Status Update (2026-12-28):** **BUG-CSV-01** (replace mode), **BUG-CSV-02** (subject mismatch), **BUG-CSV-03** (strict field validation + near-duplicate warnings), and `?quiz=` routing are **FIXED and verified** (`25/25 PASS` in `tests/qa_regression.php`).

**Tested Function:** Real `validate_subject_csv()` extracted verbatim from `admin/import-questions.php` against disposable DB `oes_qa_audit_tmp`.  
**Template Inspected:** `admin/template-csv.php` (`13` columns):  
`question,option_a,option_b,option_c,option_d,correct_answer,explanation,subject,unit,topic,difficulty,marks,status`

---

## 1. Local CSV Files on Disk (Read-Only Analysis)

| File | Size | BOM | Cols | Rows | Exact Dups | Punct-Norm Dups | Eligible (`316313` Scope) | Excluded (Out-of-Syllabus) |
|---|---:|:---:|---:|---:|---:|---:|---:|---:|
| `316313_master_500_questions.csv` | `244,582 B` | No | `13` | `500` | `0` | `0` | **`255`** (I:`100`, II:`114`, III.1–3:`41`) | **`245`** (III.4–6:`45`, IV:`86`, V:`114`) |
| `316313_final_250_questions.csv` | `122,761 B` | No | `13` | `250` | `0` | `0` | **`131`** (I:`50`, II:`57`, III.1–3:`24`) | **`119`** (III.4–6:`19`, IV:`43`, V:`57`) |

---

## 2. Test Case Outcomes (16 Scenarios)

| # | Test Case | Result | Details |
|---|---|---|---|
| 1 | Valid CSV upload | **PASS** | `new_valid = 1` |
| 2 | Empty CSV | **PASS** | Error: `Uploaded CSV file is empty.` |
| 3 | Missing required columns | **PASS** | Error lists exact missing columns (`option_b, option_c, option_d, correct_answer`) |
| 4 | Invalid `correct_answer` (`Z`) | **PASS** | `rejected = 1` |
| 5 | Blank option (`option_c = ""`) | **PASS** | `rejected = 1` |
| 6 | Exact duplicate inside same CSV | **PASS** | `new_valid = 1`, `rejected = 1` |
| 7 | Duplicate against active DB question | **PASS** | `merge` re-import of `final_250`: `new = 0`, `active_dupes = 131`, `rejected = 119` |
| 8 | Duplicate against retired (inactive) DB question | **PASS** | Eligible retired rows surface in `retired_eligible` (`5/5`) with original ID & key preserved; out-of-syllabus retired rows blocked |
| 9 | Out-of-syllabus question (Unit IV, Unit III `3.4`) | **PASS** | Blocked with clear unit/topic rejection reason |
| 10 | Incorrect `subject` column (`316314 Software Testing` uploaded to `316313`) | **BUG (Medium)** | **BUG-CSV-02:** `subject` column ignored completely; accepted as `316313` |
| 11 | Commas, double quotes & multiline text | **PASS** | Parsed properly via `fgetcsv()` (`new_valid = 1`) |
| 12 | UTF-8 BOM on header | **PASS** | Stripped cleanly by `normalize_csv_header()` |
| 13 | Punctuation / whitespace duplicate (`"?"` removed) | **BUG (Medium)** | **BUG-CSV-03:** Treated as a **brand new** question (`new_valid = 2`) |
| 14 | Invalid `difficulty` / `marks` / `status` (`extreme`, `-5`, `inactive`) | **BUG (Medium)** | **BUG-CSV-03:** Silently coerced to `medium`, `1`, `inactive` (invisible after import!) |
| 15 | **Replace mode** with overlapping active bank | **BUG (High)** | **BUG-CSV-01:** Overlapping active rows classified as skipped `active_dupes` — UI disables Commit button if `0` new rows, OR retires all previous active rows if any new row exists! |
| 16 | Transactional rollback on failure | **PASS (Code audit)** | Commit wraps `replace` retirement, inserts, and reactivations in a single `beginTransaction()` / `rollBack()` block (confirmed in earlier pre-reset test runs). |

---

## 3. Root Cause & Fix Priority

1. **High:** Fix `replace` mode (**BUG-CSV-01**) so existing active matches are explicitly marked **"Keep Active (DB record unchanged)"** rather than skipped/retired.
2. **Medium:** Validate CSV `subject` column against selected subject (**BUG-CSV-02**), warn on punctuation-normalized near-duplicates (never silently drop semantically similar questions), and reject/warn on invalid `difficulty`, `marks`, or `status=inactive` (**BUG-CSV-03**).
3. **Medium:** Handle `$_GET['quiz']` preselection when coming from `admin/questions.php` (**BUG-Q-01**).
