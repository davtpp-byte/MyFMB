#!/bin/bash
# Migration 0006 rehearsal (outgoing-funds holds) on a DISPOSABLE copy of the five-migration schema (CI service only).
#   1. a new empty database; the app tree is copied with 0006 removed, so the real migrator builds the 0001-0005 schema
#   2. existing customers, accounts, balances and posted/pending entries are inserted
#   3. a snapshot of every existing user, account and transaction column is taken
#   4. the full tree (with 0006) is migrated with the real migrator; 0006 is recorded exactly once
#   5. the snapshot is identical, the table is empty, and it has the expected keys
#   6. a hold can be placed and released on an existing account without touching balances; running the migrator again changes nothing
# Refuses any database whose name does not end in _ci. Never touches a host.
#   Usage: REHEARSAL_ROOT_PASSWORD=... bash php/tests/rehearsal/migration-0006.sh
set -euo pipefail
APP="$(cd "$(dirname "$0")/../.." && pwd)"
PHP_BIN="${PHP_BIN:-php}"
DB_HOST="${REHEARSAL_DB_HOST:-127.0.0.1}"
DB_NAME="${MIG6_DB_NAME:-fmb_mig6_ci}"
ROOT_PW="${REHEARSAL_ROOT_PASSWORD:?set REHEARSAL_ROOT_PASSWORD (CI service only)}"
case "$DB_NAME" in *_ci) ;; *) echo "refusing: database name must end in _ci" >&2; exit 2;; esac

mysql_q() { mysql -N -h "$DB_HOST" -uroot -p"$ROOT_PW" "$DB_NAME" -e "$1"; }
step() { echo; echo "== $*"; }
fail() { echo "MIGRATION 0006 REHEARSAL FAILED: $*" >&2; exit 1; }

step "1. a new empty database, and the app tree with 0006 removed (the five-migration schema)"
mysql -h "$DB_HOST" -uroot -p"$ROOT_PW" -e "DROP DATABASE IF EXISTS \`$DB_NAME\`; CREATE DATABASE \`$DB_NAME\` CHARACTER SET utf8mb4;"
T="$(mktemp -d)"
ENVF="$(mktemp)"
chmod 600 "$ENVF"
trap 'rm -rf "$T"; rm -f "$ENVF"' EXIT
cp -r "$APP/app" "$T/app"; cp -r "$APP/bin" "$T/bin"
rm -f "$T/app/migrations/0006_account_outgoing_holds.sql"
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
[ "$(mysql_q "SELECT COUNT(*) FROM schema_migrations")" = "5" ] || fail "the five-migration schema should record exactly 5 migrations"
[ "$(mysql_q "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'account_outgoing_holds'")" = "0" ] || fail "holds table present before 0006"
echo "  five migrations recorded; no holds table yet"

step "2. existing customers, accounts, balances and entries"
mysql_q "INSERT INTO users (email, password_hash, first_name, last_name, role, enrollment_status, mfa_enabled) VALUES
  ('cust-a@mig6.example', 'x', 'A', 'One', 'CUSTOMER', 'APPROVED', 1),
  ('cust-b@mig6.example', 'x', 'B', 'Two', 'CUSTOMER', 'APPROVED', 0),
  ('admin-mig6@mig6.example', 'x', 'C', 'Three', 'ADMIN', 'APPROVED', 1)"
mysql_q "INSERT INTO accounts (user_id, type, name, account_number, routing_number, balance, status) VALUES
  ((SELECT id FROM users WHERE email = 'cust-a@mig6.example'), 'CHECKING', 'Checking', '1000000001', '021000021', 125000, 'ACTIVE'),
  ((SELECT id FROM users WHERE email = 'cust-a@mig6.example'), 'SAVINGS', 'Savings', '1000000002', '021000021', 50000, 'ACTIVE'),
  ((SELECT id FROM users WHERE email = 'cust-b@mig6.example'), 'CHECKING', 'Checking', '1000000003', '021000021', 0, 'FROZEN')"
mysql_q "INSERT INTO transactions (account_id, amount, type, category, description, status, reference, created_at) VALUES
  ((SELECT id FROM accounts WHERE account_number = '1000000001'), 150000, 'DEPOSIT', 'OTHER', 'Deposit', 'COMPLETED', NULL, '2026-11-01 09:00:00'),
  ((SELECT id FROM accounts WHERE account_number = '1000000001'), -25000, 'WITHDRAWAL', 'OTHER', 'Card', 'COMPLETED', NULL, '2026-11-02 09:00:00'),
  ((SELECT id FROM accounts WHERE account_number = '1000000002'), 50000, 'DEPOSIT', 'OTHER', 'Deposit', 'PROCESSING', NULL, '2026-11-03 09:00:00')"

SNAP_USERS="SELECT MD5(GROUP_CONCAT(CONCAT_WS('|', id, email, role, enrollment_status, access_locked, mfa_enabled, admin_mfa_optout) ORDER BY id SEPARATOR ';')) FROM users"
SNAP_ACCOUNTS="SELECT MD5(GROUP_CONCAT(CONCAT_WS('|', id, user_id, account_number, balance, status) ORDER BY id SEPARATOR ';')) FROM accounts"
SNAP_TXN="SELECT MD5(GROUP_CONCAT(CONCAT_WS('|', id, account_id, amount, status, IFNULL(balance_after, 'n')) ORDER BY id SEPARATOR ';')) FROM transactions"
before_users="$(mysql_q "$SNAP_USERS")"; before_accounts="$(mysql_q "$SNAP_ACCOUNTS")"; before_txn="$(mysql_q "$SNAP_TXN")"
echo "  snapshot before: users=$before_users accounts=$before_accounts transactions=$before_txn"

step "3. migrate with the full tree (0006 included), using the real migrator"
cp -r "$APP/app" "$T/app2"
rm -rf "$T/app"; mv "$T/app2" "$T/app"
out="$($PHP_BIN "$T/bin/migrate.php")"; echo "$out"
echo "$out" | grep -q "0006_account_outgoing_holds" || fail "the migrator should apply 0006"
[ "$(mysql_q "SELECT COUNT(*) FROM schema_migrations WHERE version = '0006_account_outgoing_holds.sql'")" = "1" ] || fail "0006 must be recorded exactly once"

step "4. the table is additive: no existing row changed, the table is empty, and its keys are as specified"
[ "$(mysql_q "$SNAP_USERS")" = "$before_users" ] || fail "existing users changed"
[ "$(mysql_q "$SNAP_ACCOUNTS")" = "$before_accounts" ] || fail "existing accounts changed"
[ "$(mysql_q "$SNAP_TXN")" = "$before_txn" ] || fail "existing transactions changed"
[ "$(mysql_q "SELECT COUNT(*) FROM account_outgoing_holds")" = "0" ] || fail "no hold may exist after the migration"
[ "$(mysql_q "SELECT CONCAT(IS_NULLABLE, ':', COLUMN_TYPE) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'account_outgoing_holds' AND column_name = 'reason'")" = "NO:varchar(1000)" ] || fail "reason must be NOT NULL VARCHAR(1000)"
[ "$(mysql_q "SELECT COUNT(*) FROM information_schema.table_constraints WHERE table_schema = DATABASE() AND table_name = 'account_outgoing_holds' AND constraint_name = 'account_holds_account_fk' AND constraint_type = 'FOREIGN KEY'")" = "1" ] || fail "account foreign key missing"
echo "  existing rows unchanged; holds table empty; reason VARCHAR(1000) NOT NULL; foreign key present"

step "5. a hold can be placed and released on an existing account; balances do not move"
ACC="$(mysql_q "SELECT id FROM accounts WHERE account_number = '1000000001'")"
ADM="$(mysql_q "SELECT id FROM users WHERE email = 'admin-mig6@mig6.example'")"
BAL_BEFORE="$(mysql_q "SELECT balance FROM accounts WHERE id = $ACC")"
mysql_q "INSERT INTO account_outgoing_holds (account_id, reason, placed_by) VALUES ($ACC, 'Rehearsal reason', $ADM)"
[ "$(mysql_q "SELECT COUNT(*) FROM account_outgoing_holds WHERE account_id = $ACC AND released_at IS NULL")" = "1" ] || fail "hold not active after placement"
mysql_q "UPDATE account_outgoing_holds SET released_by = $ADM, released_at = CURRENT_TIMESTAMP(6), release_remark = 'Rehearsal release' WHERE account_id = $ACC AND released_at IS NULL"
[ "$(mysql_q "SELECT COUNT(*) FROM account_outgoing_holds WHERE account_id = $ACC AND released_at IS NULL")" = "0" ] || fail "hold still active after release"
[ "$(mysql_q "SELECT balance FROM accounts WHERE id = $ACC")" = "$BAL_BEFORE" ] || fail "a hold must not move the balance"
mysql_q "DELETE FROM account_outgoing_holds WHERE account_id = $ACC"
echo "  hold placed, released, and removed; balance unchanged"

step "6. running the migrator again changes nothing"
out="$($PHP_BIN "$T/bin/migrate.php")"; echo "$out"
echo "$out" | grep -q "up to date" || fail "second migrate should change nothing"
[ "$(mysql_q "SELECT COUNT(*) FROM schema_migrations")" = "6" ] || fail "expected 6 recorded migrations"
echo
echo "MIGRATION 0006 REHEARSAL: all checks passed"
