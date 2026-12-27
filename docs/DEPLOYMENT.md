# AWS EC2 Deployment Guide

**DY Patil Polytechnic, Ambi — Online Examination System**  
**Developed by Kunal Petare**

This guide targets a **single AWS EC2 instance** (no Kubernetes, Redis, or multi-node cluster required).

---

## 1. Prerequisites

- AWS EC2 instance running **Ubuntu 22.04/24.04 LTS** or **Amazon Linux 2023** (recommended: `t3.small` or higher for 70–80 concurrent students).
- Security Group inbound rules:
  - `80/tcp` (HTTP — redirect to HTTPS)
  - `443/tcp` (HTTPS)
  - `22/tcp` (SSH — restricted to administrator/deploy IP)
  - **Never** expose `3306/tcp` publicly.
- Domain name pointed at the EC2 public IP (or Elastic IP) for TLS certificates.

---

## 2. Install PHP, Extensions, Database & Web Server

### Ubuntu 22.04 / 24.04 LTS (Apache + MariaDB)

```bash
sudo apt update
sudo apt install -y apache2 mariadb-server php8.2 php8.2-mysql php8.2-mbstring php8.2-xml php8.2-curl php8.2-zip openssl certbot python3-certbot-apache rsync
sudo a2enmod rewrite headers ssl
sudo systemctl enable --now apache2 mariadb
```

*(Amazon Linux 2023 equivalent: `sudo dnf install -y httpd mariadb105-server php8.2 php8.2-mysqlnd php8.2-mbstring php8.2-xml openssl rsync`.)*

---

## 3. Create Database & Least-Privilege User

```bash
sudo mysql_secure_installation
sudo mysql -u root -p
```

```sql
CREATE DATABASE online_exam_system
  DEFAULT CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

CREATE USER 'dypp_app_user'@'127.0.0.1' IDENTIFIED BY 'REPLACE_WITH_STRONG_PASSWORD';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, REFERENCES
  ON online_exam_system.* TO 'dypp_app_user'@'127.0.0.1';
FLUSH PRIVILEGES;
```

*(If running `cli/reset-fresh-db.php` or future migrations requiring additional DDL privileges, verify the user has the grants above.)*

---

## 4. Configure Application & Environment

Deploy the application code to `/var/www/online-exam` and create `/var/www/online-exam/config/config.local.php`:

```php
<?php
declare(strict_types=1);

define('DB_HOST', '127.0.0.1');
define('DB_PORT', 3306);
define('DB_NAME', 'online_exam_system');
define('DB_USER', 'dypp_app_user');
define('DB_PASS', 'REPLACE_WITH_STRONG_PASSWORD');

define('APP_DEBUG', false);
define('APP_FORCE_HTTPS', true);
define('SUPERADMIN_EMAIL', 'your-superadmin@example.edu');
define('APP_HMAC_SECRET', 'REPLACE_WITH_64_HEX_RANDOM_SECRET');
```

Alternatively, supply `OES_DB_HOST`, `OES_DB_PORT`, `OES_DB_NAME`, `OES_DB_USER`, `OES_DB_PASS`, `OES_SUPERADMIN_EMAIL`, and `OES_HMAC_SECRET` as web-server / systemd environment variables (see `.env.example`).

---

## 5. Web Server Configuration

### Apache VirtualHost

Ensure `AllowOverride All` is enabled for `/var/www/online-exam` so `.htaccess` protections apply:

```apache
<VirtualHost *:80>
    ServerName exam.example.edu
    DocumentRoot /var/www/online-exam

    <Directory /var/www/online-exam>
        AllowOverride All
        Require all granted
    </Directory>

    ErrorLog ${APACHE_LOG_DIR}/online-exam-error.log
    CustomLog ${APACHE_LOG_DIR}/online-exam-access.log combined
</VirtualHost>
```

Enable HTTPS with Certbot:

```bash
sudo certbot --apache -d exam.example.edu
```

*(If using **Nginx + PHP-FPM** instead of Apache, `.htaccess` files are ignored — explicitly add `location ~ ^/(config|database|includes|cli|\.git)(/|$) { deny all; }` and `location ~ \.(sql|csv|log|env|local|md|yml|yaml|bak|old|sh|bat|ps1)$ { deny all; }` in your server block.)*

---

## 6. File Permissions

```bash
sudo chown -R www-data:www-data /var/www/online-exam
sudo find /var/www/online-exam -type d -exec chmod 750 {} \;
sudo find /var/www/online-exam -type f -exec chmod 640 {} \;
sudo chmod 600 /var/www/online-exam/config/config.local.php
```

---

## 7. Run `install.php` (First-Time EC2 Setup Only)

1. Temporarily ensure `install.php` is present in `/var/www/online-exam/install.php` (it is intentionally excluded from automated CI/CD rsync).
2. Visit `https://exam.example.edu/install.php`.
3. Verify all readiness checks pass.
4. Create the single initial **Super Admin** account (strong 12+ char password).
5. Complete **Step 2 (TOTP MFA)** immediately and store the 8 one-time recovery codes offline.
6. Confirm `config/.installed.lock` was created.
7. **Immediately remove `install.php` from the server:**

```bash
sudo rm -f /var/www/online-exam/install.php
```

Verify that `https://exam.example.edu/install.php` returns `404` (or `403` if locked before removal).

---

## 8. CI/CD Deployment (GitHub Actions)

Workflow: `.github/workflows/deploy.yml`

Required GitHub Secrets (`production` environment with reviewer approval recommended):

| Secret | Description |
|---|---|
| `AWS_HOST` | EC2 hostname or IP |
| `AWS_USER` | SSH deploy user |
| `AWS_SSH_PRIVATE_KEY` | Dedicated SSH private key |
| `AWS_APP_PATH` | `/var/www/online-exam` |
| `PROD_HEALTH_URL` | `https://exam.example.edu/health.php` |

The workflow validates PHP syntax, checks JS syntax (`node --check assets/js/app.js`), verifies no secrets/dumps are tracked, syncs code (excluding `config/config.local.php`, `config/.hmac.key`, `config/.installed.lock`, `.env`, `uploads/`, `*.csv`, `install.php`, `backups/`), runs `php database/migrations/migrate.php`, reloads Apache, and verifies `health.php`.

---

## 9. Post-Deployment Verification

- `GET https://exam.example.edu/health.php` → `HTTP 200` with `{"ok":true,"status":"healthy"}`.
- Direct HTTP requests to `/config/config.php`, `/database/schema.sql`, `/includes/db.php`, `/.env`, `/*.csv`, `/README.md`, `/docs/DATABASE.md` → `HTTP 403`.
- Verify Student, Teacher Admin, and Super Admin sign-in flows and MFA challenge.
- Verify `Teacher Admin` receives `HTTP 403` on `/superadmin/dashboard.php`.

---

## 10. Backup & Rollback Instructions

Before every release deployment, take an off-webroot database backup:

```bash
sudo mkdir -p /var/backups/online-exam
sudo chmod 700 /var/backups/online-exam
mysqldump --single-transaction --routines --triggers -u dypp_app_user -p online_exam_system \
  > /var/backups/online-exam/pre_release_$(date +%Y%m%d_%H%M%S).sql
```

To roll back a failed release:
1. Restore the previous Git tag / commit to `/var/www/online-exam`.
2. If a schema change broke compatibility, restore the pre-release SQL dump cleanly.
3. Reload Apache (`sudo systemctl reload apache2`) and verify `/health.php`.
