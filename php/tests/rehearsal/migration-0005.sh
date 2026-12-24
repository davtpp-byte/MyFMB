#!/bin/bash
# Migration 0005 rehearsal on a DISPOSABLE copy of the four-migration schema (CI service only).
#   1. a new empty database; the app tree is copied with 0005 removed, so the real migrator builds the 0001-0004 schema
#   2. existing accounts are inserted in the states the host has (customer, pending, enrolled and incomplete admins)
#   3. a snapshot of every existing account column and of the administrator rule is taken
#   4. the full tree (with 0005) is migrated with the real migrator; 0005 is recorded once
#   5. the snapshot is identical, the new column defaults to 0 for every row, and the administrator counts are unchanged
#   6. running the migrator again changes nothing
# Refuses any database whose name does not end in _ci. Never touches a host.
#   Usage: REHEARSAL_ROOT_PASSWORD=... bash php/tests/rehearsal/migration-0005.sh
set -euo pipefail
APP="$(cd "$(dirname "$0")/../.." && pwd)"
PHP_BIN="${PHP_BIN:-php}"
DB_HOST="${REHEARSAL_DB_HOST:-127.0.0.1}"
DB_NAME="${MIG5_DB_NAME:-fmb_mig5_ci}"
ROOT_PW="${REHEARSAL_ROOT_PASSWORD:?set REHEARSAL_ROOT_PASSWORD (CI service only)}"
case "$DB_NAME" in *_ci) ;; *) echo "refusing: database name must end in _ci" >&2; exit 2;; esac

mysql_q() { mysql -N -h "$DB_HOST" -uroot -p"$ROOT_PW" "$DB_NAME" -e "$1"; }
step() { echo; echo "== $*"; }
fail() { echo "MIGRATION 0005 REHEARSAL FAILED: $*" >&2; exit 1; }

step "1. a new empty database, and the app tree with 0005 removed (the four-migration schema)"
mysql -h "$DB_HOST" -uroot -p"$ROOT_PW" -e "DROP DATABASE IF EXISTS \`$DB_NAME\`; CREATE DATABASE \`$DB_NAME\` CHARACTER SET utf8mb4;"
T="$(mktemp -d)"
ENVF="$(mktemp)"
chmod 600 "$ENVF"
trap 'rm -rf "$T"; rm -f "$ENVF"' EXIT
cp -r "$APP/app" "$T/app"; cp -r "$APP/bin" "$T/bin"
rm -f "$T/app/migrations/0005_admin_mfa_optout.sql" "$T/app/migrations/0006_account_outgoing_holds.sql"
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
out="$($PHP_BIN "$T/bin/migrate.php")"; echo "$out"
[ "$(mysql_q "SELECT COUNT(*) FROM schema_migrations")" = "4" ] || fail "the four-migration schema should record exactly 4 migrations"
[ "$(mysql_q "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'users' AND column_name = 'admin_mfa_optout'")" = "0" ] || fail "0005 column present before 0005"
echo "  four migrations recorded; no admin_mfa_optout column yet"

step "2. existing accounts in the states the host has"
mysql_q "INSERT INTO users (email, password_hash, first_name, last_name, role, enrollment_status, mfa_enabled) VALUES
  ('cust-mfa@mig5.example', 'x', 'C', 'One', 'CUSTOMER', 'APPROVED', 1),
  ('cust-nomfa@mig5.example', 'x', 'C', 'Two', 'CUSTOMER', 'APPROVED', 0),
  ('cust-pending@mig5.example', 'x', 'C', 'Three', 'CUSTOMER', 'PENDING_APPROVAL', 0),
  ('admin-mfa@mig5.example', 'x', 'A', 'One', 'ADMIN', 'APPROVED', 1),
  ('admin-incomplete@mig5.example', 'x', 'A', 'Two', 'ADMIN', 'APPROVED', 0),
  ('admin-locked@mig5.example', 'x', 'A', 'Three', 'ADMIN', 'APPROVED', 1)"
mysql_q "UPDATE users SET access_locked = 1 WHERE email = 'admin-locked@mig5.example'"

# Snapshot of every pre-existing column, and of the administrator rule as the code defined it before 0005.
SNAP="SELECT MD5(GROUP_CONCAT(CONCAT_WS('|', id, email, role, enrollment_status, access_locked, mfa_enabled) ORDER BY id SEPARATOR ';')) FROM users"
RULE_BEFORE="SELECT COUNT(*) FROM users WHERE role = 'ADMIN' AND enrollment_status = 'APPROVED' AND access_locked = 0 AND mfa_enabled = 1"
before_snap="$(mysql_q "$SNAP")"; before_rule="$(mysql_q "$RULE_BEFORE")"
echo "  snapshot before: $before_snap; usable administrators before: $before_rule"
[ "$before_rule" = "1" ] || fail "setup: exactly one usable administrator expected before 0005"

step "3. migrate with the full tree (0005 included), using the real migrator"
cp -r "$APP/app" "$T/app2"
rm -rf "$T/app"; mv "$T/app2" "$T/app"
out="$($PHP_BIN "$T/bin/migrate.php")"; echo "$out"
echo "$out" | grep -q "0005_admin_mfa_optout" || fail "the migrator should apply 0005"
[ "$(mysql_q "SELECT COUNT(*) FROM schema_migrations WHERE version = '0005_admin_mfa_optout.sql'")" = "1" ] || fail "0005 must be recorded exactly once"

step "4. the column is additive, NOT NULL, default 0, and every existing row is 0"
[ "$(mysql_q "SELECT CONCAT(IS_NULLABLE, ':', COLUMN_DEFAULT) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'users' AND column_name = 'admin_mfa_optout'")" = "NO:0" ] || fail "column must be NOT NULL DEFAULT 0"
[ "$(mysql_q "SELECT COUNT(*) FROM users WHERE admin_mfa_optout <> 0")" = "0" ] || fail "no existing account may have the opt-out after 0005"
echo "  column ok; no account has the opt-out"

step "5. existing account behaviour is unchanged"
after_snap="$(mysql_q "$SNAP")"
[ "$after_snap" = "$before_snap" ] || fail "existing account columns changed ($before_snap -> $after_snap)"
echo "  account snapshot identical"
RULE_AFTER="SELECT COUNT(*) FROM users WHERE role = 'ADMIN' AND enrollment_status = 'APPROVED' AND access_locked = 0 AND (mfa_enabled = 1 OR admin_mfa_optout = 1)"
[ "$(mysql_q "$RULE_AFTER")" = "$before_rule" ] || fail "usable administrator count changed"
[ "$(mysql_q "SELECT COUNT(*) FROM users WHERE role = 'ADMIN' AND enrollment_status = 'APPROVED' AND access_locked = 0 AND mfa_enabled = 0 AND admin_mfa_optout = 1")" = "0" ] || fail "an incomplete administrator must not become an opt-out"
echo "  usable administrators still $before_rule; the incomplete administrator is not an opt-out"

step "6. the migrator is idempotent"
out="$($PHP_BIN "$T/bin/migrate.php")"; echo "$out"
echo "$out" | grep -q "up to date" || fail "second migrate should change nothing"
EXPECTED_MIGRATIONS="$(ls "$APP/app/migrations"/*.sql | wc -l | tr -d ' ')"
[ "$(mysql_q "SELECT COUNT(*) FROM schema_migrations")" = "$EXPECTED_MIGRATIONS" ] || fail "expected $EXPECTED_MIGRATIONS recorded migrations (one per file in app/migrations)"
[ "$(mysql_q "SELECT COUNT(*) FROM schema_migrations WHERE version = '0006_account_outgoing_holds.sql'")" = "1" ] || fail "0006 must be recorded exactly once"
echo
echo "MIGRATION 0005 REHEARSAL: all checks passed"
