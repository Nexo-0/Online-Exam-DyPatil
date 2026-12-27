#!/usr/bin/env bash
# Creates separated MariaDB users once when a fresh mariadb_data volume initializes:
#   1) Runtime web user  -> SELECT, INSERT, UPDATE, DELETE ONLY (zero DDL)
#   2) Migration/CLI user -> DDL + DML on the application database ONLY
set -euo pipefail

# Pure-bash SQL string escaping: escapes backslashes first, then single quotes.
# Avoids putting passwords into external command arguments (e.g. sed/ps).
escape_sql_str() {
  local s="$1"
  s="${s//\\/\\\\}"
  s="${s//\'/\'\'}"
  printf '%s' "$s"
}

DB_ESC="${MARIADB_DATABASE//\`/\`\`}"
RT_USER_ESC="$(escape_sql_str "${OES_DB_USER}")"
RT_PASS_ESC="$(escape_sql_str "${OES_DB_PASS}")"
MIG_USER_ESC="$(escape_sql_str "${OES_DB_MIGRATION_USER}")"
MIG_PASS_ESC="$(escape_sql_str "${OES_DB_MIGRATION_PASS}")"

# Pass root password via MYSQL_PWD scoped to this command only (not in argv).
MYSQL_PWD="${MARIADB_ROOT_PASSWORD}" mariadb --protocol=socket -uroot <<EOSQL
CREATE USER IF NOT EXISTS '${RT_USER_ESC}'@'%' IDENTIFIED BY '${RT_PASS_ESC}';
REVOKE ALL PRIVILEGES, GRANT OPTION FROM '${RT_USER_ESC}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE ON \`${DB_ESC}\`.* TO '${RT_USER_ESC}'@'%';

CREATE USER IF NOT EXISTS '${MIG_USER_ESC}'@'%' IDENTIFIED BY '${MIG_PASS_ESC}';
REVOKE ALL PRIVILEGES, GRANT OPTION FROM '${MIG_USER_ESC}'@'%';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, REFERENCES, DROP ON \`${DB_ESC}\`.* TO '${MIG_USER_ESC}'@'%';

FLUSH PRIVILEGES;
EOSQL
