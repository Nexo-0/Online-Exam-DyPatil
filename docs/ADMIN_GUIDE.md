# Super Admin Operating Guide

**DY Patil Polytechnic, Ambi — Online Examination System**  
**Developed by Kunal Petare**

> **Confidentiality:** Keep Super Admin credentials, console URLs, recovery codes, and audit reports strictly with the designated system owner. Never share them with students or ordinary faculty accounts.

---

## 1. Initial Super Admin Setup

Create the initial Super Admin once using either:
- The one-time web installer (`/install.php`) during initial deployment (locks itself via `config/.installed.lock`, then delete `install.php`), **or**
- The CLI utility:

```bash
php cli/create-superadmin.php "Full Name" "superadmin@example.edu"
```

Optionally pin access strictly to one email address by setting `SUPERADMIN_EMAIL` in `config/config.local.php` (or `OES_SUPERADMIN_EMAIL` env var).

---

## 2. TOTP MFA & Recovery Codes (`/superadmin/mfa.php`)

- Uses pure-PHP RFC 6238 TOTP (6-digit, 30-second step) with an **offline SVG QR code** (`includes/qrcode.php`) — secrets are never sent to third-party QR websites.
- Verification of a live 6-digit code is required before MFA activates.
- Generating or rotating MFA issues **8 single-use recovery codes**, stored only as password hashes. Save the plain codes offline immediately.
- Never log or screenshot TOTP secrets in ordinary dashboards or tickets.

---

## 3. Teacher Admin Account Management (`/superadmin/teachers.php`)

- Create new faculty accounts (`role = 'teacher'`).
- Edit faculty name, email, and department.
- Suspend and restore accounts safely.
- Soft-delete accounts (revokes login and releases email while preserving historical audit logs and examination ownership).

---

## 4. Permissions & Role Separation

- **Super Admin (`super_admin`)**: Full privileged console access — MFA, teacher accounts, global settings, retake overrides, isolated Test Lab, answer corrections, and immutable audit/security logs.
- **Teacher Admin (`teacher` / legacy `admin`)**: Examination management, syllabus/bank/CSV import, students, incidents, results, and retake review. Explicitly blocked (`HTTP 403`) from `/superadmin/*` routes and never shown references to the Super Admin role.
- **Student (`student`)**: Dashboard, assigned examinations, submission, score display, and account management only.

---

## 5. Privileged Answer Corrections (`/superadmin/corrections.php`)

- Modify a student's submitted answer for a specific question without creating a new attempt or incrementing resubmission counters.
- Original submitted answer (`original_option_id`, `original_is_correct`) and previous score are permanently preserved.
- Each correction executes transactionally, recalculates the score accurately, and appends an immutable record in `answer_corrections` signed with **HMAC-SHA256** (`APP_HMAC_SECRET`).
- Correction history and signatures are visible **only** to Super Admin.

---

## 6. Retake Overrides & Test Lab

- **Retake Overrides** (`/superadmin/retakes.php`): override rejected or closed retake requests when authorized.
- **Test Lab** (`/superadmin/test-lab.php`): execute isolated pre-exam checks marked `attempt_type = 'ADMIN_TEST'` (`is_admin_test = 1`). Test attempts are excluded from official results, statistics, and CSV exports and can be reset safely.

---

## 7. Global Safety Settings (`/superadmin/settings.php`)

- Manage institution-wide defaults and safety bounds (duration limits, registration controls, MFA requirement, default bulk bank size).
- Published per-exam policies remain independent and immutable to Teacher Admin.

---

## 8. Audit & Security Logs (`/superadmin/audit-logs.php`)

- Review login attempts, account changes, exam lifecycle actions, question bank retirements/replacements, and privileged interventions.

---

## 9. Backup & Recovery Checklist

1. Schedule daily off-webroot `mysqldump --single-transaction` backups (retain encrypted copies).
2. Test restoring a backup periodically on a staging database.
3. Back up `config/config.local.php` and `APP_HMAC_SECRET` securely offline (rotating `APP_HMAC_SECRET` affects verification of older HMAC signatures).
4. Before every upgrade or migration: take a fresh SQL dump, run `php database/migrations/migrate.php`, and verify `/health.php`.
