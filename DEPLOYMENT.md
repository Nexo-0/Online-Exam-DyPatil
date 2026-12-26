# Production Deployment Guide — DY Patil Polytechnic, Ambi Online Examination System

## 1. Runtime Requirements
- **PHP:** `8.2+` (extensions: `pdo`, `pdo_mysql`, `mbstring`, `json`, `openssl`, `fileinfo`)
- **Database:** MariaDB `10.4+` or MySQL `8.0+` (`utf8mb4` / `utf8mb4_unicode_ci`)
- **Web Server:** Apache `2.4+` with `mod_rewrite` and `mod_headers` enabled (TLS/HTTPS terminated at Apache or AWS ALB)
- **External runtime dependencies:** None (no Composer, no Node.js)

## 2. Environment & Secrets Configuration
1. Copy `config/config.local.example.php` → `config/config.local.php` (never commit `config.local.php`).
2. Or set environment variables matching `.env.example`:
   - `OES_DB_HOST`, `OES_DB_PORT`, `OES_DB_NAME`, `OES_DB_USER`, `OES_DB_PASS`
   - `OES_HMAC_SECRET` (`php -r "echo bin2hex(random_bytes(32));"`)
   - `OES_SUPERADMIN_EMAIL` (optional strict allow-list pin)
3. Ensure `APP_DEBUG` is `false` and `APP_FORCE_HTTPS` is `true` in production.
4. Keep database backups and answer-key CSV files **outside** the public web root.
5. Delete or exclude `install.php` on every production server.

## 3. Database Setup & Safe Migrations
```bash
# On a fresh database, import database/schema.sql first, then:
php database/migrations/migrate.php
```
`migrate.php` tracks every applied SQL file in `schema_migrations`, so one-time data migrations (such as retiring the old question bank in `008_syllabus_scope.sql`) **never re-run** on subsequent deployments.

## 4. Provision the Super Admin Account (CLI Only)
```bash
php cli/create-superadmin.php
```
Then immediately sign in at `/superadmin/login.php`, open **MFA Security** (`/superadmin/mfa.php`), scan the offline SVG QR code with an authenticator app, enter the 6-digit code to activate MFA, and store the 8 single-use recovery codes offline.

## 5. GitHub Actions → AWS EC2 Deployment Setup
Workflow file: `.github/workflows/deploy.yml`

Required **GitHub Repository/Environment Secrets** (`production` environment with required reviewer approval recommended):
| Secret | Purpose |
|---|---|
| `AWS_HOST` | EC2 hostname / IP |
| `AWS_USER` | SSH deployment user |
| `AWS_SSH_PRIVATE_KEY` | Dedicated deploy SSH private key |
| `AWS_APP_PATH` | Web root on EC2 (e.g. `/var/www/online-exam`) |
| `PROD_HEALTH_URL` | Full HTTPS URL to `health.php` (e.g. `https://exam.example.edu/health.php`) |

Pipeline steps:
1. PHP `8.2` syntax lint across all `*.php` files.
2. Verify no secrets/dumps/local configs are tracked in Git.
3. Require manual confirmation (`DEPLOY`) or approved push to `production` branch.
4. Rsync code cleanly (excluding `.git`, secrets, `uploads/`, `*.csv`, `install.php`, backups).
5. Run `php database/migrations/migrate.php` (non-destructive, tracked via `schema_migrations`).
6. Reload Apache gracefully and verify `GET /health.php` returns `{"ok":true}`.

## 6. Post-Deployment Verification
- `GET /health.php` returns `HTTP 200 {"ok":true,"status":"healthy"}`.
- Direct HTTP requests to `/config/config.php`, `/database/schema.sql`, `/includes/db.php`, `/.env`, `/*.csv`, `/DEPLOYMENT.md` return `HTTP 403`.
- Verify Student, Teacher Admin, and Super Admin logins, MFA challenge, autosave, submission, and CSV export.

## 7. Independent Tester Checklist (No Super Admin Credentials Needed)
Provide Harsh with the production URL and a **Teacher Admin** + **Student** test account only:
1. Register/sign in as Student, confirm only score (`X / Y`) shows after submission (no answer keys).
2. Check tab-switch, focus-loss, fullscreen exit, reload, and offline/online warnings during an exam.
3. Refresh mid-exam — confirm question/option order, saved answers, and server timer remain exact.
4. As Teacher Admin, verify syllabus scope in **Subjects**, import a test CSV, select & lock a draft snapshot, confirm locked exam cannot be edited/tampered, test Archive vs Delete, review Incidents & Results, export 9-column CSV.
5. Verify Teacher Admin & Student receive `HTTP 403` when visiting `/superadmin/dashboard.php`, `/superadmin/corrections.php`, `/superadmin/mfa.php`.
