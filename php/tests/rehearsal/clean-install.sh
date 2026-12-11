#!/bin/bash
# Clean-install rehearsal. Runs the documented installation steps, in order, against a NEW EMPTY database:
#   settings file -> migrate --status -> migrate -> migrate again -> create-admin -> refuse a second admin
#   -> the cron command (worker) -> backfill dry run -> the state a new install must be in.
# Refuses to touch any database whose name does not end in _ci. CI only (a throwaway MariaDB service).
#   Usage: REHEARSAL_ROOT_PASSWORD=... bash php/tests/rehearsal/clean-install.sh
set -euo pipefail
APP="$(cd "$(dirname "$0")/../.." && pwd)"
PHP_BIN="${PHP_BIN:-php}"
DB_HOST="${REHEARSAL_DB_HOST:-127.0.0.1}"
DB_NAME="${REHEARSAL_DB_NAME:-fmb_rehearsal_ci}"
ROOT_PW="${REHEARSAL_ROOT_PASSWORD:?set REHEARSAL_ROOT_PASSWORD (CI service only)}"
case "$DB_NAME" in *_ci) ;; *) echo "refusing: database name must end in _ci" >&2; exit 2;; esac
ADMIN_EMAIL="ops@rehearsal.example"
ADMIN_PW="Rehearsal-password-1"

mysql_q() { mysql -N -h "$DB_HOST" -uroot -p"$ROOT_PW" "$DB_NAME" -e "$1"; }
step() { echo; echo "== $*"; }
fail() { echo "REHEARSAL FAILED: $*" >&2; exit 1; }

step "1. create an empty database"
mysql -h "$DB_HOST" -uroot -p"$ROOT_PW" -e "DROP DATABASE IF EXISTS \`$DB_NAME\`; CREATE DATABASE \`$DB_NAME\` CHARACTER SET utf8mb4;"
[ "$(mysql_q 'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')" = "0" ] || fail "database is not empty"

step "2. write the settings file (outside the repository, owner-only)"
ENVF="$(mktemp)"
chmod 600 "$ENVF"
trap 'rm -f "$ENVF"' EXIT
cat > "$ENVF" <<ENV
DB_HOST=$DB_HOST
DB_PORT=3306
DB_NAME=$DB_NAME
DB_USER=root
DB_PASSWORD=$ROOT_PW
APP_ENCRYPTION_KEY=$(openssl rand -base64 32)
FMB_COOKIE_SECURE=true
ENV
export FMB_ENV_FILE="$ENVF"
cd "$APP"

step "3. migrate --status on an empty database"
out="$($PHP_BIN bin/migrate.php --status)"; echo "$out"
echo "$out" | grep -q "Pending:" || fail "status should list pending migrations"

step "4. migrate"
out="$($PHP_BIN bin/migrate.php)"; echo "$out"
echo "$out" | grep -q "Applied:" || fail "first migrate should apply migrations"

step "5. migrate again (nothing new)"
out="$($PHP_BIN bin/migrate.php)"; echo "$out"
echo "$out" | grep -q "up to date" || fail "second migrate should change nothing"

step "6. every expected table exists"
for t in users accounts transactions cards payees bill_payees product_applications external_accounts money_requests processor_events admin_notifications telegram_actions bill_payments schema_migrations; do
  n="$(mysql_q "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = '$t'")"
  [ "$n" = "1" ] || fail "missing table $t"
  echo "  ok $t"
done
[ "$(mysql_q "SELECT COUNT(*) FROM schema_migrations WHERE version LIKE '0004%'")" = "1" ] || fail "migration 0004 not recorded"
[ "$(mysql_q "SELECT COUNT(*) FROM schema_migrations WHERE version LIKE '0005%'")" = "1" ] || fail "migration 0005 not recorded"
[ "$(mysql_q "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'users' AND column_name = 'admin_mfa_optout'")" = "1" ] || fail "users.admin_mfa_optout missing"

step "7. create the first administrator (non-interactive stdin for CI; the real command prompts)"
printf '%s\n%s\n' "$ADMIN_PW" "$ADMIN_PW" | $PHP_BIN bin/create-admin.php --email="$ADMIN_EMAIL" --first=Ada --last=Lovelace
[ "$(mysql_q "SELECT CONCAT(role, ':', enrollment_status) FROM users WHERE email = '$ADMIN_EMAIL'")" = "ADMIN:APPROVED" ] || fail "administrator not approved"
[ "$(mysql_q "SELECT COUNT(*) FROM users WHERE role = 'ADMIN'")" = "1" ] || fail "expected exactly one administrator"

step "8. a second administrator is refused"
if printf '%s\n%s\n' "$ADMIN_PW" "$ADMIN_PW" | $PHP_BIN bin/create-admin.php --email="second@rehearsal.example" --first=Two --last=Admin; then
  fail "create-admin ran a second time"
fi
[ "$(mysql_q "SELECT COUNT(*) FROM users WHERE role = 'ADMIN'")" = "1" ] || fail "second administrator was created"
echo "  refused, as documented"

step "9. the cron command runs cleanly with nothing to do (Telegram is off by default)"
$PHP_BIN bin/worker.php >"$ENVF.out" 2>&1 || { cat "$ENVF.out"; fail "worker exited non-zero"; }
cat "$ENVF.out"
grep -q "Worker finished: nothing due" "$ENVF.out" || fail "worker should report nothing due"
grep -q "processed 0" "$ENVF.out" || fail "notifications should process nothing while Telegram is off"
rm -f "$ENVF.out"

step "10. backfill dry run changes nothing"
out="$($PHP_BIN bin/backfill-history.php)"; echo "$out"
echo "$out" | grep -q "DRY RUN" || fail "backfill must default to a dry run"
[ "$(mysql_q 'SELECT COUNT(*) FROM transactions')" = "0" ] || fail "dry run wrote transactions"

step "11. the state a fresh install must be in"
[ "$(mysql_q "SELECT COUNT(*) FROM users WHERE role = 'CUSTOMER'")" = "0" ] || fail "no customers should exist yet"
[ "$(mysql_q 'SELECT COUNT(*) FROM admin_notifications')" = "0" ] || fail "no notifications should exist yet"
[ "$(mysql_q 'SELECT COUNT(*) FROM processor_events')" = "0" ] || fail "no processor events should exist yet"
echo
echo "Clean-install rehearsal passed on an empty database."
