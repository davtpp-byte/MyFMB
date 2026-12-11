#!/bin/bash
# CI ONLY. HTTP checks for the subfolder layout: direct visits, nested refresh, login with CSRF and cookie scope,
# assets, redirects, sibling sites, private files, and the Telegram surfaces.
#   bash php/tests/layout/subpath-check.sh <origin> <apache|router>
#   e.g. bash php/tests/layout/subpath-check.sh http://127.0.0.1:8081 apache
# The 'apache' mode also checks rules that only Apache enforces (.htaccess denials, folder redirect).
set -u
ORIGIN="${1:?origin, e.g. http://127.0.0.1:8081}"
MODE="${2:?apache|router}"
B=/fmb.com
JAR="$(mktemp)"; HDR="$(mktemp)"; BODY="$(mktemp)"
trap 'rm -f "$JAR" "$HDR" "$BODY"' EXIT
pass=0; fail=0
ok()   { pass=$((pass+1)); echo "  ok   $1"; }
bad()  { fail=$((fail+1)); echo "  FAIL $1"; [ "${GITHUB_ACTIONS:-}" = true ] && echo "::error title=subpath-check::$1"; }
# status <name> <expected-status> curl-args...
status() { local name="$1" want="$2"; shift 2
  local got; got="$(curl -s -o "$BODY" -D "$HDR" -w '%{http_code}' "$@")" || got=000
  if [ "$got" = "$want" ]; then ok "$name ($got)"; else bad "$name: expected $want, got $got"; fi; }
# The Location header as a path: Apache may send an absolute URL, so the origin is removed.
location() { grep -i '^location:' "$HDR" | tr -d '\r' | awk '{print $2}' | sed -e "s#^$ORIGIN##" -e 's#^https\?://[^/]*##'; }

echo "== direct visits and refresh (folder)"
# The owner's root handler (application/x-httpd-ea-php82) must run PHP, never serve its source as text.
if curl -s "$ORIGIN$B/login" | grep -q '<?php'; then bad "PHP source is served as text under $B"; else ok "PHP is executed under $B, not served as source"; fi
if [ "$MODE" = apache ]; then
  status "folder without slash redirects" 301 "$ORIGIN$B"
  [ "$(location)" = "$B/" ] && ok "folder redirect keeps the folder" || bad "folder redirect target: $(location)"
fi
status "folder root renders the homepage" 200 "$ORIGIN$B/"
grep -q "Make your money easier to manage." "$BODY" && ok "homepage is served under $B" || bad "homepage missing under $B"
grep -q "href=\"$B/login\"" "$BODY" && ok "homepage links stay in the folder" || bad "homepage links lack $B"
status "login page" 200 -c "$JAR" -b "$JAR" "$ORIGIN$B/login"
grep -q "href=\"$B/assets/app.css\"" "$BODY" && ok "stylesheet link carries the folder" || bad "stylesheet link lacks $B"
grep -q "action=\"$B/login\"" "$BODY" && ok "login form posts to the folder" || bad "login form action lacks $B"
if grep -qE '(href|action|src)="/[^f]' "$BODY"; then bad "login page has a root-relative link outside the folder"; else ok "no root-relative links outside the folder"; fi
status "stylesheet" 200 "$ORIGIN$B/assets/app.css"
grep -qi '^content-type: text/css' "$HDR" && ok "stylesheet type" || bad "stylesheet content type"
status "nested route refresh, anonymous" 303 "$ORIGIN$B/accounts/1"
[ "$(location)" = "$B/login" ] && ok "nested route sends anonymous visitors to login" || bad "nested redirect: $(location)"
status "statement route refresh, anonymous" 303 "$ORIGIN$B/statements/2026-01"
[ "$(location)" = "$B/login" ] && ok "statement route redirect keeps folder" || bad "statement redirect: $(location)"
status "unknown route under the folder" 404 "$ORIGIN$B/no-such-page"

echo "== login, CSRF and cookie scope"
curl -s -c "$JAR" -b "$JAR" -o "$BODY" "$ORIGIN$B/login"
TOKEN="$(grep -o 'name="_csrf" value="[^"]*"' "$BODY" | head -1 | sed 's/.*value="//;s/"$//')"
[ -n "$TOKEN" ] && ok "login form carries a CSRF token" || bad "no CSRF token on login form"
if grep -q 'fmb_bank_csrf' "$JAR"; then ok "anonymous CSRF cookie is named fmb_bank_csrf"; else bad "CSRF cookie name"; fi
if [ "$MODE" = apache ]; then
  # Netscape cookie file: domain, flag, path, secure, expiry, name, value. The path is field 3.
  [ "$(awk '$6=="fmb_bank_csrf"{print $3}' "$JAR")" = "$B/" ] && ok "CSRF cookie is scoped to $B/" || bad "CSRF cookie path: $(awk '$6=="fmb_bank_csrf"{print $3}' "$JAR" || echo none)"
fi
status "login with wrong password is refused, not a server error" 200 -c "$JAR" -b "$JAR" \
  --data-urlencode "_csrf=$TOKEN" --data-urlencode "identifier=ops@example.test" --data-urlencode "password=wrong-password-123" \
  -X POST "$ORIGIN$B/login"
status "login with a wrong CSRF token is refused" 403 -c "$JAR" -b "$JAR" \
  --data-urlencode "_csrf=0000" --data-urlencode "identifier=ops@example.test" --data-urlencode "password=x" \
  -X POST "$ORIGIN$B/login"

echo "== private files and the rest of the account"
status "application code is not reachable (sibling of public_html)" 404 "$ORIGIN/fmb-app/app/bootstrap.php"
status "config is not reachable" 404 "$ORIGIN/fmb-app/config/env.example"
# The request goes outside the folder. Apache answers 403 (its own .ht* rule) or 404 (no such path under the
# web root), depending on the server. Either code is a block. The check also confirms the file's text is not sent.
code="$(curl -s -o "$BODY" -w '%{http_code}' "$ORIGIN$B/../../fmb-app/storage/.htaccess")" || code=000
if { [ "$code" = 403 ] || [ "$code" = 404 ]; } && ! grep -q 'Require\|Deny\|Order' "$BODY"; then
  ok "storage is not reachable ($code, no file text)"; else bad "storage is not reachable: got $code"; fi
status "index.php is a route, not a file to browse" 404 "$ORIGIN$B/index.php"
status "simulator page is not served to an anonymous visitor" 303 "$ORIGIN$B/dev/telegram"
status "Telegram webhook is closed while delivery is off or mock" 404 -X POST -H 'content-type: application/json' --data '{"update_id":1}' "$ORIGIN$B/telegram/webhook"
status "admin page refuses an anonymous visitor" 303 "$ORIGIN$B/admin"
status "sibling site index" 200 "$ORIGIN/sibling/"
grep -q 'sibling site' "$BODY" && ok "sibling content is the sibling site" || bad "sibling content"
status "sibling deep route" 200 "$ORIGIN/sibling/deep/route/"
status "root site index" 200 "$ORIGIN/"
if [ "$MODE" = apache ]; then
  status "root dotfile is denied by the root rules" 403 "$ORIGIN/.htaccess"
  status "folder dotfile is denied by the folder rules" 403 "$ORIGIN$B/.htaccess"
  status "folder listing is off" 403 "$ORIGIN$B/assets/"
fi

echo "subpath-check ($MODE): $pass passed, $fail failed"
[ "$fail" -eq 0 ]
