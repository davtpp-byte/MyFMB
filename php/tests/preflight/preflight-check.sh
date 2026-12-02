#!/bin/bash
# CI ONLY. Runs the temporary preflight page under PHP's built-in server, in a copy of the cPanel layout
# (home/fmb-app from the release build, home/public_html/fmb-preflight-TEMP/). Checks that it refuses without the
# token, reports what it must report, leaks no credential, name, path or key, and deletes itself on request.
#   bash php/tests/preflight/preflight-check.sh <release-fmb-app-dir> <env-file> <port>
set -euo pipefail
APPDIR="${1:?release fmb-app dir}"; ENVSRC="${2:?env file}"; PORT="${3:-8084}"
REPO="$(cd "$(dirname "$0")/../../.." && pwd)"
TMP="$(mktemp -d)"
SRV_PID=""
trap '[ -n "$SRV_PID" ] && kill "$SRV_PID" 2>/dev/null || true; rm -rf "$TMP"' EXIT
HOME_DIR="$TMP/home"
mkdir -p "$HOME_DIR/fmb-app" "$HOME_DIR/public_html/fmb-preflight-TEMP"
cp -R "$APPDIR/." "$HOME_DIR/fmb-app/"
cp "$ENVSRC" "$HOME_DIR/fmb-app/config/.env"
chmod 600 "$HOME_DIR/fmb-app/config/.env"
TOKEN="$(openssl rand -hex 24)"
# The token is written into the copy only; the shipped file keeps its placeholder.
sed "s/REPLACE-WITH-YOUR-OWN-LONG-RANDOM-TOKEN/$TOKEN/" "$REPO/php/release/fmb-preflight.php" > "$HOME_DIR/public_html/fmb-preflight-TEMP/fmb-preflight.php"
PF="$HOME_DIR/public_html/fmb-preflight-TEMP/fmb-preflight.php"
PASS=0; FAIL=0
ok()  { PASS=$((PASS+1)); echo "  ok   $1"; }
bad() { FAIL=$((FAIL+1)); echo "  FAIL $1"; [ "${GITHUB_ACTIONS:-}" = true ] && echo "::error title=preflight::$1"; }
check() { if eval "$2"; then ok "$1"; else bad "$1"; fi; }

php -S "127.0.0.1:$PORT" -t "$HOME_DIR/public_html/fmb-preflight-TEMP" >"$TMP/server.log" 2>&1 &
SRV_PID=$!
for i in $(seq 1 30); do curl -s -o /dev/null "http://127.0.0.1:$PORT/" && break; sleep 1; done
URL="http://127.0.0.1:$PORT/fmb-preflight.php"

echo "== the token is typed in a form (POST), never in the address"
C1="$(curl -s -o "$TMP/form.txt" -w '%{http_code}' "$URL")"
check "page without token: 200 form" '[ "$C1" = 200 ]'
check "form page shows no report" '! grep -q "PHP version" "$TMP/form.txt"'
check "form page has no token value" '! grep -qF "$TOKEN" "$TMP/form.txt"'
C2="$(curl -s -o "$TMP/getq.txt" -w '%{http_code}' "$URL?k=$TOKEN")"
check "token in the address is ignored (no report)" '! grep -q "PHP version" "$TMP/getq.txt"'
C3="$(curl -s -o "$TMP/wrong.txt" -w '%{http_code}' --data-urlencode "k=not-the-token" -d action=run "$URL")"
check "wrong token (POST): 404" '[ "$C3" = 404 ]'
check "the 404 reveals nothing" '! grep -q "PHP version" "$TMP/wrong.txt"'

echo "== the correct token (POST) gives the report"
C4="$(curl -s -o "$TMP/report.txt" -w '%{http_code}' --data-urlencode "k=$TOKEN" -d action=run "$URL")"
check "correct token (POST): 200" '[ "$C4" = 200 ]'
check "reports the PHP version" 'grep -q "PHP version" "$TMP/report.txt"'
for ext in pdo pdo_mysql mbstring openssl ctype json hash; do
  check "reports extension $ext" "grep -q 'extension $ext' \"\$TMP/report.txt\""
done
check "reports the server version" 'grep -q "Server version:" "$TMP/report.txt"'
check "reports a result line" 'grep -q "^RESULT:" "$TMP/report.txt"'
# The one deliberate URL probe above (?k=TOKEN, which must be ignored) is recorded by PHP's server log by design.
# Every other log line must be free of the token, including all POST requests.
grep -v 'GET /fmb-preflight.php?k=' "$TMP/server.log" > "$TMP/server-clean.log" || true
if grep -qF "$TOKEN" "$TMP/server-clean.log"; then
  bad "the token never appears in the server log"
  # Annotations are readable through the API, so the redacted log lines are sent as annotations.
  sed "s/$TOKEN/[TOKEN]/g" "$TMP/server-clean.log" | head -25 | while IFS= read -r L; do
    [ "${GITHUB_ACTIONS:-}" = true ] && echo "::error title=preflight server log::$L" || echo "log: $L"
  done
else
  ok "the token never appears in the server log"
fi

echo "== nothing secret is shown"
DBPASS="$(grep '^DB_PASSWORD=' "$ENVSRC" | cut -d= -f2-)"
DBNAME="$(grep '^DB_NAME=' "$ENVSRC" | cut -d= -f2-)"
KEY="$(grep '^APP_ENCRYPTION_KEY=' "$ENVSRC" | cut -d= -f2- || true)"
check "database password not shown" '! grep -qF "$DBPASS" "$TMP/report.txt"'
check "database name not shown" '! grep -qF "$DBNAME" "$TMP/report.txt"'
check "the token is not echoed" '! grep -qF "$TOKEN" "$TMP/report.txt"'
check "no server path shown" '! grep -qF "$TMP" "$TMP/report.txt"'
check "no phpinfo output" '! grep -qi "phpinfo\|PHP Credits\|Configuration File" "$TMP/report.txt"'
if [ -n "$KEY" ]; then check "encryption key not shown" '! grep -qF "$KEY" "$TMP/report.txt"'; fi

echo "== a wrong password is reported by driver code, with nothing secret"
ENVF="$HOME_DIR/fmb-app/config/.env"
cp "$ENVF" "$TMP/env.good"
WRONG="wrong-$(openssl rand -hex 8)"
sed "s/^DB_PASSWORD=.*/DB_PASSWORD=$WRONG/" "$TMP/env.good" > "$ENVF"
chmod 600 "$ENVF"
C7="$(curl -s -o "$TMP/bad.txt" -w '%{http_code}' --data-urlencode "k=$TOKEN" -d action=run "$URL")"
check "wrong password: still answers 200" '[ "$C7" = 200 ]'
check "reports the driver error code 1045" 'grep -q "driver error code 1045" "$TMP/bad.txt"'
check "the wrong password is not shown" '! grep -qF "$WRONG" "$TMP/bad.txt"'
check "the password line reports its edge check" 'grep -q "DB_PASSWORD line" "$TMP/bad.txt"'
cp "$TMP/env.good" "$ENVF"
chmod 600 "$ENVF"

echo "== self-removal (token in the form, not the address)"
C5="$(curl -s -o "$TMP/del.txt" -w '%{http_code}' --data-urlencode "k=$TOKEN" -d action=delete "$URL")"
check "delete request answers" 'grep -q "has been deleted" "$TMP/del.txt"'
check "the file is gone" '[ ! -f "$PF" ]'
C6="$(curl -s -o /dev/null -w '%{http_code}' --data-urlencode "k=$TOKEN" -d action=run "$URL")"
check "after deletion: not found" '[ "$C6" = 404 ]'

echo "preflight checks: $PASS passed, $FAIL failed"
[ "$FAIL" -eq 0 ]
