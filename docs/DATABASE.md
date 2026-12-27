# Database Schema, Migrations & Reset Guide

**DY Patil Polytechnic, Ambi — Online Examination System**  
**Developed by Kunal Petare**

Engine: `InnoDB` &middot; Charset: `utf8mb4` &middot; Collation: `utf8mb4_unicode_ci`  
Strict mode enabled on every PDO connection (`STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION`).

---

## 1. Tables Overview

### Core Identity & Access
| Table | Purpose |
|---|---|
| `users` | Students, Teacher Admins, legacy `admin`, and Super Admin accounts; includes `roll_no`, MFA columns, soft-delete columns (`deleted_at`, `original_roll_no`, `original_email`), and `is_test_account`. |
| `login_attempts` | Login rate limiting and security monitoring per portal/email/IP. |
| `registration_attempts` | Student self-registration rate limiting per IP. |

### Subjects & Question Bank
| Table | Purpose |
|---|---|
| `subjects` | Canonical subject registry (e.g., `316313`, `is_active` status). |
| `subject_units` | Unit weightages, `syllabus_enabled`, and configurable `allowed_topics_json` per subject. |
| `master_questions` | Reusable master question bank linked via `subject_id` (`ON DELETE RESTRICT`), `content_hash`, and `status` (`active` / `inactive`). |
| `import_batches` | CSV import & replacement batch history. |

### Examinations & Snapshots
| Table | Purpose |
|---|---|
| `quizzes` | Examination configuration: `subject_id`, `duration_minutes` (nullable), `passing_percent` (legacy), `passing_marks` (absolute), `marks_per_question`, negative marking, `max_tab_switches`, `integrity_policy`, `require_fullscreen`, `is_locked_snapshot`, `policy_locked`, `is_archived`, availability window. |
| `questions` | Immutable exam snapshot questions (`master_question_id` provenance link). |
| `options` | Snapshot answer options (`is_correct` never sent to students before permitted). |
| `question_versions` | Question edit version history. |
| `quiz_config_history` | Exam configuration change history. |

### Attempts, Grading & Integrity
| Table | Purpose |
|---|---|
| `attempts` | Student and `ADMIN_TEST` attempts (`status`, `attempt_type`, `deadline_at`, persisted `question_order_json`/`option_order_json`, `interruption_count`, `auto_submit_reason`, `score`, `total_marks`). |
| `attempt_answers` | Per-question student selections preserving `original_option_id` & `original_is_correct`. |
| `answer_corrections` | Append-only HMAC-SHA256-signed post-submission correction history. |
| `exam_interruptions` | Interruption log with unique `(attempt_id, client_event_id)` idempotency key and `counts_as_violation` flag. |
| `retake_requests` | Student retake workflow with teacher decisions and Super Admin override fields. |

### Legacy / System Tables
| Table | Purpose |
|---|---|
| `exam_batches`, `batch_students` | Preserved historical batch tables (UI retired; availability now lives on each exam). |
| `feedback` | Legacy feedback submissions table. |
| `audit_logs` | System-wide immutable audit trail. |
| `system_settings` | Key/value operational and global safety settings. |
| `schema_migrations` | Applied migration tracking table maintained by `migrate.php` and `install.php`. |

---

## 2. Versioned Migrations (`database/migrations/`)

Run safely via:

```bash
php database/migrations/migrate.php
```

| Migration | Summary |
|---|---|
| `001_dypatil_upgrade.sql` | RBAC roles, MFA columns, exam integrity columns, `answer_corrections`, `exam_interruptions`, `audit_logs`, `login_attempts`, `import_batches`, `question_versions`, `quiz_config_history`, `system_settings`. |
| `002_lab_exam_system.sql` | Unique `roll_no`, nullable duration, `master_questions`, `retake_requests`, `registration_attempts`, `exam_batches`/`batch_students`, persisted shuffle JSON columns. |
| `003_snapshot_links.sql` | `master_question_id` index/backfill and `is_locked_snapshot` alignment. |
| `004_admin_test_and_results.sql` | `attempt_type` (`OFFICIAL` / `ADMIN_TEST`) and `is_test_account` separation. |
| `005_dynamic_exam_and_optional_reason.sql` | Dynamic marks/negative marking, fractional `DECIMAL(8,2)` scores, optional correction reason, expanded interruption events. |
| `006_subject_question_banks.sql` | Canonical `subjects` & `subject_units`, MSBTE `316313` seed (5 units), `subject_id` FKs (`ON DELETE RESTRICT`). |
| `007_admin_cleanup.sql` | Soft-delete columns on `users`, per-exam `policy_locked`/`is_archived`/`allow_retake_requests`, MFA timestamps. |
| `008_syllabus_scope.sql` | `syllabus_enabled` & `allowed_topics_json` on `subject_units`; non-destructive retirement of old active bank rows. |
| `009_interruption_idempotency.sql` | `client_event_id`, `counts_as_violation`, unique `(attempt_id, client_event_id)` index. |
| `010_passing_marks_and_subject_fix.sql` | Reactivates Subject `316313`; adds nullable `quizzes.passing_marks` preserving historical `%` grading rules. |

All migration files are **immutable** once applied. Add new migrations with the next numeric prefix (`011_...`).

---

## 3. Fresh Operational Data Reset Procedure

To clear all operational data while preserving schema, Migrations `001`–`010`, `schema_migrations`, Subject `316313`, its 5 syllabus units, and baseline `system_settings`:

1. Take an off-webroot SQL backup first.
2. Preview exact row counts (zero writes):
   ```bash
   php cli/reset-fresh-db.php --dry-run
   ```
3. Execute explicitly:
   ```bash
   php cli/reset-fresh-db.php --confirm-fresh-reset
   ```

The script clears child tables before parent tables inside a transaction, resets `AUTO_INCREMENT` after commit, and prints post-reset verification counts.

---

## 4. Data Retention Rules

- **Never** physically delete questions referenced by historical exam snapshots or attempts — retire with `status = 'inactive'`.
- **Never** delete exams with recorded attempts — archive them (`is_archived = 1`).
- **Never** cascade-delete student or teacher historical attempts/audit records — use soft-delete (`deleted_at`) with roll-number/email release.
- Historical backups must always reside **outside** the public web root.
