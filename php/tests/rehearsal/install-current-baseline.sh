#!/bin/bash
# Installation simulation for the CURRENT LIVE BASELINE, in a scratch folder with disposable databases (CI service only).
# Nothing here touches a host. It rebuilds the live state from commits, then performs the steps of INSTALL-INCREMENT.md:
#   baseline  = the release f4e0384 with the cumulative increment installed before this update (the 27 deployable changes
#               of f4e0384..407b24f, taken from the tree of 407b24f), the four live Telegram files exactly as supplied
#               from the host (php/tests/fixtures/live-telegram, checked against SHA256SUMS: TelegramController and Outbox,
#               plus the Transport pair, where HttpTransport.php is a loader and Transport.php holds the cURL sender), and migration 0005
#   preflight = migrations 0001-0005 recorded, the holds table absent, the two Telegram files as expected, no secrets printed
#   step 7b   = migration 0006: the file copied, its CREATE TABLE run, the tracking row inserted, the table verified
#   step 8    = the code package (built from 407b24f to HEAD) copied file by file, each file's SHA-256 verified
#   checks    = every installed PHP file lints, the migrator reports nothing to do, the changed files equal the manifest,
#               the site answers over HTTP, and the installed copy passes the unit and integration suites
# Usage: REHEARSAL_ROOT_PASSWORD=... bash php/tests/rehearsal/install-current-baseline.sh
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/../../.." && pwd)"
cd "$ROOT"
PHP_BIN="${PHP_BIN:-php}"
DB_HOST="${REHEARSAL_DB_HOST:-127.0.0.1}"
ROOT_PW="${REHEARSAL_ROOT_PASSWORD:?set REHEARSAL_ROOT_PASSWORD (CI service only)}"
HOST_DB="fmb_sim_ci"
TEST_DB="fmb_test_sim_ci"
BASE_COMMIT="407b24f4c21f7677c930290c818bbc9e383f2a2c"   # the cumulative increment over the release f4e0384 (27 changes)
HOTFIX_DIR="$ROOT/php/tests/fixtures/live-telegram"  # the supplied live hotfix bytes (frozen; SHA256SUMS checked below)
MIG0005_SHA="bf7a08ff2fc754d380e2ea4f8bf1f5c117432a949bdca564be4e85e999d0fabd"
TG_FILES="php/app/src/Fmb/Controllers/TelegramController.php php/app/src/Fmb/Telegram/Outbox.php php/app/src/Fmb/Telegram/Transport.php php/app/src/Fmb/Telegram/HttpTransport.php"
MAINT_PORT=8099

case "$HOST_DB$TEST_DB" in *_ci*_ci) ;; *) echo "refusing: database names must end in _ci" >&2; exit 2;; esac
S="$(mktemp -d)"
OUT="${SIM_OUT:-/tmp/fmb-install-sim-out}"
mkdir -p "$OUT"
# The run log is sanitised by construction: no step prints the environment file, the key or the root password.
exec > >(tee "$OUT/run.log") 2>&1
SERVER_PID=""
cleanup() {
  # Only the reports leave the scratch folder: never the environment file (it holds the database password and the key).
  mkdir -p "$OUT"
  for f in migrate-baseline.txt status.txt migrate-again.txt unit.txt integration.txt server.log changed.txt; do
    [ -f "$S/$f" ] && cp "$S/$f" "$OUT/$f"
  done
  [ -n "$SERVER_PID" ] && kill "$SERVER_PID" 2>/dev/null || true
  mysql -h "$DB_HOST" -uroot -p"$ROOT_PW" -e "DROP DATABASE IF EXISTS \`$HOST_DB\`; DROP DATABASE IF EXISTS \`$TEST_DB\`;" 2>/dev/null || true
  rm -rf "$S"
}
trap cleanup EXIT
trap 'echo "::error title=Install simulation::stopped at line $LINENO: $BASH_COMMAND"' ERR
step() { echo; echo "== $*"; }
fail() { echo "::error title=Install simulation::$*"; echo "INSTALL SIMULATION FAILED: $*" >&2; exit 1; }
mysql_q() { mysql -N -h "$DB_HOST" -uroot -p"$ROOT_PW" "$HOST_DB" -e "$1"; }
hash_of() { sha256sum "$1" | cut -d' ' -f1; }

step "0. Build the live baseline from commits (never from the working tree)"
BASE_DIR="$S/baseline"
mkdir -p "$BASE_DIR/src"
git archive "$BASE_COMMIT" php/app php/public php/bin | tar -x -C "$BASE_DIR/src"
mkdir -p "$S/fmb-app" "$S/public_html"
cp -a "$BASE_DIR/src/php/app" "$S/fmb-app/app"
cp -a "$BASE_DIR/src/php/bin" "$S/fmb-app/bin"
cp -a "$BASE_DIR/src/php/public" "$S/public_html/fmb.com"
(cd "$HOTFIX_DIR" && sha256sum -c --quiet SHA256SUMS) || fail "the supplied Telegram files do not match SHA256SUMS"
for f in $TG_FILES; do
  mkdir -p "$(dirname "$S/fmb-app/app/${f#php/app/}")"
  cp "$HOTFIX_DIR/${f##*/}" "$S/fmb-app/app/${f#php/app/}"
done
[ "$(hash_of "$S/fmb-app/app/migrations/0005_admin_mfa_optout.sql")" = "$MIG0005_SHA" ] || fail "migration 0005 in the baseline tree does not match the documented hash"
echo "baseline built: code from $BASE_COMMIT, the four supplied Telegram files, migration 0005"

ENVF="$S/fmb-sim.env"
cat > "$ENVF" <<ENV
DB_HOST=$DB_HOST
DB_PORT=3306
DB_NAME=$HOST_DB
DB_USER=root
DB_PASSWORD=$ROOT_PW
APP_ENCRYPTION_KEY=$(openssl rand -base64 32)
FMB_COOKIE_SECURE=false
FMB_LOG_DIR=$S/logs
ENV
chmod 600 "$ENVF"
mkdir -p "$S/logs"
export FMB_ENV_FILE="$ENVF"

step "1. Disposable host and test databases; the live state is built with the baseline migrator (0001-0005)"
mysql -h "$DB_HOST" -uroot -p"$ROOT_PW" -e "DROP DATABASE IF EXISTS \`$HOST_DB\`; DROP DATABASE IF EXISTS \`$TEST_DB\`; CREATE DATABASE \`$HOST_DB\` CHARACTER SET utf8mb4; CREATE DATABASE \`$TEST_DB\` CHARACTER SET utf8mb4;"
$PHP_BIN "$S/fmb-app/bin/migrate.php" > "$S/migrate-baseline.txt"
cat "$S/migrate-baseline.txt"

step "2. Live-like data: one customer with two accounts, a posted deposit and an overdue scheduled debit"
mysql_q "INSERT INTO users (email, password_hash, first_name, last_name, role, enrollment_status, mfa_enabled) VALUES
  ('live-cust@sim.example', 'x', 'Live', 'Customer', 'CUSTOMER', 'APPROVED', 1),
  ('live-admin@sim.example', 'x', 'Live', 'Admin', 'ADMIN', 'APPROVED', 1)"
mysql_q "INSERT INTO accounts (user_id, type, name, account_number, routing_number, balance, status) VALUES
  ((SELECT id FROM users WHERE email = 'live-cust@sim.example'), 'CHECKING', 'Checking', '2000000001', '021000021', 125000, 'ACTIVE'),
  ((SELECT id FROM users WHERE email = 'live-cust@sim.example'), 'SAVINGS', 'Savings', '2000000002', '021000021', 50000, 'ACTIVE')"
mysql_q "INSERT INTO transactions (account_id, amount, type, category, description, status, reference, created_at, scheduled_for) VALUES
  ((SELECT id FROM accounts WHERE account_number = '2000000001'), 150000, 'DEPOSIT', 'OTHER', 'Deposit', 'COMPLETED', 'live_dep_1', '2026-11-01 09:00:00', NULL),
  ((SELECT id FROM accounts WHERE account_number = '2000000001'), -2000, 'WITHDRAWAL', 'OTHER', 'Scheduled bill', 'PROCESSING', 'live_sched_1', '2026-11-20 09:00:00', '2026-11-30 00:00:00')"

step "3. Preflight (read only): the checks the install document requires before anything is changed"
PRE_FAIL=0
versions="$(mysql_q "SELECT GROUP_CONCAT(version ORDER BY version SEPARATOR ',') FROM schema_migrations")"
count="$(mysql_q "SELECT COUNT(*) FROM schema_migrations")"
echo "  migrations recorded: $count ($versions)"
[ "$count" = "5" ] || PRE_FAIL=1
[ "$(mysql_q "SELECT COUNT(*) FROM schema_migrations WHERE version = '0005_admin_mfa_optout.sql'")" = "1" ] || PRE_FAIL=1
[ "$(mysql_q "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'users' AND column_name = 'admin_mfa_optout'")" = "1" ] || PRE_FAIL=1
echo "  users.admin_mfa_optout present (0005 applied)"
[ "$(mysql_q "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'account_outgoing_holds'")" = "0" ] || PRE_FAIL=1
echo "  account_outgoing_holds absent (0006 not yet applied)"
for f in $TG_FILES; do
  want="$(awk -v n="${f##*/}" '$2==n{print $1}' "$HOTFIX_DIR/SHA256SUMS")"
  have="$(hash_of "$S/fmb-app/app/${f#php/app/}")"
  [ "$want" = "$have" ] || PRE_FAIL=1
  echo "  live Telegram file matches the supplied hotfix: ${f##*/}"
done
[ "$PRE_FAIL" = "0" ] || fail "preflight refused: the live state is not the documented baseline"
echo "  preflight passed"

step "4. Maintenance window (checkpoint): the live site is gated before any change; the gate itself is tested in the subfolder job"
cp -a "$S/fmb-app" "$S/backup-before-0006"
cp -a "$S/public_html" "$S/backup-public-before-0006"
echo "  archives taken: fmb-app and public_html (the rollback copies)"

step "5. Migration 0006 (step 7b of the document): the file, its CREATE TABLE, the tracking row, then the checks"
MIG_ZIP_DIR="$S/packages"
bash php/tools/build-migration-zip.sh HEAD php/app/migrations/0006_account_outgoing_holds.sql fmb-migration-0006 "$MIG_ZIP_DIR" > /dev/null
MIG_STAGE="$S/stage-0006"
mkdir -p "$MIG_STAGE"
python3 -c "import zipfile,sys; zipfile.ZipFile(sys.argv[1]).extractall(sys.argv[2])" "$MIG_ZIP_DIR/fmb-migration-0006.zip" "$MIG_STAGE"
cp "$MIG_STAGE/fmb-app/app/migrations/0006_account_outgoing_holds.sql" "$S/fmb-app/app/migrations/"
[ "$(hash_of "$S/fmb-app/app/migrations/0006_account_outgoing_holds.sql")" = "$(sha256sum "$MIG_STAGE/fmb-app/app/migrations/0006_account_outgoing_holds.sql" | cut -d' ' -f1)" ] || fail "0006 copy differs"
# The CREATE statement is the file without its full-line comments, exactly as the document tells the operator to copy it.
grep -v '^--' "$MIG_STAGE/fmb-app/app/migrations/0006_account_outgoing_holds.sql" | mysql -h "$DB_HOST" -uroot -p"$ROOT_PW" "$HOST_DB"
mysql_q "INSERT INTO schema_migrations (version) VALUES ('0006_account_outgoing_holds.sql')"
[ "$(mysql_q "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'account_outgoing_holds'")" = "1" ] || fail "table not created"
[ "$(mysql_q "SELECT COUNT(*) FROM account_outgoing_holds")" = "0" ] || fail "table not empty"
[ "$(mysql_q "SELECT COUNT(*) FROM schema_migrations WHERE version = '0006_account_outgoing_holds.sql'")" = "1" ] || fail "tracking row missing"
[ "$(mysql_q "SELECT COUNT(*) FROM users WHERE admin_mfa_optout <> 0")" = "0" ] || fail "an opt-out appeared during install"
echo "  0006 applied once; table empty; live rows unchanged (their values are checked again below)"

step "6. Code package (step 8 of the document): built from $BASE_COMMIT to HEAD, copied file by file"
CODE_DIR="$S/packages"
EXCLUDE_MIGRATIONS=1 bash php/tools/build-patch.sh "$BASE_COMMIT" HEAD fmb-increment-code "$CODE_DIR" | tail -2
CODE_ZIP="$CODE_DIR/fmb-increment-code.zip"
# backup taken after 0006 and before the code, so the changed set below is the code package alone
cp -a "$S/fmb-app" "$S/snap-code-before"
cp -a "$S/public_html/fmb.com" "$S/snap-public-before"
INSTALLED="$(python3 php/tests/rehearsal/install_sim.py manifest "$CODE_ZIP" "$S" | tail -1)"
echo "  $INSTALLED"
# Changed set: compare the snapshot of fmb-app and public_html with the installed tree.
python3 php/tests/rehearsal/install_sim.py changed "$S/snap-code-before" "$S/fmb-app" | sed 's#^#fmb-app/#' > "$S/changed.txt"
python3 php/tests/rehearsal/install_sim.py changed "$S/snap-public-before" "$S/public_html/fmb.com" | sed 's#^#public_html/fmb.com/#' >> "$S/changed.txt"
# The four live Telegram files are already in the baseline (identical bytes), so the manifest may list them without changing them.
IDENTICAL_OK=""
for f in $TG_FILES; do IDENTICAL_OK="$IDENTICAL_OK fmb-app/app/${f#php/app/}"; done
python3 php/tests/rehearsal/install_sim.py check-manifest "$CODE_ZIP" "$S/changed.txt" "$S/snap-code-before" "$S/snap-public-before" "$IDENTICAL_OK"

step "7. Post-install checks"
LINT_FAIL=0
while IFS= read -r f; do
  $PHP_BIN -l "$f" > /dev/null || { echo "  lint failed: $f"; LINT_FAIL=1; }
done < <(find "$S/fmb-app" "$S/public_html" -name '*.php' | sort)
[ "$LINT_FAIL" = "0" ] || fail "an installed PHP file does not lint"
echo "  every installed PHP file lints"
# The migrator lists pending files only: "No pending migrations" means the hand-written tracking row for 0006 is right.
$PHP_BIN "$S/fmb-app/bin/migrate.php" --status > "$S/status.txt"; cat "$S/status.txt"
grep -q "^No pending migrations\.$" "$S/status.txt" || fail "the migrator still lists pending migrations after 0006"
$PHP_BIN "$S/fmb-app/bin/migrate.php" > "$S/migrate-again.txt"; cat "$S/migrate-again.txt"
grep -q "^Database is up to date\.$" "$S/migrate-again.txt" || fail "a second migrator run changed the database"
[ "$(mysql_q "SELECT COUNT(*) FROM schema_migrations")" = "6" ] || fail "expected 6 recorded migrations"
[ "$(mysql_q "SELECT COUNT(*) FROM account_outgoing_holds")" = "0" ] || fail "no hold may exist after install"
[ "$(mysql_q "SELECT COUNT(*) FROM users WHERE admin_mfa_optout <> 0")" = "0" ] || fail "no opt-out may appear"
[ "$(mysql_q "SELECT balance FROM accounts WHERE account_number = '2000000001'")" = "125000" ] || fail "a live balance changed"
[ "$(mysql_q "SELECT status FROM transactions WHERE reference = 'live_sched_1'")" = "PROCESSING" ] || fail "a live scheduled debit changed"
echo "  live data unchanged: balances, the scheduled debit, opt-outs, holds"

# HTTP: the installed site answers through the front controller in the cPanel subfolder layout.
cat > "$S/router.php" <<'PHP'
<?php
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$file = __DIR__ . $path;
if ($path !== '/' && is_file($file)) { return false; }
require __DIR__ . '/index.php';
PHP
cp "$S/router.php" "$S/public_html/fmb.com/router.php"
FMB_ENV_FILE="$ENVF" $PHP_BIN -S "127.0.0.1:$MAINT_PORT" -t "$S/public_html/fmb.com" "$S/public_html/fmb.com/router.php" > "$S/server.log" 2>&1 &
SERVER_PID=$!
for i in $(seq 1 30); do
  code="$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:$MAINT_PORT/login" || true)"
  [ "$code" = "200" ] && break
  sleep 0.5
done
[ "$code" = "200" ] || { cat "$S/server.log" | tail -20; fail "login page did not answer 200 (got $code)"; }
home="$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:$MAINT_PORT/")"
[ "$home" = "200" ] || fail "homepage at / did not answer 200 (got $home)"
echo "  HTTP: /login 200, / $home (installed site)"
kill "$SERVER_PID" 2>/dev/null || true
SERVER_PID=""

step "8. The installed copy passes the unit and integration suites (its own tests, against its own code)"
mkdir -p "$S/fmb-app/tests"
cp -a php/tests/. "$S/fmb-app/tests/"
export FMB_TEST_DSN="mysql:host=$DB_HOST;port=3306;dbname=$TEST_DB;charset=utf8mb4"
export FMB_TEST_USER=root
export FMB_TEST_PASSWORD="$ROOT_PW"
set +e
$PHP_BIN "$S/fmb-app/tests/run.php" > "$S/unit.txt" 2>&1; unit_rc=$?
$PHP_BIN "$S/fmb-app/tests/run.php" --integration > "$S/integration.txt" 2>&1; int_rc=$?
set -e
echo "  unit suite: exit $unit_rc, $(grep -c '^  ok ' "$S/unit.txt") ok, $(grep -c '^  FAIL ' "$S/unit.txt") failed"
echo "  integration suite: exit $int_rc, $(grep -c '^  ok ' "$S/integration.txt") ok, $(grep -c '^  FAIL ' "$S/integration.txt") failed"
if [ "$unit_rc" -ne 0 ] || [ "$int_rc" -ne 0 ]; then
  grep '^  FAIL \|::error' "$S/unit.txt" "$S/integration.txt" | head -20
  fail "the installed copy failed its suites"
fi
echo
echo "INSTALL SIMULATION: every step passed on the current live baseline"
