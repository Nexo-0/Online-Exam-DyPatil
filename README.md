# DY Patil Polytechnic, Ambi — Online Examination System

Supervised MCQ-based online examination platform built for **DY Patil Polytechnic, Ambi** (Course **316313 — Emerging Trends in Computer Engineering and Information Technology**).

**Developed by Kunal Petare**

---

## Overview

The platform is designed for supervised college computer laboratories and single-server AWS EC2 hosting without Composer, Node.js, or frontend build steps. It separates three strictly enforced roles:

- **Student** — minimal 3-item navigation (`Dashboard`, `Examination`, `Account Management`), server-authoritative timer, autosave, shuffled question/option order persisted per attempt, fullscreen prompt, and 3-strike server-side integrity monitoring.
- **Teacher Admin** — subject & syllabus scope management, 3-case CSV question bank import (new / active duplicate / confirmed retired reactivation), independent exam policies with absolute passing marks, immutable snapshot locking, student management, retake handling, incident review, and simplified results + 7-column CSV export.
- **Super Admin (private console)** — separate sign-in with RFC 6238 TOTP MFA & offline SVG QR enrollment, teacher account lifecycle, global safety limits, retake overrides, isolated Test Lab (`ADMIN_TEST`), immutable audit & security logs, and HMAC-SHA256-signed post-submission answer corrections.

---

## Technology Stack

- **Backend:** PHP 8.2 (compatible with PHP 8.0+), PDO with native prepared statements
- **Database:** MariaDB 10.4+ / MySQL 8.0+ (`InnoDB`, `utf8mb4_unicode_ci`)
- **Frontend:** HTML5, CSS3, Bootstrap 5.3.3, Bootstrap Icons 1.11.3, Vanilla JavaScript, Chart.js 4.4.4 (loaded only on analytics/dashboard pages)
- **Hosting:** Apache 2.4 (`mod_rewrite`, `mod_headers`) or Nginx + PHP-FPM on a single AWS EC2 instance

---

## Requirements

- PHP `8.0+` (`8.2` recommended) with extensions: `pdo`, `pdo_mysql`, `mbstring`, `json`, `openssl`, `fileinfo`
- MySQL `8.0+` or MariaDB `10.4+`
- Apache `2.4+` (or Nginx + PHP-FPM) with TLS/HTTPS in production
- No Composer or Node.js runtime dependencies required

---

## Screenshots

> Current image files in `assets/img/screenshots/` are legacy pre-redesign captures retained temporarily in the repository. Fresh production screenshots should be captured after the clean release is installed on EC2 and approved for public display.

---

## Local Installation (Windows / XAMPP)

1. Place the project in `C:\xampp\htdocs\Online-Exam-DyPatil`.
2. Copy `config/config.local.example.php` to `config/config.local.php` and set your local DB credentials (`APP_DEBUG = false`, `APP_FORCE_HTTPS = false` for HTTP localhost).
3. Start **Apache** and **MySQL** in the XAMPP Control Panel and create an empty database (`online_exam_system`, `utf8mb4_unicode_ci`).
4. Open `http://localhost/Online-Exam-DyPatil/install.php` in your browser:
   - Step 1 runs the clean base schema (zero sample quizzes), applies Migrations `001`–`010`, and creates your single initial Super Admin account.
   - Step 2 offers immediate offline TOTP MFA enrollment and writes `config/.installed.lock`.
5. Delete `install.php` after setup (or keep it removed in production).

Full walkthrough: [docs/INSTALLATION.md](docs/INSTALLATION.md).

---

## AWS EC2 Deployment Overview (Docker Compose)

Designed for a **single AWS EC2 instance** using **Docker Compose** (`mariadb:11.4.4` internal-only + `php:8.2.27-apache-bookworm` + opt-in `ops` migration profile) with **separated runtime and migration DB accounts**.

- Pushes/PRs to `main` and `production` run **validation only** — they never auto-deploy.
- Production deployments require manual `workflow_dispatch` (`confirm_release = DEPLOY`) plus GitHub `production` environment reviewer approval.
- `install.php` is excluded from production container images via `.dockerignore`.

Full runbook: [docs/DEPLOYMENT.md](docs/DEPLOYMENT.md).

---

## Database Migrations

Apply or verify tracked migrations safely from the command line using the dedicated migration account:

```bash
php database/migrations/migrate.php
php database/migrations/migrate.php --verify-only
```

With Docker Compose:

```bash
docker compose --profile ops run --rm migrate php cli/init-fresh-db.php
docker compose --profile ops run --rm migrate php database/migrations/migrate.php
```

Migrations use a quote-aware SQL parser (`includes/sql_runner.php`), strict numeric MySQL/MariaDB error-code handling, fail-fast execution, post-migration verification, and SHA-256 checksum tracking in `schema_migrations`. See [docs/DATABASE.md](docs/DATABASE.md).

---

## Security Summary

- Argon2id (or bcrypt fallback) password hashing via `password_hash()`.
- Native PDO prepared statements (`ATTR_EMULATE_PREPARES = false`) and strict SQL mode.
- CSRF tokens validated on every state-changing form and AJAX/fetch endpoint.
- HttpOnly, SameSite=Lax, Secure (on HTTPS) session cookies with idle & absolute expiration.
- Rate limiting on logins and student self-registration.
- Role-based access control enforced server-side on every route (Super Admin role is never referenced in Teacher Admin views).
- Pure-PHP RFC 6238 TOTP MFA with offline SVG QR code (`includes/qrcode.php`) and 8 hashed one-time recovery codes.
- Server-authoritative timer, shuffle mapping, 3-strike `auto_submit`, and `SELECT ... FOR UPDATE` race protection.
- Direct HTTP access denied to `config/`, `database/`, `includes/`, `cli/`, `.env`, `*.sql`, `*.csv`, and `*.md` via `.htaccess`.

Full details and honest browser limitations: [docs/SECURITY.md](docs/SECURITY.md).

---

## Project Structure

```text
Online-Exam-DyPatil/
├── admin/                  Teacher Admin portal (subjects, exams, bank, CSV, results, incidents, retakes)
├── superadmin/             Private Super Admin console (MFA, teachers, corrections, settings, audit, Test Lab)
├── assets/                 CSS design system, vanilla JS (timer, autosave, integrity), DY Patil logo
├── cli/                    CLI-only tools (create-superadmin.php, reset-fresh-db.php)
├── config/                 config.php, config.local.example.php, .htaccess (secrets gitignored)
├── database/               Base schema.sql & versioned immutable migrations 001–010 + migrate.php
├── docs/                   Complete product, deployment, database, security & user documentation
├── includes/               Shared auth, db, security, TOTP/QR, helpers, header & footer
├── uploads/                Reserved upload directory (.htaccess protected)
├── install.php             One-time production installer (lock + delete after setup)
├── health.php              Minimal JSON health check endpoint for ALB/CI smoke tests
├── index.php               Institutional landing page
├── login.php / register.php / logout.php / profile.php
├── dashboard.php / exams.php / exam-instructions.php
├── take-exam.php / autosave-answer.php / log-interruption.php / submit-exam.php / result.php / export.php
└── .github/workflows/      GitHub Actions lint, secret-scan & EC2 deploy workflow
```

---

## Documentation

- [Installation Guide](docs/INSTALLATION.md)
- [AWS EC2 Deployment Guide](docs/DEPLOYMENT.md)
- [Student & Teacher User Guide](docs/USER_GUIDE.md)
- [Super Admin Guide](docs/ADMIN_GUIDE.md)
- [Database Schema & Reset Guide](docs/DATABASE.md)
- [Security Architecture & Limitations](docs/SECURITY.md)

---

## Attribution

- **Institution:** DY Patil Polytechnic, Ambi (institution branding and logo belong to DY Patil Polytechnic, Ambi).
- **Developed by:** Kunal Petare
