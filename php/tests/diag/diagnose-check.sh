#!/bin/bash
# CI ONLY. Runs the temporary read-only setup diagnostic (php/release/diag/diagnose.php) with the CLI, against a copy of
# the release layout (home/fmb-app and home/fmb-diag). Checks: it reports the phases and codes, it prints no secret,
# host, database name or path, it reports a wrong password as driver error 1045, and it changes nothing in the database.
#   bash php/tests/diag/diagnose-check.sh <release-fmb-app-dir> <env-file>
set -euo pipefail
APPDIR="${1:?release fmb-app dir}"; ENVSRC="${2:?env file}"
REPO="$(cd "$(dirname "$0")/../../.." && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
HOME_DIR="$TMP/home"
mkdir -p "$HOME_DIR/fmb-app" "$HOME_DIR/fmb-diag"
cp -R "$APPDIR/." "$HOME_DIR/fmb-app/"
cp "$ENVSRC" "$HOME_DIR/fmb-app/config/.env"
chmod 600 "$HOME_DIR/fmb-app/config/.env"
cp "$REPO/php/release/diag/diagnose.php" "$HOME_DIR/fmb-diag/diagnose.php"
ENVF="$HOME_DIR/fmb-app/config/.env"
PASS=0; FAIL=0
ok()  { PASS=$((PASS+1)); echo "  ok   $1"; }
bad() { FAIL=$((FAIL+1)); echo "  FAIL $1"; [ "${GITHUB_ACTIONS:-}" = true ] && echo "::error title=diagnose::$1"; }
check() { if eval "$2"; then ok "$1"; else bad "$1"; fi; }
DBPASS="$(grep '^DB_PASSWORD=' "$ENVSRC" | cut -d= -f2-)"
DBNAME="$(grep '^DB_NAME=' "$ENVSRC" | cut -d= -f2-)"
DBHOST="$(grep '^DB_HOST=' "$ENVSRC" | cut -d= -f2-)"
ROOTPW="${MYSQL_ROOT_PASSWORD:-}"
tables() { mysql -N -h127.0.0.1 -uroot -p"$ROOTPW" "$DBNAME" -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()" 2>/dev/null || echo na; }
# CI exports FMB_ENV_FILE for other steps. Unset it here, so the diagnostic reads the copy in this test (as cron does on the host).
run_diag() { set +e; (cd "$HOME_DIR" && env -u FMB_ENV_FILE php "$HOME_DIR/fmb-diag/diagnose.php" > "$TMP/out.txt" 2>&1); RC=$?; set -e; }

echo "== the diagnostic reports phases, with nothing secret"
BEFORE="$(tables)"
run_diag
check "exit 0" '[ "$RC" = 0 ]'
check "writes result.txt in its own folder" '[ -s "$HOME_DIR/fmb-diag/result.txt" ]'
check "reports the configuration phase" 'grep -q "phase: configuration" "$TMP/out.txt"'
check "reports the app and preflight parsers agree for DB_PASSWORD" 'grep -q "DB_PASSWORD: lines 1, set yes, app parser and preflight parser agree yes" "$TMP/out.txt"'
check "reports a connection method as OK" 'grep -q "configured DB_HOST and DB_PORT: OK" "$TMP/out.txt"'
check "reports the privilege check" 'grep -q "ALL PRIVILEGES on this database:" "$TMP/out.txt"'
check "reports the migrations as not run here" 'grep -q "phases not tested here" "$TMP/out.txt"'
check "no database password is printed" '! grep -qF "$DBPASS" "$TMP/out.txt"'
check "no database name is printed" '! grep -qF "$DBNAME" "$TMP/out.txt"'
check "no database host is printed" '! grep -qF "$DBHOST" "$TMP/out.txt" || [ "$DBHOST" = localhost ]'
check "no server path is printed" '! grep -qF "$TMP" "$TMP/out.txt"'
check "no SQL text is printed" '! grep -qi "select \|grant " "$TMP/out.txt"'
AFTER="$(tables)"
check "reports the result line" 'grep -q "^Result: " "$TMP/out.txt"'
check "the database is unchanged (same number of tables)" '[ "$BEFORE" = "$AFTER" ]'

echo "== a wrong password is reported by code, without the password"
WRONG="wrong-$(openssl rand -hex 8)"
cp "$ENVF" "$TMP/env.good"
sed "s/^DB_PASSWORD=.*/DB_PASSWORD=$WRONG/" "$TMP/env.good" > "$ENVF"; chmod 600 "$ENVF"
run_diag
check "still exits 0 and writes the report" '[ "$RC" = 0 ] && [ -s "$HOME_DIR/fmb-diag/result.txt" ]'
check "reports the configured method FAILED with driver error 1045" 'grep -q "configured DB_HOST and DB_PORT: FAILED, SQLSTATE .*, driver error 1045" "$TMP/out.txt"'
check "the wrong password is not printed" '! grep -qF "$WRONG" "$TMP/out.txt"'
check "the DB_PASSWORD line is reported as agreeing" 'grep -q "DB_PASSWORD: lines 1, set yes, app parser and preflight parser agree yes" "$TMP/out.txt"'
cp "$TMP/env.good" "$ENVF"; chmod 600 "$ENVF"

echo "diagnose checks: $PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
