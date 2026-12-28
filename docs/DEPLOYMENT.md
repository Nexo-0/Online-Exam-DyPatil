# AWS EC2 Deployment Guide (Single-Instance Docker Compose)

**DY Patil Polytechnic, Ambi — Online Examination System**  
**Developed by Kunal Petare**

This guide deploys the application on **one AWS EC2 instance** using **Docker Compose** (PHP 8.2 + Apache + persistent MariaDB 11.4). No Kubernetes, Redis, or multi-node infrastructure is required.

---

## 1. Architecture Overview

| Service | Image | Exposure | DB Account | Purpose |
|---|---|---|---|---|
| `db` | `mariadb:11.4.4` | Internal bridge network only (**port `3306` never published**) | Root (bootstrap only) | Persistent `mariadb_data` volume |
| `app` | Built from `Dockerfile` (`php:8.2.27-apache-bookworm`) | `127.0.0.1:8080 -> 80` (behind host Nginx/Caddy TLS proxy) | Runtime (`SELECT, INSERT, UPDATE, DELETE` only) | Web application (`install.php` excluded via `.dockerignore`) |
| `migrate` (`ops` profile) | Built from `Dockerfile` | None (one-off CLI container) | Migration DDL account | Schema bootstrap, `migrate.php`, and CLI admin tools |

---

## 2. EC2 Prerequisites

- **Ubuntu 22.04/24.04 LTS** or **Amazon Linux 2023** (`t3.small` or larger recommended for 70–80 concurrent students).
- Security Group inbound rules:
  - `80/tcp` (HTTP → redirect to HTTPS)
  - `443/tcp` (HTTPS)
  - `22/tcp` (SSH — restricted to administrator / deploy IP)
  - **Never** expose `3306/tcp` or `8080/tcp`.
- Install Docker Engine + Compose plugin + Nginx + Certbot on the host.
- Dedicated deploy SSH user with minimal permissions (scoped to the app directory and Docker Compose).

---

## 3. Environment & Separated Database Accounts

Copy `.env.example` to `/opt/online-exam/.env` (`chmod 600 .env`) and fill in unique strong random secrets (never commit `.env`):

| Variable | Purpose |
|---|---|
| `OES_DB_NAME` | Target database name (e.g. `online_exam_system`) |
| `OES_DB_ROOT_PASS` | MariaDB root password (used only by `db` bootstrap & backups) |
| `OES_DB_USER` / `OES_DB_PASS` | **Runtime** account (`SELECT, INSERT, UPDATE, DELETE` ONLY) |
| `OES_DB_MIGRATION_USER` / `OES_DB_MIGRATION_PASS` | **Migration/CLI** account (DDL + DML on `OES_DB_NAME` ONLY) |
| `OES_APP_DEBUG` | Always `false` in production |
| `OES_FORCE_HTTPS` | `true` in production |
| `OES_TRUST_PROXY` | `true` behind host Nginx / Caddy / ALB TLS terminator |
| `OES_ALLOWED_HOSTS` | Comma-separated allow-list of permitted HTTP `Host` values (e.g. `staging-exam.kunalpetare.in`). Required when `OES_FORCE_HTTPS=true` (fails closed with `HTTP 500` if empty). Invalid or untrusted `Host` headers are rejected with `HTTP 400`. |
| `OES_HMAC_SECRET` | 64-hex secret: `php -r "echo bin2hex(random_bytes(32));"` |
| `OES_SUPERADMIN_EMAIL` | Optional strict allow-list email pin |

On fresh `mariadb_data` initialization, `docker/db-init/01-init-users.sh` automatically creates both separated users with strict least-privilege grants.

### Updating an Existing `.env` Without Overwriting Credentials
If an existing staging or production `.env` was created before `OES_ALLOWED_HOSTS` was added, append it safely without modifying any existing secrets:

```bash
ENV_FILE=/opt/online-exam-staging/.env
DOMAIN=staging-exam.kunalpetare.in
CUR_ALLOWED_HOSTS="$(awk -F= '/^OES_ALLOWED_HOSTS=/{val=substr($0, index($0,"=")+1); gsub(/^[[:space:]"'"'"']+|[[:space:]"'"'"']+$/, "", val); print val; exit}' "$ENV_FILE")"
if ! grep -q '^OES_ALLOWED_HOSTS=' "$ENV_FILE"; then
  printf '\nOES_ALLOWED_HOSTS=%s\n' "$DOMAIN" >> "$ENV_FILE"
elif [ -z "$CUR_ALLOWED_HOSTS" ]; then
  ENV_TMP="$(mktemp "${ENV_FILE}.XXXXXX")"
  awk -v d="$DOMAIN" '/^OES_ALLOWED_HOSTS=/{if(!done){print "OES_ALLOWED_HOSTS=" d; done=1; next}} {print}' "$ENV_FILE" > "$ENV_TMP"
  mv "$ENV_TMP" "$ENV_FILE"
fi
chmod 600 "$ENV_FILE"
docker compose --env-file "$ENV_FILE" -p oes_staging up -d --no-deps app
```

*(Never replace an existing `.env` with `.env.example`.)*

---

## 4. First-Time Fresh Deployment (Docker Compose)

```bash
cd /opt/online-exam

# 1. Start MariaDB (creates separated runtime & migration accounts automatically)
docker compose up -d db

# 2. Build app & ops images (install.php is excluded from container image)
docker compose build app migrate

# 3. Bootstrap clean base schema (zero sample quizzes) + apply & verify Migrations 001..010
docker compose --profile ops run --rm migrate php cli/init-fresh-db.php

# 4. Provision the single initial Super Admin with mandatory TOTP MFA + recovery codes
docker compose --profile ops run --rm migrate php cli/create-superadmin.php "Full Name" "admin@example.edu"

# 5. Start the web application container
docker compose up -d app
```

*(Non-Docker bare-metal Apache installs may still use `install.php` once for browser-based setup with mandatory MFA verification and `config/.installed.lock`, then immediately delete `install.php` from the public web root.)*

---

## 5. Host Reverse Proxy & HTTPS (Nginx + Certbot)

Proxy `443` → `http://127.0.0.1:8080` and pass `X-Forwarded-Proto $scheme` so `APP_TRUST_PROXY=true` detects HTTPS correctly:

```nginx
server {
    listen 80 default_server;
    server_name _;
    return 400;
}

server {
    listen 80;
    server_name exam.example.edu;
    if ($http_host !~* "^exam\.example\.edu(:80)?$") { return 400; }
    location ^~ /.well-known/acme-challenge/ {
        root /var/www/certbot;
        default_type text/plain;
        try_files $uri =404;
    }
    location / { return 301 https://exam.example.edu$request_uri; }
}

server {
    listen 443 ssl default_server;
    server_name _;
    ssl_certificate /etc/letsencrypt/live/exam.example.edu/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/exam.example.edu/privkey.pem;
    return 400;
}

server {
    listen 443 ssl;
    server_name exam.example.edu;
    ssl_certificate /etc/letsencrypt/live/exam.example.edu/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/exam.example.edu/privkey.pem;

    # Reject untrusted Host headers before ANY route (including /health.php).
    if ($http_host !~* "^exam\.example\.edu(:443)?$") { return 400; }

    location ~ ^/(config|database|includes|cli|\.git)(/|$) { deny all; }
    location ~ (^\.env|\.(sql|csv|log|env|local|lock|md|yml|yaml|bak|old|sh|bat|ps1)$) { deny all; }

    location / {
        proxy_pass http://127.0.0.1:8080;
        proxy_set_header Host exam.example.edu;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto https;
    }
}
```

Issue TLS certificate: `sudo certbot --nginx -d exam.example.edu`.

---

## 6. GitHub Actions Deployment & Required Approvals

Workflow: `.github/workflows/deploy.yml`

- **Pushes and PRs to `main` or `production`:** Run **validation checks only** (PHP lint, JS syntax, `sql_runner.php` parse check, `docker compose config`, secret scan). **They never auto-deploy.**
- **Production deployment:** Requires **both**:
  1. Manual `workflow_dispatch` with `confirm_release = DEPLOY` and an approved `release_ref` (tag or commit SHA), **and**
  2. GitHub Environment **Required Reviewers** enabled in **Settings → Environments → `production`**.

Required GitHub Secrets:

| Secret | Description |
|---|---|
| `AWS_HOST` | EC2 hostname / IP |
| `AWS_USER` | Dedicated SSH deploy user |
| `AWS_SSH_PRIVATE_KEY` | Dedicated deploy SSH private key |
| `AWS_SSH_KNOWN_HOSTS` | **Pinned** host key output from `ssh-keyscan -H <host>` (prevents TOFU MITM) |
| `AWS_APP_PATH` | `/opt/online-exam` |
| `PROD_HEALTH_URL` | `https://exam.example.edu/health.php` |

Deployment order:
1. `rsync` release files **without `--delete`** (never wipes persistent uploads, `.env`, or backups).
2. `docker compose build app migrate`.
3. `docker compose up -d db`.
4. `docker compose --profile ops run --rm migrate php database/migrations/migrate.php` (fail-fast; stops deploy on any error).
5. `docker compose up -d --no-deps app`.
6. Retries `GET /health.php` up to 6 times expecting `{"ok":true}` — fails loudly if unhealthy.

---

## 7. Post-Deployment Verification

- `GET https://exam.example.edu/health.php` → `HTTP 200 {"ok":true,"status":"healthy"}`.
- `GET https://exam.example.edu/install.php` → `HTTP 404` (excluded from image).
- Direct requests to `/config/config.php`, `/database/schema.sql`, `/includes/db.php`, `/.env`, `/*.csv`, `/README.md` → `HTTP 403`.
- Verify runtime DB user cannot run DDL (`SHOW GRANTS` shows `SELECT, INSERT, UPDATE, DELETE` only).
- Verify Student, Teacher Admin, and Super Admin (with MFA) logins and `HTTP 403` for Teacher Admin on `/superadmin/*`.

---

## 8. Backup, Restore & Rollback

### Off-Webroot Backup
```bash
sudo mkdir -p /var/backups/online-exam && sudo chmod 700 /var/backups/online-exam
docker compose exec -T db mariadb-dump --single-transaction --routines --triggers \
  -uroot -p"${OES_DB_ROOT_PASS}" "${OES_DB_NAME}" \
  > "/var/backups/online-exam/backup_$(date +%Y%m%d_%H%M%S).sql"
```

### Restore
```bash
docker compose exec -T db mariadb -uroot -p"${OES_DB_ROOT_PASS}" "${OES_DB_NAME}" \
  < /var/backups/online-exam/backup_YYYYMMDD_HHMMSS.sql
```

### Rollback
1. Re-run `workflow_dispatch` with the previous approved tag (e.g., `v1.0.0`) and `confirm_release = DEPLOY`.
2. If a migration changed schema incompatibly, restore the pre-release SQL backup above.
3. Verify `GET /health.php` returns `{"ok":true}`.
