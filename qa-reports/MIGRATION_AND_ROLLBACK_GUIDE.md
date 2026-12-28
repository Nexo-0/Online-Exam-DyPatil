# Migration & Rollback Guide — Migration `011` (`fix/question-bank-qa`)

**Migration Added:** `database/migrations/011_decimal_question_marks.sql`  
**Rollback Script:** `database/migrations/011_decimal_question_marks_down.sql`  
**Migrations `001`–`010`:** Completely unchanged (immutable).

---

## 1. What Migration `011` Changes

```sql
ALTER TABLE `questions`
  MODIFY COLUMN `marks` DECIMAL(6,2) NOT NULL DEFAULT 1.00;

ALTER TABLE `master_questions`
  MODIFY COLUMN `marks` DECIMAL(6,2) NOT NULL DEFAULT 1.00;
```

- **Additive & idempotent:** Existing integer values (e.g., `1`, `2`) become `1.00`, `2.00` without altering IDs, snapshots, attempts, or scores.
- **Why needed:** Fixes **BUG-MB-03** so fractional `marks_per_question` (`0.25`, `0.50`, `1.50`, etc.) match `quizzes.marks_per_question` (`DECIMAL(6,2)`).
- Also records SHA-256 `checksum` in `schema_migrations` (`sql_ensure_migrations_table` adds the column automatically if absent — resolves **BUG-ENV-01**).

---

## 2. Applying Safely (Local or Staging/Production)

### Step 1 — Take an Off-Webroot Backup
```powershell
# Local Windows/XAMPP
C:\xampp\mysql\bin\mysqldump.exe -u root --single-transaction --routines --triggers online_exam_system --result-file=C:\xampp\backups\pre_m011.sql
```

*(Docker Compose / EC2 staging):*
```bash
docker compose -p oes_staging exec -T db mariadb-dump --single-transaction --routines --triggers \
  -uroot -p"${OES_DB_ROOT_PASS}" "${OES_DB_NAME}" > /var/backups/online-exam/pre_m011.sql
```

### Step 2 — Run Tracked Migration Runner
```powershell
# Local Windows/XAMPP
C:\xampp\php\php.exe database\migrations\migrate.php
C:\xampp\php\php.exe database\migrations\migrate.php --verify-only
```

*(Docker Compose / EC2 staging):*
```bash
docker compose -p oes_staging --profile ops run --rm migrate php database/migrations/migrate.php
docker compose -p oes_staging --profile ops run --rm migrate php database/migrations/migrate.php --verify-only
```

### Step 3 — Verify Post-Migration State
```sql
SELECT TABLE_NAME, COLUMN_TYPE
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME IN ('questions', 'master_questions')
  AND COLUMN_NAME = 'marks';
```
Expected: both return `decimal(6,2)`.

---

## 3. Rollback Procedure

> **Warning:** Only roll back `011` if **no fractional marks** exist; rolling back rounds decimals into integers.

1. Check for fractional values first:
   ```sql
   SELECT id, marks FROM questions WHERE marks <> FLOOR(marks);
   SELECT id, marks FROM master_questions WHERE marks <> FLOOR(marks);
   ```
2. If both return `0` rows:
   - Run `database/migrations/011_decimal_question_marks_down.sql`.
   - Remove the `011_decimal_question_marks.sql` row from `schema_migrations`:
     ```sql
     DELETE FROM schema_migrations WHERE filename = '011_decimal_question_marks.sql';
     ```
3. Otherwise restore the pre-migration SQL backup (`pre_m011.sql`).

*(Already tested forward → rollback → re-apply cleanly on disposable DB `oes_qa_reg_tmp` — `PASS`.)*
