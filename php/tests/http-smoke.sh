#!/usr/bin/env bash
# HTTP-level checks against a running Apache vhost that serves php/public with the production .htaccess.
# Usage: tests/http-smoke.sh http://127.0.0.1:8080
set -u
BASE="${1:-http://127.0.0.1:8080}"
JAR="$(mktemp)"
pass=0; fail=0
check() { # name expected actual
  if [ "$2" = "$3" ]; then pass=$((pass+1)); echo "  ok   $1 ($3)"; else
    fail=$((fail+1)); echo "  FAIL $1: expected '$2', got '$3'"
    # Surfaced as a GitHub annotation so the failure is visible without the raw job log.
    [ "${GITHUB_ACTIONS:-}" = "true" ] && echo "::error title=HTTP smoke failed::$1: expected '$2', got '$3'"
  fi
}
code() { curl -s -o /dev/null -w '%{http_code}' "$@"; }
loc()  { curl -s -o /dev/null -w '%{redirect_url}' "$@"; }

check "login page renders"             200 "$(code "$BASE/login")"
check "deep link without session -> login" "$BASE/login" "$(loc "$BASE/accounts/12")"
check "dashboard without session -> login" "$BASE/login" "$(loc "$BASE/dashboard")"
check "nested admin route refresh -> login" "$BASE/login" "$(loc "$BASE/admin")"
check "trailing slash normalised"      "$BASE/login" "$(loc "$BASE/admin/")"
check "unknown path is 404"            404 "$(code "$BASE/no-such-page")"
check "wrong method is 405"            405 "$(code "$BASE/login" -X PUT)"
check "POST without CSRF is 403"       403 "$(code -X POST -d 'identifier=a&password=b' "$BASE/login")"
check "dotfile blocked"                403 "$(code "$BASE/.env")"
check "sql file blocked"               403 "$(code "$BASE/app/migrations/0001_initial_schema.sql")"
check "stylesheet served"              200 "$(code "$BASE/assets/app.css")"

# Login with a valid anonymous CSRF token but wrong password: generic error, no session.
curl -s -c "$JAR" -o /dev/null "$BASE/login"
TOKEN="$(awk '$6=="fmb_bank_csrf"{print $7}' "$JAR")"
BODY="$(curl -s -b "$JAR" -X POST --data-urlencode "_csrf=$TOKEN" --data-urlencode 'identifier=nobody@example.test' --data-urlencode 'password=wrong' "$BASE/login")"
check "wrong password shows generic error" 1 "$(printf '%s' "$BODY" | grep -c 'Invalid sign-in details')"
check "security header present"        1 "$(curl -sI "$BASE/login" | grep -ci '^x-frame-options: DENY')"
check "session cookie not issued on failure" 0 "$(grep -c fmb_session "$JAR" || true)"

rm -f "$JAR"
echo "HTTP smoke: $pass passed, $fail failed"
[ "$fail" -eq 0 ]
