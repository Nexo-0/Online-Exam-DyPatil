# Local Installation Guide (Windows / XAMPP & Docker)

**DY Patil Polytechnic, Ambi — Online Examination System**  
**Developed by Kunal Petare**

---

## Option 1 — Windows / XAMPP (Local Development)

### 1. Prerequisites
- Windows 10/11 with **XAMPP** (PHP `8.0+`, `8.2` recommended; Apache 2.4; MariaDB 10.4+).
- Required PHP extensions: `pdo`, `pdo_mysql`, `mbstring`, `json`, `openssl`, `fileinfo`.

### 2. Place Project Files
```text
C:\xampp\htdocs\Online-Exam-DyPatil
```

### 3. Create the Empty Database
Start **Apache** and **MySQL** manually from the **XAMPP Control Panel**, then run:

```sql
CREATE DATABASE online_exam_system
  DEFAULT CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;
```

### 4. Configure Environment (`config/config.local.php`)
Copy `config/config.local.example.php` to `config/config.local.php` (gitignored; loaded **before** defaults in `config/config.php`):

```php
<?php
declare(strict_types=1);

define('DB_HOST', '127.0.0.1');
define('DB_PORT', 3306);
define('DB_NAME', 'online_exam_system');
define('DB_USER', 'root');           // For production use a SELECT/INSERT/UPDATE/DELETE-only user
define('DB_PASS', '');
define('DB_MIGRATION_USER', '');     // Optional locally; required separately in production
define('DB_MIGRATION_PASS', '');

define('APP_DEBUG', false);
define('APP_FORCE_HTTPS', false);
define('APP_TRUST_PROXY', false);
define('SUPERADMIN_EMAIL', '');
define('APP_HMAC_SECRET', 'REPLACE_WITH_64_HEX_RANDOM_SECRET');
```

Generate `APP_HMAC_SECRET`:
```powershell
C:\xampp\php\php.exe -r "echo bin2hex(random_bytes(32)) . PHP_EOL;"
```

### 5. Run Fresh Setup
- **Web Installer:** Open `http://localhost/Online-Exam-DyPatil/install.php`, complete Step 1 (clean schema + Migrations `001`–`010` + initial Super Admin with 12+ char password), and complete **mandatory Step 2 (TOTP MFA verification)** to write `config/.installed.lock`.
- **CLI Alternative:**
  ```powershell
  C:\xampp\php\php.exe cli\init-fresh-db.php
  C:\xampp\php\php.exe cli\create-superadmin.php "Full Name" "admin@example.edu"
  ```

Verify migrations anytime:
```powershell
C:\xampp\php\php.exe database\migrations\migrate.php --verify-only
```

---

## Option 2 — Local Docker Compose

```bash
cp .env.example .env
# Edit .env with strong unique passwords and a 64-hex OES_HMAC_SECRET
docker compose up -d db
docker compose build app migrate
docker compose --profile ops run --rm migrate php cli/init-fresh-db.php
docker compose --profile ops run --rm migrate php cli/create-superadmin.php "Full Name" "admin@example.edu"
docker compose up -d app
```

The app listens on `http://127.0.0.1:8080` (for local HTTP testing, set `OES_FORCE_HTTPS=false` in `.env`). MariaDB (`db`) is internal-only and never exposes port `3306`.

---

## Common Installation Errors

| Error / Symptom | Likely Cause & Fix |
|---|---|
| `Cannot connect to the configured database` | MySQL/MariaDB is stopped, credentials are wrong, or the target DB does not exist. |
| `Checksum mismatch for already-applied migration` | An immutable migration file (`001`–`010`) was modified after applying. Restore the original file and add a new migration (`011_...`). |
| `Installer Locked` (`HTTP 403`) | `config/.installed.lock` exists. Delete `install.php` after setup. |
| `Missing required PHP extensions` | Enable the extension in `php.ini` and restart Apache. |
| `Backup file must be stored OUTSIDE the application web root` | Store `mysqldump` backups in a separate directory such as `C:\xampp\backups\` or `/var/backups/online-exam/`. |
