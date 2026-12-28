# Security Audit — Local Code & Runtime Assessment

> **Status Update (2026-12-28):** **BUG-SEC-01** (`require_teacher()` real `403` + MFA/pin guard), **BUG-SEC-02** (`validate_http_host()` + `APP_ALLOWED_HOSTS`), **BUG-Q-01** (`attempts > 0` guard), and **BUG-EXAM-02** (`users FOR UPDATE` start lock) are **FIXED and tested** on branch `fix/question-bank-qa`.

**Scope:** Local codebase (`deployment` branch, `cbf511a`) and local Apache/MariaDB configuration. No external systems tested.

---

## 1. Confirmed Controls (PASS)

| Control | Status | Evidence |
|---|---|---|
| SQL Injection protection | **PASS** | Native PDO prepared statements (`ATTR_EMULATE_PREPARES = false`). Zero unsafe user-input interpolation in `->query()` across all 60 PHP files. |
| CSRF protection | **PASS** | Every POST handler in all 60 PHP files invokes `verify_csrf()`. |
| Password hashing | **PASS** | `PASSWORD_ARGON2ID` (with bcrypt fallback) and `password_verify()`. |
| Answer-key & explanation non-leakage | **PASS** | `take-exam.php` and `autosave-answer.php` never query or send `is_correct`. `result.php` executes `exit;` at line 171 for students before any answer-key/explanation query runs. |
| Super Admin confidentiality | **PASS** | Zero visible Super Admin references in `admin/*.php` HTML/messages (`admin/login.php:13` only redirects an already-signed-in Super Admin server-side). |
| Server-side 3-strike `auto_submit` | **PASS** | `log-interruption.php` uses `SELECT ... FOR UPDATE`, idempotent `client_event_id`, departure coalescing, and shared `finalize_exam_attempt()`. |
| CSV formula injection | **PASS** | `csv_safe()` neutralizes `=`, `+`, `-`, `@`, `\t`, `\r` prefixes on export. |
| HTTP file/path blocking | **PASS** | `.htaccess` blocks `config/`, `database/`, `includes/`, `cli/`, `docker/`, `.git/`, `Dockerfile`, `.dockerignore`, `.env*`, `*.sql`, `*.csv`, `*.lock`, `*.md`, `*.yml`, `*.sh`, and deduplicates `X-Content-Type-Options: nosniff`. |
| Session security & shared-lab isolation | **PASS** | `use_strict_mode`, `use_only_cookies`, `HttpOnly`, `SameSite=Lax`, `Secure` on HTTPS, idle/absolute timeouts, `no-cache` headers, `Clear-Site-Data` on logout. |
| Database privilege separation (Docker) | **PASS** | Runtime user limited to `SELECT, INSERT, UPDATE, DELETE`; migration user isolated in `ops` profile. |
| Error exposure | **PASS** | `config/config.php` forces `display_errors = 0` when `APP_DEBUG = false`, overriding XAMPP `php.ini` (`display_errors = 1`). |

---

## 2. Security Findings & Hardening Recommendations

| ID | Severity | Location | Issue & Recommended Fix |
|---|---|---|---|
| **BUG-SEC-01** | **Medium** | `includes/auth.php:163-171` | `require_teacher()` sets `http_response_code(403)` then calls `redirect()` (overwriting status to `302`). Also allows Super Admin access with comment *"read-only"* but full write rights, without checking `super_admin_mfa_ok`. Fix: return `403` JSON/HTML directly for unauthorized roles and verify `super_admin_mfa_ok` when `mfa_enabled = 1`. |
| **BUG-EXAM-02** | **Medium** | `take-exam.php:104` | Starting an attempt lacks a `SELECT ... FOR UPDATE` check on `(user_id, quiz_id)`, allowing a rapid double-click to briefly create two `in_progress` attempts. Fix: wrap start check + `INSERT` in a transaction with a lock on the user/quiz pair. |
| **BUG-Q-01** | **Medium** | `admin/questions.php:39` | POST mutation guard checks `is_published`/`is_locked_snapshot`, but not `attempts > 0` as defense-in-depth. Add `attempt_count > 0` check on mutations. |
| **BUG-SEC-02** | **Low** | `includes/auth.php:248` | `base_url()` uses `$_SERVER['HTTP_HOST']` directly without an allow-list. Configure trusted host/canonical URL in production and enforce it inside `base_url()`. |
| **SEC-NOTE-01** | **Info** | Browser limitation | Standard web browsers cannot physically lock tabs, block OS shortcuts (`Alt+Tab`, `Win+Tab`), prevent `Escape` exiting fullscreen, or detect external devices. Supervised lab proctoring remains required. |
