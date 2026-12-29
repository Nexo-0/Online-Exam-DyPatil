# Backup, Restore & EC2 Teardown Guide

**DY Patil Polytechnic, Ambi — Online Examination System**  
**Developed by Kunal Petare**

Always keep backups **outside the web root** (`/var/backups/online-exam`, mode `700`) and copy verified archives off the EC2 instance after every examination.

---

## 1. Complete Database Backup (MariaDB 11.4)

```bash
cd /opt/online-exam
sudo install -d -m 700 /var/backups/online-exam
TS="$(date -u +%Y%m%d_%H%M%S)"
BACKUP_SQL="/var/backups/online-exam/oes_db_${TS}.sql.gz"

set -a; source .env; set +a
docker compose --env-file .env exec -T db \
  sh -lc 'MYSQL_PWD="$MARIADB_ROOT_PASSWORD" mariadb-dump --single-transaction --routines --triggers -uroot "$MARIADB_DATABASE"' \
  | gzip -9 > "${BACKUP_SQL}"
chmod 600 "${BACKUP_SQL}"
ls -lh "${BACKUP_SQL}"
```

*(For local Windows/XAMPP: `& C:\xampp\mysql\bin\mysqldump.exe -u root --single-transaction --routines --triggers online_exam_system > C:\xampp\backups\online_exam_system_YYYYMMDD_HHMMSS.sql`.)*

---

## 2. Examination CSV Exports

Before finalizing or tearing down an exam server, download official result CSVs from **Teacher Admin → Results & Attempts → Export CSV** for each examination:

- All candidates (`results_csv`)
- Passing only (`result=pass`)
- Failing only (`result=fail`)

*(Ordinary Teacher CSV exports contain no passwords, answer keys, correction justifications, audit logs, HMAC signatures, or `ADMIN_TEST` runs.)*

---

## 3. Uploaded Files Backup (if applicable)

The `uploads_data` Docker volume is mounted at `/var/www/html/uploads`. Back it up as a compressed tar archive:

```bash
UPLOADS_TAR="/var/backups/online-exam/oes_uploads_${TS}.tar.gz"
docker compose --env-file .env exec -T app tar -czf - -C /var/www/html uploads > "${UPLOADS_TAR}"
chmod 600 "${UPLOADS_TAR}"
ls -lh "${UPLOADS_TAR}"
```

*(Also keep a separate encrypted copy of `/opt/online-exam/.env` — especially `OES_HMAC_SECRET` — in your password manager so audit signatures remain verifiable.)*

---

## 4. SHA-256 Verification

Generate checksums immediately after creating backups:

```bash
cd /var/backups/online-exam
sha256sum "oes_db_${TS}.sql.gz" "oes_uploads_${TS}.tar.gz" > "SHA256SUMS_${TS}.txt"
cat "SHA256SUMS_${TS}.txt"

# Verify integrity later (on EC2 or locally)
sha256sum -c "SHA256SUMS_${TS}.txt"
```

---

## 5. Downloading Backups Locally

From your Windows PowerShell terminal:

```powershell
$KEY = "$env:USERPROFILE\Downloads\Online-Exam.pem"
$EC2 = "ubuntu@<EC2_PUBLIC_IP_OR_HOST>"
New-Item -ItemType Directory -Force -Path "$env:USERPROFILE\OES-Backups" | Out-Null

scp -i $KEY "${EC2}:/var/backups/online-exam/oes_db_*.sql.gz" "$env:USERPROFILE\OES-Backups\"
scp -i $KEY "${EC2}:/var/backups/online-exam/oes_uploads_*.tar.gz" "$env:USERPROFILE\OES-Backups\"
scp -i $KEY "${EC2}:/var/backups/online-exam/SHA256SUMS_*.txt" "$env:USERPROFILE\OES-Backups\"

# Verify checksums on Windows
Get-FileHash "$env:USERPROFILE\OES-Backups\oes_db_*.sql.gz" -Algorithm SHA256
```

Compare every printed hash against the corresponding line in `SHA256SUMS_*.txt` before trusting the backup or terminating EC2.

---

## 6. Database Restoration

### Restore into a Fresh/Disposable Test DB (Recommended Rehearsal)

```bash
cd /opt/online-exam
set -a; source .env; set +a
gunzip -c /var/backups/online-exam/oes_db_YYYYMMDD_HHMMSS.sql.gz \
  | docker compose --env-file .env exec -T db \
    sh -lc 'MYSQL_PWD="$MARIADB_ROOT_PASSWORD" mariadb -uroot "$MARIADB_DATABASE"'

# Verify row counts & migration ledger
docker compose --env-file .env exec -T db \
  sh -lc 'MYSQL_PWD="$MARIADB_ROOT_PASSWORD" mariadb -uroot "$MARIADB_DATABASE" -e "SELECT filename, applied_at FROM schema_migrations ORDER BY filename; SELECT COUNT(*) AS users FROM users; SELECT COUNT(*) AS quizzes FROM quizzes; SELECT COUNT(*) AS attempts FROM attempts;"'

# Restart app if needed & check health
docker compose --env-file .env restart app
curl -fsS https://exam.example.edu/health.php
```

### Restore Uploaded Files Volume

```bash
docker compose --env-file .env exec -T app tar -xzf - -C /var/www/html < /var/backups/online-exam/oes_uploads_YYYYMMDD_HHMMSS.tar.gz
docker compose --env-file .env exec -T app chown -R www-data:www-data /var/www/html/uploads
```

---

## 7. Final EC2 Teardown Procedure (After Exam Completion)

1. Confirm all exam results CSVs are downloaded and approved by faculty.
2. Take final DB + uploads backups (Sections 1–3) and download them locally (Section 5).
3. Verify SHA-256 checksums locally **and** confirm at least one restore test succeeds on a disposable database.
4. Stop the application cleanly (never skip step 3):
   ```bash
   cd /opt/online-exam
   docker compose --env-file .env down
   ```
   *(Add `-v` only after you have triple-checked your off-instance backups, since `-v` permanently deletes `mariadb_data` and `uploads_data`.)*
5. Remove sensitive credentials from the instance (`rm -f /opt/online-exam/.env`), revoke the EC2 read-only Docker Hub access token, and terminate the EC2 instance + release any Elastic IP / DNS record in the AWS Console so ongoing charges stop.
