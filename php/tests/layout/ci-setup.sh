#!/bin/bash
# CI ONLY. Prepares a fresh CI database and configuration for the subfolder layout checks and browser flows.
# Uses the RELEASE copy of the application (the host's fmb-app folder), not the repository copy.
#   MYSQL_ROOT_PASSWORD=... bash php/tests/layout/ci-setup.sh <db-name> <host-app-dir> <env-file> <log-dir> <app-origin> <base-path>
# Writes <env-file> (chmod 644; the workflow installs it for Apache). Refuses any database name not ending in _ci.
set -euo pipefail
trap 'echo "::error title=ci-setup::failed at line $LINENO: $BASH_COMMAND" >&2' ERR
DB="${1:?db}"; APP="${2:?host app dir}"; ENVF="${3:?env file}"; LOG="${4:?log dir}"; ORIGIN="${5:?origin}"; BASE="${6-}"
case "$DB" in *_ci) ;; *) echo "refusing: database name must end in _ci" >&2; exit 1;; esac
: "${MYSQL_ROOT_PASSWORD:?set MYSQL_ROOT_PASSWORD}"
REPO="$(cd "$(dirname "$0")/../../.." && pwd)"
M=(mysql -h127.0.0.1 -uroot "-p${MYSQL_ROOT_PASSWORD}")

# The log folder is created (and made writable for the web server) by the workflow; this only ensures it exists.
mkdir -p "$LOG"
cat > "$ENVF" <<CFG
DB_HOST=127.0.0.1
DB_PORT=3306
DB_NAME=${DB}
DB_USER=root
DB_PASSWORD=${MYSQL_ROOT_PASSWORD}
APP_ENCRYPTION_KEY=$(openssl rand -base64 32)
FMB_COOKIE_SECURE=false
FMB_LOG_DIR=${LOG}
FMB_BASE_PATH=${BASE}
APP_BASE_URL=${ORIGIN}
CFG
chmod 644 "$ENVF"
export FMB_ENV_FILE="$ENVF"

"${M[@]}" -e "DROP DATABASE IF EXISTS \`${DB}\`; CREATE DATABASE \`${DB}\` CHARACTER SET utf8mb4"
php "$APP/bin/migrate.php" --status
php "$APP/bin/migrate.php"
php "$APP/bin/migrate.php"

# The first administrator, through the release's own command (weak and duplicate input must still be refused).
if printf 'short\nshort\n' | php "$APP/bin/create-admin.php" --email=ops@example.test --first=Ops --last=Admin; then echo "must refuse short password"; exit 1; fi
printf 'Long-enough-password-1\nLong-enough-password-1\n' | php "$APP/bin/create-admin.php" --email=ops@example.test --first=Ops --last=Admin
if printf 'Another-long-password-2\nAnother-long-password-2\n' | php "$APP/bin/create-admin.php" --email=second@example.test --first=X --last=Y; then echo "second admin must not be created"; exit 1; fi
test "$("${M[@]}" -N "$DB" -e "SELECT COUNT(*) FROM users WHERE role='ADMIN'")" = "1"
ADMIN_ID="$("${M[@]}" -N "$DB" -e "SELECT id FROM users WHERE role='ADMIN' LIMIT 1")"
test -n "$ADMIN_ID"

# Simulated Telegram only (CI). Mock mode needs FMB_ENVIRONMENT=test, and production rejects it.
# The parity setup (FMB_SKIP_BROWSER_SEED=1) runs with Telegram unconfigured, as the original does in its parity run,
# so the Automation status panel reads "not configured" on both sides.
if [ "${FMB_SKIP_BROWSER_SEED:-0}" = "1" ]; then
cat >> "$ENVF" <<CFG
FMB_ENVIRONMENT=test
TELEGRAM_MODE=off
CFG
else
cat >> "$ENVF" <<CFG
FMB_ENVIRONMENT=test
TELEGRAM_MODE=mock
TELEGRAM_ADMIN_USER_ID=900000001
TELEGRAM_ADMIN_CHAT_ID=900000001
TELEGRAM_ADMIN_DB_USER_ID=${ADMIN_ID}
TELEGRAM_WEBHOOK_SECRET=$(openssl rand -hex 24)
CFG
fi

# Browser fixtures (CI database only) and one run of the cron command, which queues the simulated notifications.
# The visual-parity job sets FMB_SKIP_BROWSER_SEED=1: its database must hold only the parity fixture, so that the
# admin counts can be compared with the original's (the browser seed adds four pending enrollments).
if [ "${FMB_SKIP_BROWSER_SEED:-0}" != "1" ]; then
FMB_E2E_SEED=1 php "$REPO/php/tests/browser/seed.php"
php "$APP/bin/worker.php"
test "$("${M[@]}" -N "$DB" -e "SELECT COUNT(*) FROM admin_notifications WHERE status = 'MOCK_SENT'")" -ge 1
else
  echo "ci-setup: browser fixtures skipped (FMB_SKIP_BROWSER_SEED=1)"
fi
echo "ci-setup: database ${DB} ready (admin ${ADMIN_ID}, simulated Telegram)"
