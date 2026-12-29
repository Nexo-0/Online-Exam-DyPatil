# DY Patil Polytechnic, Ambi — Online Examination System

Supervised MCQ-based online examination platform built for **DY Patil Polytechnic, Ambi**.

**Developed by Kunal Petare**

---

## Overview

Built for supervised college computer laboratories and single-server AWS EC2 Docker deployment without Composer, Node.js, or frontend build steps. Enforces three separate roles:

- **Student** — minimal navigation (`Dashboard`, `Examination`, `Account Management`), single-button **Start Exam in Fullscreen** (same-document transition so fullscreen is not lost on navigation; no attempt/timer started if fullscreen is denied), server-authoritative timer, autosave, persisted per-attempt question/option shuffling, and 3-strike integrity monitoring.
- **Teacher Admin** — independent subject & syllabus unit/topic management (empty by default on fresh installs), 3-case CSV question bank import (new / active duplicate / confirmed retired reactivation) + atomic replace mode, exam creation with decimal marks & absolute passing marks, immutable snapshot locking, archive/restore, student lifecycle & CSV import, retake handling, incident review, and simplified results + formula-safe CSV export.
- **Super Admin (private console)** — separate login with RFC 6238 TOTP MFA & offline SVG QR enrollment, teacher account lifecycle, global safety limits, retake overrides, isolated Test Lab (`ADMIN_TEST`), audit/security logs, and HMAC-SHA256-signed post-submission answer corrections.

---

## Technology Stack

- **Backend:** PHP `8.2` (`pdo`, `pdo_mysql`, `mbstring`, `json`, `openssl`, `fileinfo`), native PDO prepared statements
- **Database:** MariaDB `11.4.4` (Docker) / MariaDB `10.4+` or MySQL `8.0+` (local XAMPP), `InnoDB`, `utf8mb4_unicode_ci`
- **Frontend:** HTML5, CSS3, Bootstrap `5.3.3`, Bootstrap Icons `1.11.3`, Vanilla JavaScript, Chart.js `4.4.4` (analytics/dashboard only)
- **Container Stack:** `php:8.2.27-apache-bookworm` + `mariadb:11.4.4` behind host Nginx with HTTPS

---

## Requirements

- **Local:** Windows/Linux/macOS with XAMPP (PHP `8.0+`, `8.2` recommended, MariaDB/MySQL, Apache)
- **Production:** Docker Engine + Compose plugin, Nginx + Certbot on Ubuntu Server 24.04 LTS (`c7i-flex.xlarge`: 4 vCPU, 8 GiB RAM, 40 GiB gp3 EBS)

---

## Local Installation (XAMPP)

1. Place the repository at `C:\xampp\htdocs\Online-Exam-DyPatil`.
2. Copy `config/config.local.example.php` to `config/config.local.php` and set your local DB credentials (`APP_DEBUG = false`, `APP_FORCE_HTTPS = false` for HTTP localhost).
3. Start **Apache** and **MySQL** in XAMPP Control Panel.
4. Create an empty database:
   ```sql
   CREATE DATABASE online_exam_system CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   ```
5. Open `http://localhost/Online-Exam-DyPatil/install.php` to:
   - Create the base schema (zero demo quizzes) and apply Migrations `001–012` (**clean academic slate**: zero predefined subjects, units, questions, or exams).
   - Create your initial Super Admin account, enroll offline TOTP MFA, and write `config/.installed.lock`.
6. Delete `install.php` from the web root once setup finishes.

---

## Database Configuration & Migrations

Configuration resolves from environment variables (or `config/config.local.php` for local XAMPP):

- Runtime DB account: `OES_DB_HOST`, `OES_DB_PORT`, `OES_DB_NAME`, `OES_DB_USER`, `OES_DB_PASS` (`SELECT, INSERT, UPDATE, DELETE` only in production)
- Migration/CLI DB account: `OES_DB_MIGRATION_USER`, `OES_DB_MIGRATION_PASS` (DDL + DML on the app database only)
- App security: `OES_APP_DEBUG`, `OES_FORCE_HTTPS`, `OES_TRUST_PROXY`, `OES_ALLOWED_HOSTS` (required when `OES_FORCE_HTTPS=true`), `OES_HMAC_SECRET`, `OES_SUPERADMIN_EMAIL`

Apply or verify migrations from CLI:

```bash
php database/migrations/migrate.php
php database/migrations/migrate.php --verify-only
```

Reset operational **and** academic data safely (never run without a verified off-webroot backup):

```bash
php cli/reset-fresh-db.php --dry-run
php cli/reset-fresh-db.php --confirm-fresh-reset --backup-file=/path/outside/webroot/backup.sql
```

> Migration `012_remove_unreferenced_seeded_subject.sql` leaves **fresh** databases completely empty (`0` subjects, `0` units) while leaving **existing** databases with dependent questions, exams, or import history untouched. Historical migrations `001–011` remain immutable.

---

## Running & Portals

- **Student Portal:** `http://localhost/Online-Exam-DyPatil/`
- **Teacher Admin:** `http://localhost/Online-Exam-DyPatil/admin/login.php`
- **Super Admin (private):** `http://localhost/Online-Exam-DyPatil/superadmin/login.php`
- **Health Check:** `http://localhost/Online-Exam-DyPatil/health.php`

### Running Tests

```bash
php tests/qa_regression.php
```

A ready-to-run k6 load test script is provided at `tests/load/exam_load.js` (requires `k6` installed separately; run only against an isolated staging or disposable database).

---

## Basic Troubleshooting

| Symptom | Cause / Fix |
|---|---|
| `HTTP 500: Server host allow-list is not configured.` | `OES_FORCE_HTTPS=true` requires a non-empty `OES_ALLOWED_HOSTS` (e.g. `exam.example.edu`). |
| `HTTP 400: Invalid Host header.` | Request `Host` header does not match `OES_ALLOWED_HOSTS` or contains an invalid port. |
| `The examination service is temporarily unavailable.` | DB container/service stopped or wrong `OES_DB_*` credentials. Check `docker compose ps` / `logs db`. |
| `Start Exam in Fullscreen` refuses to start | Browser denied fullscreen or window lacked focus. Click the same button again and allow fullscreen (no attempt or timer is started until granted). |
| `Checksum mismatch` during migration | An already-applied immutable migration file was altered. Restore the original SQL file; always add a new forward migration. |
| Empty Subjects list after fresh install | Expected by design. Create your subject, units/topics, and import CSV questions under **Teacher Admin → Subjects**. |

---

## Production Deployment & Backups

- [Docker Hub & EC2 Deployment Guide](docs/DEPLOYMENT.md)
- [Backup, Restore & EC2 Teardown Guide](docs/BACKUP-RESTORE.md)
- [Local Installation Guide](docs/INSTALLATION.md)
- [User Guide (Student & Teacher)](docs/USER_GUIDE.md)
- [Super Admin Guide](docs/ADMIN_GUIDE.md)
- [Database Reference](docs/DATABASE.md)
- [Security Architecture & Limitations](docs/SECURITY.md)

---

## Attribution

- **Institution:** DY Patil Polytechnic, Ambi
- **Developed by:** Kunal Petare
