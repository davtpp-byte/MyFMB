#!/bin/bash
# CI ONLY. Tests bin/setup-once.php against a real database: fresh-install only, one run, input deleted at once,
# no secret in the result file or the database in plain text, and an existing encryption key is never replaced.
#   MYSQL_ROOT_PASSWORD=... bash php/tests/setup/setup-once-check.sh <host> <port>
set -euo pipefail
HOST="${1:-127.0.0.1}"; PORT="${2:-3306}"
: "${MYSQL_ROOT_PASSWORD:?set MYSQL_ROOT_PASSWORD}"
DB=fmb_setup_ci
case "$DB" in *_ci) ;; *) echo "refusing: database name must end in _ci" >&2; exit 1;; esac
REPO="$(cd "$(dirname "$0")/../../.." && pwd)"
APP="$REPO/php"
STORE="$APP/storage/setup"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
ENVF="$TMP/fmb-setup.env"
M=(mysql -h"$HOST" -P"$PORT" -uroot "-p${MYSQL_ROOT_PASSWORD}")
PASS=0; FAIL=0
ok()  { PASS=$((PASS+1)); echo "  ok   $1"; }
bad() { FAIL=$((FAIL+1)); echo "  FAIL $1"; [ "${GITHUB_ACTIONS:-}" = true ] && echo "::error title=setup-once::$1"; }
check() { if eval "$2"; then ok "$1"; else bad "$1"; fi; }

write_env() { # $1 = APP_ENCRYPTION_KEY value ('' or an existing key)
  cat > "$ENVF" <<CFG
DB_HOST=$HOST
DB_PORT=$PORT
DB_NAME=$DB
DB_USER=root
DB_PASSWORD=$MYSQL_ROOT_PASSWORD
APP_ENCRYPTION_KEY=$1
FMB_COOKIE_SECURE=false
FMB_ENVIRONMENT=test
TELEGRAM_MODE=off
CFG
  chmod 600 "$ENVF"
}
fresh_db() { "${M[@]}" -e "DROP DATABASE IF EXISTS $DB; CREATE DATABASE $DB CHARACTER SET utf8mb4;" 2>/dev/null; rm -rf "$STORE"; mkdir -p "$STORE"; }
run_setup() { # $1 = text written to setup.json; sets CODE
  printf '%s' "$1" > "$STORE/setup.json"; chmod 600 "$STORE/setup.json"
  set +e; FMB_ENV_FILE="$ENVF" php "$APP/bin/setup-once.php" > "$TMP/out.txt" 2>&1; CODE=$?; set -e
}
users()  { "${M[@]}" -N "$DB" -e "SELECT COUNT(*) FROM users" 2>/dev/null || echo 0; }
admins() { "${M[@]}" -N "$DB" -e "SELECT COUNT(*) FROM users WHERE role='ADMIN'" 2>/dev/null || echo 0; }
key_in_env() { grep '^APP_ENCRYPTION_KEY=' "$ENVF" | cut -d= -f2-; }
GOOD_PW='Long-enough-password-1'
JSON_OK="{\"email\":\"ops@example.test\",\"first\":\"Ops\",\"last\":\"Admin\",\"password\":\"$GOOD_PW\",\"password_repeat\":\"$GOOD_PW\"}"

echo "== no input file: waits, changes nothing"
fresh_db; write_env ''
set +e; FMB_ENV_FILE="$ENVF" php "$APP/bin/setup-once.php" >"$TMP/out.txt" 2>&1; CODE=$?; set -e
check "exit 0 when there is no input" '[ "$CODE" = 0 ]'
check "no user created while waiting" '[ "$(users)" = 0 ]'

echo "== refusals: nothing created, input deleted at once"
run_setup '{"email":"ops@example.test","first":"Ops","last":"Admin","password":"short","password_repeat":"short"}'
check "weak password refused (exit 1)" '[ "$CODE" = 1 ]'
check "input deleted after a refusal" '[ ! -f "$STORE/setup.json" ]'
check "no user after a weak password" '[ "$(users)" = 0 ]'
run_setup '{"email":"ops@example.test","first":"Ops","last":"Admin","password":"Long-enough-password-1","password_repeat":"Long-enough-password-2"}'
check "mismatched passwords refused (exit 1)" '[ "$CODE" = 1 ]'
check "no user after a mismatch" '[ "$(users)" = 0 ]'
run_setup 'not json at all'
check "invalid JSON refused and deleted" '[ "$CODE" = 1 ] && [ ! -f "$STORE/setup.json" ]'
run_setup '{"email":"not-an-email","first":"A","last":"B","password":"Long-enough-password-1","password_repeat":"Long-enough-password-1"}'
check "invalid email refused" '[ "$CODE" = 1 ] && [ "$(users)" = 0 ]'
check "no key written by refused runs" '[ -z "$(key_in_env)" ]'

echo "== valid first run on an empty database"
run_setup "$JSON_OK"
check "exit 0" '[ "$CODE" = 0 ]'
check "input deleted" '[ ! -f "$STORE/setup.json" ]'
check "DONE marker written" '[ -f "$STORE/DONE" ]'
check "exactly one administrator" '[ "$(admins)" = 1 ]'
check "encryption key generated (32 bytes)" '[ "$(key_in_env | base64 -d 2>/dev/null | wc -c)" = 32 ]'
check "password is not stored in plain text" '! "${M[@]}" -N "$DB" -e "SELECT password_hash FROM users" | grep -q "$GOOD_PW"'
check "result file has no password" '! grep -q "$GOOD_PW" "$STORE/result.txt"'
check "result file has no encryption key" '! grep -qF "$(key_in_env)" "$STORE/result.txt"'
check "result file says complete" 'grep -q "Setup complete" "$STORE/result.txt"'

echo "== a second run refuses: DONE is permanent"
run_setup '{"email":"second@example.test","first":"X","last":"Y","password":"Another-long-password-2","password_repeat":"Another-long-password-2"}'
check "exit 0 with a refusal message" '[ "$CODE" = 0 ] && grep -q "will not run again" "$STORE/result.txt"'
check "input deleted" '[ ! -f "$STORE/setup.json" ]'
check "still exactly one user" '[ "$(users)" = 1 ]'
rm -f "$STORE/DONE"
run_setup '{"email":"second@example.test","first":"X","last":"Y","password":"Another-long-password-2","password_repeat":"Another-long-password-2"}'
check "without DONE, existing users still refuse" '[ "$CODE" = 1 ] && [ "$(users)" = 1 ] && [ ! -f "$STORE/DONE" ]'

echo "== existing encryption key is kept"
fresh_db; EXISTING_KEY="$(openssl rand -base64 32)"; write_env "$EXISTING_KEY"
run_setup "$JSON_OK"
check "setup succeeds with a key already present" '[ "$CODE" = 0 ] && [ "$(admins)" = 1 ]'
check "the existing key is unchanged" '[ "$(key_in_env)" = "$EXISTING_KEY" ]'

echo "== invalid existing key refuses (no admin created)"
fresh_db; write_env "not-a-valid-key"
run_setup "$JSON_OK"
check "refused (exit 1) and no admin" '[ "$CODE" = 1 ] && [ "$(admins)" = 0 ]'
check "invalid key left as it was" '[ "$(key_in_env)" = "not-a-valid-key" ]'

echo "== the first failure is kept; later waiting or failing runs never replace it"
fresh_db; write_env ''
sed -i 's/^DB_NAME=.*/DB_NAME=fmb_missing_ci/' "$ENVF"
run_setup "$JSON_OK"
check "a missing database fails the run (exit 1)" '[ "$CODE" = 1 ]'
check "the input is deleted at once" '[ ! -f "$STORE/setup.json" ]'
check "the failure names the phase and the driver code" 'grep -q "phase: connect" "$STORE/result.txt" && grep -q "driver error 1049" "$STORE/result.txt"'
check "the failure record is written" '[ -f "$STORE/FAILED.txt" ]'
check "the failure record has no database name, password or key" '! grep -qF "fmb_missing_ci" "$STORE/FAILED.txt" && ! grep -qF "$MYSQL_ROOT_PASSWORD" "$STORE/FAILED.txt"'
FIRST_FAIL="$(cat "$STORE/FAILED.txt")"
set +e; FMB_ENV_FILE="$ENVF" php "$APP/bin/setup-once.php" > "$TMP/wait.txt" 2>&1; WCODE=$?; set -e
check "a waiting run after the failure exits 0" '[ "$WCODE" = 0 ]'
check "a waiting run does not overwrite the first failure" 'grep -q "phase: connect" "$STORE/result.txt" && ! grep -q "^.*Waiting" "$STORE/result.txt"'
check "a waiting run says the first failure is kept" 'grep -q "first failure is on record" "$TMP/wait.txt"'
run_setup "$JSON_OK"
check "a second failing run keeps the first failure record unchanged" '[ "$(cat "$STORE/FAILED.txt")" = "$FIRST_FAIL" ]'
check "no user was created by the failing runs" '[ "$(users)" = 0 ]'

rm -rf "$STORE"
echo "setup-once checks: $PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
