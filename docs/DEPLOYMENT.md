# Production Deployment Guide (Docker Hub + AWS EC2)

**DY Patil Polytechnic, Ambi — Online Examination System**  
**Developed by Kunal Petare**

Simple single-instance deployment using a **private Docker Hub repository** and **immutable Git commit SHA image tags**. EC2 does **not** require a Git checkout to run the application.

---

## 1. Target Architecture

- **EC2 Instance:** `c7i-flex.xlarge` (4 vCPU, 8 GiB RAM, 40 GiB gp3 EBS)
- **OS:** Ubuntu Server 24.04 LTS
- **Reverse Proxy:** Host Nginx with Let's Encrypt HTTPS (`80`/`443` → `127.0.0.1:8080`)
- **App Container (`app`):** `php:8.2.27-apache-bookworm` (built and pushed to private Docker Hub; `install.php`, secrets, CSVs, dumps, tests, and docs excluded by `.dockerignore`)
- **Database Container (`db`):** `mariadb:11.4.4` (persistent `mariadb_data` volume; internal network only — **port `3306` never exposed publicly**)
- **Operations Profile (`migrate`):** Same app image run one-off with `--profile ops` holding DDL migration credentials
- **Security Groups:** Allow `80/tcp`, `443/tcp`, and restricted `22/tcp` (your IP only). Never expose `3306/tcp` or `8080/tcp`.
- **Logs:** Docker `json-file` log rotation (`max-size: 10m`, `max-file: 5`) configured on every service.

---

## 2. Docker Hub Repository Setup (One-Time)

1. Sign in to [Docker Hub](https://hub.docker.com/) and create a **private** repository named `online-exam-system` (full name: `YOUR_USERNAME/online-exam-system`).
2. Create an **Access Token** under **Account Settings → Personal access tokens**:
   - Developer machine token: `Read & Write`
   - EC2 server token: `Read-only` (least privilege)
3. Never hardcode or commit Docker Hub tokens, `.env`, or `.pem` files.

---

## 3. Build & Push Image (Developer Machine)

Always tag images with the immutable Git commit SHA (avoid relying on `:latest`):

```bash
# 1. Confirm clean commit on main
COMMIT_SHA="$(git rev-parse --short=12 HEAD)"
IMAGE="YOUR_USERNAME/online-exam-system:${COMMIT_SHA}"

# 2. Authenticate with your Read & Write Docker Hub access token
docker login

# 3. Build the production image
docker build -t "${IMAGE}" .

# 4. Push the immutable tag
docker push "${IMAGE}"
```

*(PowerShell equivalent: `$COMMIT_SHA = git rev-parse --short=12 HEAD; docker build -t "YOUR_USERNAME/online-exam-system:$COMMIT_SHA" .; docker push "YOUR_USERNAME/online-exam-system:$COMMIT_SHA"`.)*

---

## 4. EC2 Server Preparation (Ubuntu 24.04 LTS)

Install Docker Engine, Compose plugin, Nginx, and Certbot:

```bash
sudo apt-get update && sudo apt-get install -y ca-certificates curl nginx certbot python3-certbot-nginx
curl -fsSL https://get.docker.com | sudo sh
sudo usermod -aG docker "$USER"
# Log out and back in so docker group membership takes effect.
```

Create the application directory and copy **only** these 3 files (no Git checkout needed):

```text
/opt/online-exam/
├── docker-compose.yml
├── .env                          (mode 600, created from .env.example)
└── docker/db-init/01-init-users.sh   (mode 755, required only for fresh mariadb_data)
```

---

## 5. Environment Variables (`/opt/online-exam/.env`)

Copy `.env.example` to `/opt/online-exam/.env`, run `chmod 600 /opt/online-exam/.env`, and populate strong random values:

| Variable | Value / Notes |
|---|---|
| `OES_IMAGE` | `YOUR_USERNAME/online-exam-system:<COMMIT_SHA>` |
| `OES_APP_DEBUG` | `false` |
| `OES_FORCE_HTTPS` | `true` |
| `OES_TRUST_PROXY` | `true` (Nginx terminates TLS) |
| `APP_PORT` | `8080` (bound strictly to `127.0.0.1:8080`) |
| `OES_ALLOWED_HOSTS` | Exact allowed domain(s), comma-separated (e.g. `exam.example.edu`). **Required** when `OES_FORCE_HTTPS=true` (fails closed with `HTTP 500` if empty). |
| `OES_SUPERADMIN_EMAIL` | Optional allow-list pin for Super Admin login |
| `OES_HMAC_SECRET` | `openssl rand -hex 32` (64 hex chars) |
| `OES_DB_HOST` | `db` |
| `OES_DB_PORT` | `3306` |
| `OES_DB_NAME` | `online_exam_system` |
| `OES_DB_ROOT_PASS` | Strong random password (`openssl rand -hex 32`) |
| `OES_DB_USER` / `OES_DB_PASS` | Runtime account (`SELECT, INSERT, UPDATE, DELETE` only) |
| `OES_DB_MIGRATION_USER` / `OES_DB_MIGRATION_PASS` | Migration/CLI account (DDL + DML on `OES_DB_NAME` only) |

### Updating an Existing `.env` Safely (Without Overwriting Credentials)

```bash
ENV_FILE=/opt/online-exam/.env
DOMAIN=exam.example.edu
CUR="$(awk -F= '/^OES_ALLOWED_HOSTS=/{val=substr($0, index($0,"=")+1); gsub(/^[[:space:]"'"'"']+|[[:space:]"'"'"']+$/, "", val); print val; exit}' "$ENV_FILE")"
if ! grep -q '^OES_ALLOWED_HOSTS=' "$ENV_FILE"; then
  printf '\nOES_ALLOWED_HOSTS=%s\n' "$DOMAIN" >> "$ENV_FILE"
elif [ -z "$CUR" ]; then
  TMP="$(mktemp "${ENV_FILE}.XXXXXX")"
  awk -v d="$DOMAIN" '/^OES_ALLOWED_HOSTS=/{if(!done){print "OES_ALLOWED_HOSTS=" d; done=1; next}} {print}' "$ENV_FILE" > "$TMP"
  mv "$TMP" "$ENV_FILE"
fi
chmod 600 "$ENV_FILE"
```

---

## 6. First-Time Deployment on EC2

```bash
cd /opt/online-exam

# 1. Authenticate using the Read-only Docker Hub access token
docker login

# 2. Pull the exact immutable image
docker compose --env-file .env pull app

# 3. Start MariaDB (runs 01-init-users.sh once to create separated DB accounts)
docker compose --env-file .env up -d db
docker compose --env-file .env ps

# 4. Initialize empty schema + apply Migrations 001..012 (0 subjects, 0 units, 0 quizzes)
docker compose --env-file .env --profile ops run --rm migrate php cli/init-fresh-db.php

# 5. Create the single initial Super Admin (prompts/reads password securely, prints TOTP + recovery codes)
docker compose --env-file .env --profile ops run --rm migrate php cli/create-superadmin.php "Full Name" "admin@example.edu"

# 6. Start the web application container (never builds on EC2)
docker compose --env-file .env up -d --no-build app
```

---

## 7. Nginx HTTPS Configuration (Hardened Host Validation)

Configure `/etc/nginx/sites-available/online-exam` (symlink to `sites-enabled/`, replace `exam.example.edu`):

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
    ssl_protocols TLSv1.2 TLSv1.3;
    return 400;
}

server {
    listen 443 ssl;
    server_name exam.example.edu;
    ssl_certificate /etc/letsencrypt/live/exam.example.edu/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/exam.example.edu/privkey.pem;
    ssl_protocols TLSv1.2 TLSv1.3;
    client_max_body_size 20m;

    # Reject untrusted Host headers before ANY route (including /health.php).
    if ($http_host !~* "^exam\.example\.edu(:443)?$") { return 400; }

    location ~ ^/(config|database|includes|cli|\.git)(/|$) { deny all; }
    location ~* (^|/)\.env|\.(sql|csv|log|env|local|lock|md|yml|yaml|bak|old|sh|bat|ps1)$ { deny all; }

    location / {
        proxy_pass http://127.0.0.1:8080;
        proxy_http_version 1.1;
        proxy_set_header Host exam.example.edu;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto https;
        proxy_read_timeout 120s;
        proxy_redirect off;
    }
}
```

Obtain the certificate first via `sudo certbot certonly --webroot -w /var/www/certbot -d exam.example.edu`, then validate & reload with `sudo nginx -t && sudo systemctl reload nginx`.

---

## 8. Health Checks & Post-Deploy Verification

```bash
# Container health & port exposure (3306 must NOT be bound to host)
docker compose --env-file .env ps

# App health endpoint
curl -fsS https://exam.example.edu/health.php
# Expected: {"ok":true,"status":"healthy"}

# Verify blocked paths & invalid Host rejection
curl -s -o /dev/null -w "%{http_code}\n" https://exam.example.edu/install.php              # 404
curl -s -o /dev/null -w "%{http_code}\n" https://exam.example.edu/config/config.php        # 403
curl -s -o /dev/null -w "%{http_code}\n" --resolve exam.example.edu:443:<EC2_IP> -H "Host: evil.example.com" https://exam.example.edu/health.php  # 400
```

---

## 9. Updating to a New Release

1. **Back up the database first** — see [BACKUP-RESTORE.md](BACKUP-RESTORE.md).
2. Update `OES_IMAGE` in `/opt/online-exam/.env` to the new immutable `COMMIT_SHA` tag.
3. Pull, migrate, and restart only `app`:
   ```bash
   cd /opt/online-exam
   docker compose --env-file .env pull app
   docker compose --env-file .env --profile ops run --rm migrate php database/migrations/migrate.php
   docker compose --env-file .env up -d --no-build --no-deps app
   curl -fsS https://exam.example.edu/health.php
   ```

---

## 10. Rollback

1. Set `OES_IMAGE` in `/opt/online-exam/.env` back to the previous known-good `COMMIT_SHA` tag.
2. Pull and restart `app`:
   ```bash
   cd /opt/online-exam
   docker compose --env-file .env pull app
   docker compose --env-file .env up -d --no-build --no-deps app
   curl -fsS https://exam.example.edu/health.php
   ```
3. If an incompatible migration was applied, restore the pre-update SQL backup as documented in [BACKUP-RESTORE.md](BACKUP-RESTORE.md).
