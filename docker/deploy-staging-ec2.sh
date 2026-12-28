#!/usr/bin/env bash
set -Eeuo pipefail

APP_DIR="/opt/online-exam-staging"
PROJECT="oes_staging"
DEPLOY_USER="ec2-user"
REPO="https://github.com/Nexo-0/Online-Exam-DyPatil.git"
DEFAULT_DOMAIN="staging-exam.kunalpetare.in"

fail() { echo "ERROR: $*" >&2; exit 1; }
trap 'rc=$?; echo "\nERROR: Setup stopped at line ${BASH_LINENO[0]:-unknown} (exit ${rc}). Review the output above; existing Docker volumes and .env were not deleted." >&2; exit "$rc"' ERR

[[ $EUID -eq 0 ]] || fail "Run as root: sudo -i, then run this script."
[[ -r /etc/os-release ]] || fail "Cannot identify operating system."
. /etc/os-release
[[ "${ID:-}" == "amzn" && "${VERSION_ID:-}" == 2023* ]] || fail "This script is for Amazon Linux 2023 only."
[[ "$(uname -m)" == "x86_64" ]] || fail "This script currently expects x86_64 EC2 (c7i-flex.large)."
id "$DEPLOY_USER" >/dev/null 2>&1 || fail "Expected Amazon Linux user '$DEPLOY_USER' was not found."

printf '\n=== DY Patil Online Exam: staging deployment ===\n'
printf 'Repository: %s (main branch)\n' "$REPO"
printf 'Install path: %s\n' "$APP_DIR"
printf 'Compose project: %s\n\n' "$PROJECT"

read -r -p "Staging domain [${DEFAULT_DOMAIN}]: " DOMAIN
DOMAIN="${DOMAIN:-$DEFAULT_DOMAIN}"
[[ "$DOMAIN" =~ ^[A-Za-z0-9.-]+\.[A-Za-z]{2,}$ ]] || fail "Invalid domain name: $DOMAIN"

read -r -p "Email for Let's Encrypt certificate and expiry notices: " LE_EMAIL
[[ "$LE_EMAIL" =~ ^[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}$ ]] || fail "Enter a valid email address."

printf '\n[1/9] Updating Amazon Linux and installing packages...\n'
dnf update -y
dnf install -y docker nginx git rsync curl jq openssl certbot python3-certbot-nginx

printf '\n[2/9] Installing Docker Compose plugin...\n'
install -d -m 0755 /usr/local/lib/docker/cli-plugins
COMPOSE_TMP="$(mktemp)"
cleanup() { rm -f "${COMPOSE_TMP:-}"; }
trap cleanup EXIT
curl -fL --retry 3 --retry-delay 2 \
  "https://github.com/docker/compose/releases/download/v5.6.0/docker-compose-linux-x86_64" \
  -o "$COMPOSE_TMP"
install -m 0755 "$COMPOSE_TMP" /usr/local/lib/docker/cli-plugins/docker-compose
rm -f "$COMPOSE_TMP"
trap - EXIT

printf '\n[3/9] Enabling Docker and Nginx...\n'
systemctl enable --now docker
systemctl enable --now nginx
usermod -aG docker "$DEPLOY_USER"

printf '\n[4/9] Cloning the merged main branch...\n'
if [[ -d "$APP_DIR/.git" ]]; then
  git -C "$APP_DIR" remote set-url origin "$REPO"
  git -C "$APP_DIR" fetch --depth 1 origin main
  git -C "$APP_DIR" checkout -B main FETCH_HEAD
elif [[ -d "$APP_DIR" ]] && [[ -n "$(find "$APP_DIR" -mindepth 1 -maxdepth 1 -print -quit 2>/dev/null)" ]]; then
  fail "$APP_DIR already exists and is not an empty Git checkout. Inspect it; this script will not overwrite it."
else
  mkdir -p "$(dirname "$APP_DIR")"
  git clone --depth 1 --branch main --single-branch "$REPO" "$APP_DIR"
fi

printf '\n[5/9] Creating staging-only environment file...\n'
if [[ ! -f "$APP_DIR/.env" ]]; then
  umask 077
  DB_ROOT_PASS="$(openssl rand -hex 32)"
  DB_APP_PASS="$(openssl rand -hex 32)"
  DB_MIGRATION_PASS="$(openssl rand -hex 32)"
  HMAC_SECRET="$(openssl rand -hex 32)"
  cat > "$APP_DIR/.env" <<EOF
OES_APP_DEBUG=false
OES_FORCE_HTTPS=true
OES_TRUST_PROXY=true
APP_PORT=8080
OES_ALLOWED_HOSTS=${DOMAIN}
OES_SUPERADMIN_EMAIL=
OES_HMAC_SECRET=${HMAC_SECRET}
OES_DB_HOST=db
OES_DB_PORT=3306
OES_DB_NAME=online_exam_system
OES_DB_ROOT_PASS=${DB_ROOT_PASS}
OES_DB_USER=dypp_app_user
OES_DB_PASS=${DB_APP_PASS}
OES_DB_MIGRATION_USER=dypp_migrator
OES_DB_MIGRATION_PASS=${DB_MIGRATION_PASS}
EOF
  chmod 600 "$APP_DIR/.env"
  chown "$DEPLOY_USER":"$DEPLOY_USER" "$APP_DIR/.env"
  echo "Created fresh, random staging database credentials in $APP_DIR/.env"
else
  echo "Existing .env found; preserving all existing credentials and settings."
  CUR_ALLOWED_HOSTS="$(awk -F= '/^OES_ALLOWED_HOSTS=/{val=substr($0, index($0,"=")+1); gsub(/^[[:space:]"'"'"']+|[[:space:]"'"'"']+$/, "", val); print val; exit}' "$APP_DIR/.env")"
  if ! grep -q '^OES_ALLOWED_HOSTS=' "$APP_DIR/.env"; then
    printf '\nOES_ALLOWED_HOSTS=%s\n' "$DOMAIN" >> "$APP_DIR/.env"
    echo "Added missing OES_ALLOWED_HOSTS=${DOMAIN} to existing $APP_DIR/.env."
  elif [[ -z "$CUR_ALLOWED_HOSTS" ]]; then
    ENV_TMP="$(mktemp "$APP_DIR/.env.XXXXXX")"
    awk -v d="$DOMAIN" '/^OES_ALLOWED_HOSTS=/{if(!done){print "OES_ALLOWED_HOSTS=" d; done=1; next}} {print}' "$APP_DIR/.env" > "$ENV_TMP"
    mv "$ENV_TMP" "$APP_DIR/.env"
    echo "Populated empty OES_ALLOWED_HOSTS=${DOMAIN} in existing $APP_DIR/.env."
  else
    echo "Preserving existing non-empty OES_ALLOWED_HOSTS in $APP_DIR/.env."
  fi
  chmod 600 "$APP_DIR/.env"
fi

# Make the source tree writable by ec2-user for the isolated GitHub staging workflow.
chown -R "$DEPLOY_USER":"$DEPLOY_USER" "$APP_DIR"
chmod 750 "$APP_DIR"
chmod 600 "$APP_DIR/.env"

printf '\n[6/9] Validating Compose and starting the isolated MariaDB...\n'
cd "$APP_DIR"
docker compose --env-file .env -p "$PROJECT" config -q
docker compose --env-file .env -p "$PROJECT" up -d db
DB_CID="$(docker compose --env-file .env -p "$PROJECT" ps -q db)"
[[ -n "$DB_CID" ]] || fail "MariaDB container was not created."
for attempt in $(seq 1 60); do
  DB_HEALTH="$(docker inspect --format '{{.State.Health.Status}}' "$DB_CID" 2>/dev/null || true)"
  [[ "$DB_HEALTH" == "healthy" ]] && break
  [[ "$DB_HEALTH" == "unhealthy" ]] && fail "MariaDB health check reports unhealthy. Check: docker compose -p $PROJECT logs db"
  sleep 5
done
[[ "${DB_HEALTH:-}" == "healthy" ]] || fail "MariaDB did not become healthy within 5 minutes. Check: docker compose -p $PROJECT logs db"

printf '\nBuilding PHP application and one-off migration image...\n'
docker compose --env-file .env -p "$PROJECT" build app migrate

printf '\nBootstrapping the empty staging schema and applying migrations...\n'
docker compose --env-file .env -p "$PROJECT" --profile ops run --rm migrate php cli/init-fresh-db.php

# Do not rotate an existing Super Admin's password, TOTP secret, or recovery codes on reruns.
ADMIN_COUNT="$(docker compose --env-file .env -p "$PROJECT" exec -T db sh -lc 'MYSQL_PWD="$MARIADB_ROOT_PASSWORD" mariadb --batch --skip-column-names -uroot "$MARIADB_DATABASE" -e "SELECT COUNT(*) FROM users WHERE role=0x73757065725f61646d696e;"')"
if [[ "$ADMIN_COUNT" == "0" ]]; then
  printf '\nNo Super Admin exists. Create the initial Kunal-controlled Super Admin account.\n'
  read -r -p "Super Admin full name: " SA_NAME
  read -r -p "Super Admin email: " SA_EMAIL
  [[ -n "$SA_NAME" && "$SA_EMAIL" =~ ^[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}$ ]] || fail "Invalid Super Admin name or email."
  read -r -s -p "Super Admin password (12+ chars, upper/lower/digit/symbol): " SA_PASS; echo
  read -r -s -p "Confirm password: " SA_PASS_CONFIRM; echo
  [[ "$SA_PASS" == "$SA_PASS_CONFIRM" ]] || fail "Passwords did not match."
  ((${#SA_PASS} >= 12)) || fail "Password must be at least 12 characters."
  [[ "$SA_PASS" =~ [A-Z] && "$SA_PASS" =~ [a-z] && "$SA_PASS" =~ [0-9] && "$SA_PASS" =~ [^A-Za-z0-9] ]] || fail "Password needs uppercase, lowercase, number and special character."

  SA_EMAIL="${SA_EMAIL,,}"
  # Pin the new Super Admin email for the application.
  sed -i "s/^OES_SUPERADMIN_EMAIL=.*/OES_SUPERADMIN_EMAIL=${SA_EMAIL}/" "$APP_DIR/.env"
  chmod 600 "$APP_DIR/.env"
  printf '%s\n' "$SA_PASS" | docker compose --env-file .env -p "$PROJECT" --profile ops run --rm -T migrate php cli/create-superadmin.php "$SA_NAME" "$SA_EMAIL"
  unset SA_PASS SA_PASS_CONFIRM
else
  echo "A Super Admin already exists; leaving its password, MFA secret, and recovery codes unchanged."
fi

printf '\nStarting the web application container...\n'
docker compose --env-file .env -p "$PROJECT" up -d app

printf '\nChecking local application health...\n'
for attempt in $(seq 1 20); do
  if curl -fsS --max-time 5 http://127.0.0.1:8080/health.php | grep -q '"ok":true'; then
    echo "Application health check passed."
    break
  fi
  [[ "$attempt" -eq 20 ]] && fail "App health check failed. Run: docker compose -p $PROJECT logs app"
  sleep 3
done

printf '\n[7/9] Preparing Nginx and ACME challenge directory...\n'
mkdir -p /var/www/certbot/.well-known/acme-challenge
chmod 755 /var/www/certbot
if [[ -f /etc/nginx/conf.d/default.conf ]]; then
  mv /etc/nginx/conf.d/default.conf "/etc/nginx/conf.d/default.conf.disabled.$(date +%s)"
fi

DOMAIN_RE="${DOMAIN//./\\.}"

# Keep the app unavailable over plain HTTP until a valid TLS certificate is issued.
cat > /etc/nginx/conf.d/oes-staging.conf <<EOF
server {
    listen 80 default_server;
    server_name _;
    return 400;
}

server {
    listen 80;
    server_name ${DOMAIN};
    if (\$http_host !~* "^${DOMAIN_RE}(:80)?\$") { return 400; }
    location ^~ /.well-known/acme-challenge/ {
        root /var/www/certbot;
        default_type text/plain;
        try_files \$uri =404;
    }
    location / { return 503; }
}
EOF
nginx -t
systemctl reload nginx

printf '\n[8/9] Verifying DNS before requesting HTTPS certificate...\n'
IMDS_TOKEN="$(curl -fsS --connect-timeout 3 -X PUT -H 'X-aws-ec2-metadata-token-ttl-seconds: 60' http://169.254.169.254/latest/api/token)"
PUBLIC_IP="$(curl -fsS --connect-timeout 3 -H "X-aws-ec2-metadata-token: ${IMDS_TOKEN}" http://169.254.169.254/latest/meta-data/public-ipv4)"
DNS_IPS="$(getent ahostsv4 "$DOMAIN" | awk '{print $1}' | sort -u | tr '\n' ' ')"
echo "EC2 public IPv4: ${PUBLIC_IP}"
echo "Domain IPv4:     ${DNS_IPS:-not resolving}"

if ! getent ahostsv4 "$DOMAIN" | awk '{print $1}' | grep -Fxq "$PUBLIC_IP"; then
  cat <<EOF

DNS IS NOT POINTING TO THIS EC2 INSTANCE YET.
The application and database are deployed, but public web access is intentionally held at HTTP 503 until HTTPS is ready.

In GoDaddy DNS, create/update:
  Type: A
  Name: staging-exam (or the host part of ${DOMAIN})
  Value: ${PUBLIC_IP}
  TTL: 600 seconds (or the lowest available)

After DNS resolves to ${PUBLIC_IP}, run this same script again to finish HTTPS setup.
EOF
  exit 0
fi

certbot certonly --webroot -w /var/www/certbot -d "$DOMAIN" \
  --email "$LE_EMAIL" --agree-tos --non-interactive --no-eff-email

printf '\n[9/9] Enabling HTTPS reverse proxy and certificate renewal...\n'
cat > /etc/nginx/conf.d/oes-staging.conf <<EOF
server {
    listen 80 default_server;
    server_name _;
    return 400;
}

server {
    listen 80;
    server_name ${DOMAIN};
    if (\$http_host !~* "^${DOMAIN_RE}(:80)?\$") { return 400; }
    location ^~ /.well-known/acme-challenge/ {
        root /var/www/certbot;
        default_type text/plain;
        try_files \$uri =404;
    }
    location / { return 301 https://${DOMAIN}\$request_uri; }
}

server {
    listen 443 ssl default_server;
    server_name _;
    ssl_certificate /etc/letsencrypt/live/${DOMAIN}/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/${DOMAIN}/privkey.pem;
    ssl_protocols TLSv1.2 TLSv1.3;
    return 400;
}

server {
    listen 443 ssl;
    server_name ${DOMAIN};
    ssl_certificate /etc/letsencrypt/live/${DOMAIN}/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/${DOMAIN}/privkey.pem;
    ssl_protocols TLSv1.2 TLSv1.3;
    ssl_session_cache shared:SSL:10m;
    ssl_session_timeout 1d;
    client_max_body_size 20m;

    # Validate Host header at the reverse-proxy layer before ANY route (including /health.php).
    if (\$http_host !~* "^${DOMAIN_RE}(:443)?\$") { return 400; }

    location ~ ^/(config|database|includes|cli|\\.git)(/|\$) { deny all; }
    location ~* (^|/)\\.env|\\.(sql|csv|log|env|local|lock|md|yml|yaml|bak|old|sh|bat|ps1)\$ { deny all; }

    location / {
        proxy_pass http://127.0.0.1:8080;
        proxy_http_version 1.1;
        proxy_set_header Host ${DOMAIN};
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto https;
        proxy_read_timeout 120s;
        proxy_redirect off;
    }
}
EOF
nginx -t
systemctl reload nginx

if systemctl list-unit-files certbot-renew.timer --no-legend 2>/dev/null | grep -q certbot-renew.timer; then
  systemctl enable --now certbot-renew.timer
else
  cat > /etc/systemd/system/oes-certbot-renew.service <<'EOF'
[Unit]
Description=Renew Let's Encrypt certificates
[Service]
Type=oneshot
ExecStart=/usr/bin/certbot renew --quiet
EOF
  cat > /etc/systemd/system/oes-certbot-renew.timer <<'EOF'
[Unit]
Description=Twice-daily Let's Encrypt certificate renewal check
[Timer]
OnCalendar=*-*-* 03,15:00:00
Persistent=true
[Install]
WantedBy=timers.target
EOF
  systemctl daemon-reload
  systemctl enable --now oes-certbot-renew.timer
fi

if curl -kfsS --resolve "${DOMAIN}:443:127.0.0.1" "https://${DOMAIN}/health.php" | grep -q '"ok":true'; then
  echo "HTTPS application health check passed."
else
  fail "HTTPS health check failed. Inspect: docker compose -p $PROJECT logs app; journalctl -u nginx"
fi

chown -R "$DEPLOY_USER":"$DEPLOY_USER" "$APP_DIR"
chmod 750 "$APP_DIR"
chmod 600 "$APP_DIR/.env"

cat <<EOF

============================================================
STAGING DEPLOYMENT COMPLETE
============================================================
URL:             https://${DOMAIN}
Health:          https://${DOMAIN}/health.php
EC2 public IPv4: ${PUBLIC_IP}
App directory:   ${APP_DIR}
Compose project: ${PROJECT}
SSH deploy user: ${DEPLOY_USER}

Docker Compose is installed. No Docker Hub login was required.
MariaDB is private to the Docker network; the app listens only on 127.0.0.1:8080.
The staging database was initialized from the repository's fresh schema and migrations.

IMPORTANT:
- Save the Super Admin TOTP secret and one-time recovery codes printed during account creation.
- Do not send the EC2 .pem key to Harsh. He only needs the HTTPS website and his Teacher Admin account.
- GitHub Actions staging secrets can be configured next for future deployments.
- This EC2 uses Nginx + Let's Encrypt directly; no AWS Load Balancer is required.
============================================================
EOF
