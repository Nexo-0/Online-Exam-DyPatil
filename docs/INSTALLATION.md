# Local Installation Guide (Windows / XAMPP)

**DY Patil Polytechnic, Ambi — Online Examination System**  
**Developed by Kunal Petare**

---

## 1. Prerequisites

- Windows 10/11 with **XAMPP** (PHP 8.0+ / 8.2 recommended, Apache 2.4, MariaDB 10.4+)
- Required PHP extensions (verify in `php.ini` / `php -m`):
  - `pdo`
  - `pdo_mysql`
  - `mbstring`
  - `json`
  - `openssl`
  - `fileinfo`

---

## 2. Place Project Files

Clone or copy the repository into:

```text
C:\xampp\htdocs\Online-Exam-DyPatil
```

---

## 3. Create the Empty Database

1. Start **Apache** and **MySQL** manually from the **XAMPP Control Panel**.
2. Open phpMyAdmin (`http://localhost/phpmyadmin`) or run via MySQL CLI:

```sql
CREATE DATABASE online_exam_system
  DEFAULT CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;
```

---

## 4. Environment Configuration

Create `config/config.local.php` by copying `config/config.local.example.php`:

```php
<?php
declare(strict_types=1);

define('DB_HOST', '127.0.0.1');
define('DB_PORT', 3306);
define('DB_NAME', 'online_exam_system');
define('DB_USER', 'root');
define('DB_PASS', '');

define('APP_DEBUG', false);
define('APP_FORCE_HTTPS', false); // false for local HTTP; true behind HTTPS in production

define('SUPERADMIN_EMAIL', '');
define('APP_HMAC_SECRET', 'REPLACE_WITH_64_HEX_RANDOM_SECRET');
```

Generate a secure HMAC secret from PowerShell/CLI:

```powershell
C:\xampp\php\php.exe -r "echo bin2hex(random_bytes(32)) . PHP_EOL;"
```

Never commit `config/config.local.php`, `config/.hmac.key`, or `config/.installed.lock`.

---

## 5. Run Initial Setup & Migrations

### Option A — Web Installer (Fresh Database)

1. Open `http://localhost/Online-Exam-DyPatil/install.php`.
2. Confirm every environment readiness check is green.
3. Fill in your **Super Admin** full name, email, and a strong password (minimum 12 characters with uppercase, lowercase, digit, and special character).
4. Submit to apply the clean base schema (zero sample quizzes), Migrations `001`–`010`, and Subject `316313` + its 5 official syllabus units.
5. **Step 2 (MFA):** Scan the offline SVG QR code with an authenticator app, record the 8 one-time recovery codes offline, and enter the live 6-digit code to activate MFA and write `config/.installed.lock`.
6. Delete `install.php` (or keep it removed from public web roots).

### Option B — CLI Setup

If you prefer CLI provisioning after importing schema/migrations:

```powershell
C:\xampp\php\php.exe database\migrations\migrate.php
C:\xampp\php\php.exe cli\create-superadmin.php "Your Name" "admin@example.edu"
```

---

## 6. First Login & MFA Verification

- **Super Admin Console:** `http://localhost/Online-Exam-DyPatil/superadmin/login.php`
- **Teacher Admin Portal:** `http://localhost/Online-Exam-DyPatil/admin/login.php`
- **Student Portal:** `http://localhost/Online-Exam-DyPatil/login.php`

If you skipped Step 2 MFA during install, sign in to the Super Admin Console and immediately visit **MFA Security** (`/superadmin/mfa.php`) to enroll TOTP MFA.

---

## 7. Common Installation Errors

| Error / Symptom | Likely Cause & Fix |
|---|---|
| `Cannot connect to the configured database` | MySQL is stopped, credentials in `config/config.local.php` are wrong, or the target database has not been created yet. |
| `Missing required PHP extensions` | Enable the listed extension in `C:\xampp\php\php.ini` (remove leading `;`) and restart Apache. |
| `config/ directory must be writable` | Grant write permission to the web server user on `config/` so `.installed.lock` can be created. |
| `Installer Locked` (`HTTP 403`) | `config/.installed.lock` exists. This is intentional to protect live data. |
| `Installation Already Complete` (`HTTP 403`) | All migrations and a Super Admin account already exist. Delete `install.php` and use `migrate.php` for upgrades. |
| `Invalid or expired security token` | Session cookie expired or cookies disabled. Refresh the page and retry. |
