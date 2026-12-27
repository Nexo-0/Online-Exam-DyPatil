# Security Architecture & Known Limitations

**DY Patil Polytechnic, Ambi — Online Examination System**  
**Developed by Kunal Petare**

---

## 1. Authentication & Password Storage

- Passwords hashed with `PASSWORD_ARGON2ID` when available in PHP, otherwise `PASSWORD_BCRYPT`.
- Verified exclusively with `password_verify()`.
- Login rate limiting (`LOGIN_MAX_ATTEMPTS = 5`, `LOGIN_LOCKOUT_MINUTES = 15`) and registration rate limiting (`REG_MAX_ATTEMPTS = 10` per IP per hour to accommodate shared 30-PC college labs).
- Optional strict email pin for Super Admin (`SUPERADMIN_EMAIL` / `OES_SUPERADMIN_EMAIL`).

---

## 2. Session Security & Shared-Lab Isolation

- `session.use_strict_mode = 1`, `session.use_only_cookies = 1`, distinct cookie name `dypp_oes_session`.
- Cookie flags: `HttpOnly`, `SameSite=Lax`, and `Secure` when served over HTTPS.
- Absolute timeout (`4 hours`) and idle timeout (`45 minutes`).
- Session destroyed on logout; `Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private` applied to sensitive pages to prevent back-button leakage on shared lab machines.

---

## 3. CSRF, XSS & SQL Injection Protections

- **CSRF:** 32-byte CSPRNG session token verified via `hash_equals()` on all POST forms and AJAX/fetch endpoints (`csrf_token` field or `X-CSRF-Token` header).
- **XSS:** Output escaped through `e()` (`htmlspecialchars(..., ENT_QUOTES)`).
- **SQLi:** Native PDO prepared statements (`PDO::ATTR_EMULATE_PREPARES = false`) with strict SQL mode.
- **CSV Safety:** Formula injection mitigated via `csv_safe()` on exported CSV values starting with `=`, `+`, `-`, `@`, tab, or carriage return.

---

## 4. Role-Based Access Control (RBAC) & Confidentiality

- Every protected route calls server-side guards (`require_login()`, `require_teacher()`, `require_super_admin()`).
- Unauthorized direct requests to `/superadmin/*` return `HTTP 403`.
- Teacher Admin interfaces, error messages, and flash notices never reference the existence, URLs, or privileges of the Super Admin role.

---

## 5. Multi-Factor Authentication (MFA)

- Pure-PHP RFC 6238 TOTP (6-digit, 30-second interval, ±1 drift window).
- Offline SVG QR generation (`includes/qrcode.php`) — zero external QR API calls.
- Live 6-digit verification required prior to activation.
- 8 single-use recovery codes stored only as password hashes.

---

## 6. Examination Integrity & Grading Security

- **Answer keys:** Never transmitted to student browser responses prior to permitted display (and never shown in student results).
- **Server-authoritative timer:** Deadlines are stored as `attempts.deadline_at` and enforced server-side.
- **Persisted shuffling:** Independent Fisher-Yates question & option ordering stored per attempt; refreshes never reshuffle.
- **Idempotent interruption logging:** `exam_interruptions` enforces unique `(attempt_id, client_event_id)` plus reload/departure coalescing so duplicate lifecycle events do not inflate violation counts.
- **Server-side 3-strike `auto_submit`:** Uses database transactions and `SELECT ... FOR UPDATE` row locking so concurrent requests finalize the attempt exact-once at the configured threshold, even if JavaScript is bypassed.
- **Informational events:** `network_offline` / `network_online` never increment violation counts.
- **Audited corrections:** Post-submission Super Admin corrections preserve original responses/scores and record HMAC-SHA256 signatures.

---

## 7. Deployment, Database & Installer Security

- Secrets reside only in environment variables (`OES_*`) or gitignored `config/config.local.php`.
- `.htaccess` denies HTTP access to `config/`, `database/`, `includes/`, `cli/`, `.git/`, and sensitive file extensions (`.sql`, `.csv`, `.env`, `.local`, `.log`, `.md`, `.yml`, `.yaml`, `.bak`, `.old`, `.sh`, `.bat`, `.ps1`). *(Mirror these rules explicitly when deploying behind Nginx.)*
- `install.php` validates PHP extensions and DB connectivity, refuses to drop/overwrite existing data, writes persistent `config/.installed.lock`, and returns `HTTP 403` once locked or already installed. Always delete `install.php` from production web roots after setup.
- Database backups and real question-bank CSVs must live outside the public web root.
- HTTP headers set: `X-Content-Type-Options: nosniff`, `X-Frame-Options: SAMEORIGIN`, `Referrer-Policy`, `Permissions-Policy`, and `Strict-Transport-Security` over HTTPS.

---

## 8. Known Browser Limitations (Honest Disclosure)

Browser-based monitoring improves examination supervision but **cannot**:
- Physically lock a student's browser tab or window.
- Block OS-level shortcuts (`Alt+Tab`, `Win+Tab`, `Ctrl+Alt+Del`, virtual desktops).
- Detect external devices, cameras, second monitors, or off-screen notes.
- Guarantee fullscreen remains active if the student presses `Escape` or denies permission.

Supervised computer laboratory proctoring remains essential alongside software controls.
