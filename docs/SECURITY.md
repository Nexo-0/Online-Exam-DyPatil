# Security Architecture & Known Limitations

**DY Patil Polytechnic, Ambi — Online Examination System**  
**Developed by Kunal Petare**

---

## 1. Authentication & Password Storage

- Passwords hashed with `PASSWORD_ARGON2ID` when available, else `PASSWORD_BCRYPT`; verified with `password_verify()`.
- Login rate limiting (`5` attempts / `15 min` lockout) and registration rate limiting (`10` / hour per IP for shared 30-PC labs).
- Optional `SUPERADMIN_EMAIL` allow-list pin.

---

## 2. Database Privilege Separation

Two distinct database accounts are enforced in production and Docker Compose:

| Account | Env Vars | Privileges | Used By |
|---|---|---|---|
| **Runtime** (`dypp_app_user`) | `OES_DB_USER`, `OES_DB_PASS` | `SELECT, INSERT, UPDATE, DELETE` **only** | Web application container (`app`) / `db()` |
| **Migration / CLI** (`dypp_migrator`) | `OES_DB_MIGRATION_USER`, `OES_DB_MIGRATION_PASS` | `SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, REFERENCES, DROP` on app DB only | `migrate.php`, `cli/init-fresh-db.php`, `cli/reset-fresh-db.php`, `install.php` via `migration_db()` |

- MariaDB (`db`) binds only to the internal Docker network (`oes_internal`) — port `3306` is never published.
- The `app` container **never** receives root or migration credentials.

---

## 3. Session Security & Proxy Handling

- `session.use_strict_mode = 1`, `session.use_only_cookies = 1`, cookie `dypp_oes_session`, `HttpOnly`, `SameSite=Lax`, `Secure` on HTTPS.
- `4h` absolute / `45m` idle timeout; full session destruction and `Cache-Control: no-store, no-cache, private` on sensitive pages.
- `X-Forwarded-Proto: https` is trusted **only** when `APP_TRUST_PROXY=true` (`OES_TRUST_PROXY=true`).

---

## 4. CSRF, XSS, SQLi & CSV Protection

- 32-byte CSPRNG CSRF tokens checked with `hash_equals()` on forms and fetch endpoints.
- Output escaping via `e()` (`htmlspecialchars(..., ENT_QUOTES)`).
- Native PDO prepared statements (`ATTR_EMULATE_PREPARES = false`) with strict SQL mode.
- CSV formula injection mitigated via `csv_safe()`.

---

## 5. Role-Based Access Control (RBAC) & Confidentiality

- Server-side guards (`require_login()`, `require_teacher()`, `require_super_admin()`) on every route.
- Teacher Admin and Student requests to `/superadmin/*` return `HTTP 403`.
- Teacher Admin UIs never reference the Super Admin role, URLs, or correction history.

---

## 6. Mandatory MFA & Installer Hardening

- Pure-PHP RFC 6238 TOTP (6-digit, 30-second step, offline SVG QR via `includes/qrcode.php`, 8 hashed single-use recovery codes).
- `install.php` enforces **mandatory live 6-digit TOTP verification** before writing `config/.installed.lock` (no skip button).
- In Docker deployments, `install.php` is excluded from the runtime image via `.dockerignore`.
- On bare-metal installs, remove `install.php` immediately after lock creation.

---

## 7. Migration Integrity & Reset Safeguards

- `includes/sql_runner.php` parses SQL using a quote-aware state machine (no naive `explode(';')`).
- `migrate.php` stops immediately on any unexpected error, allows only explicit MySQL/MariaDB idempotent DDL codes, verifies schema invariants, and records normalized SHA-256 checksums in `schema_migrations` to detect edits to immutable migrations (`001`–`010`).
- `cli/reset-fresh-db.php` is CLI-only, uses `migration_db()`, rejects unclassified tables, verifies foreign keys, requires an existing non-empty `--backup-file` outside the web root, and requires explicit `RESET-FRESH-DB` confirmation.

---

## 8. CI/CD & Container Hardening

- `.github/workflows/deploy.yml` **never auto-deploys on push** — deployment requires manual `workflow_dispatch` (`confirm_release = DEPLOY`), GitHub `production` environment reviewer approval, pinned `AWS_SSH_KNOWN_HOSTS` (`StrictHostKeyChecking=yes`), non-destructive `rsync` (no `--delete`), fail-fast migrations, and retry health checks.
- `.htaccess` and host reverse-proxy rules block `config/`, `database/`, `includes/`, `cli/`, `.git/`, `.env*`, `*.sql`, `*.csv`, `*.lock`, `*.md`, `*.yml`, `*.yaml`, `*.bak`, `*.old`, `*.sh`, `*.bat`, `*.ps1`.
- Pinned container versions (`php:8.2.27-apache-bookworm`, `mariadb:11.4.4`), `ServerTokens Prod`, `ServerSignature Off`, `expose_php = Off`, `display_errors = Off`.

---

## 9. Examination Integrity & Known Browser Limitations

- Server-authoritative timer, persisted Fisher-Yates shuffle mapping, idempotent interruption logging (`client_event_id`), and `SELECT ... FOR UPDATE` 3-strike server-side `auto_submit`.
- Honest limitation: standard web browsers cannot physically lock tabs, block OS shortcuts (`Alt+Tab`, `Win+Tab`), prevent `Escape` from exiting fullscreen, or detect external devices. Laboratory proctoring remains essential.
