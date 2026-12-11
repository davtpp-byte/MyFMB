#!/bin/bash
# CI ONLY. Proves the FMB maintenance gate under Apache, using the same file the operator copies in File Manager.
#   bash php/tests/layout/maintenance-gate-check.sh <base-url> <host-dir>
# <host-dir> is the host copy built by make-host.sh (it contains public_html/fmb.com and public_html/sibling).
# Order: normal FMB -> gate ON -> FMB 503 on every path -> domain root and sibling unchanged -> gate OFF -> FMB normal.
# The normal .htaccess is saved and restored byte-for-byte. Any failure exits non-zero and the trap restores the file.
# Failures are written as ::error annotations (readable in the check run), with the status line and headers of the request.
set -euo pipefail
BASE="${1:?base url}"; HOST="${2:?host dir}"
REPO_ROOT="$(cd "$(dirname "$0")/../../.." && pwd)"
GATE="$REPO_ROOT/php/tests/fixtures/fmb-maintenance.htaccess"
# The install document carries the same gate text in its one apache block. They must be identical.
awk '/^```apache$/{f=1;next} /^```$/{f=0} f' "$REPO_ROOT/handoff/INSTALL-INCREMENT.md" | cmp -s - "$GATE" || { echo "install document gate text differs from the fixture" >&2; exit 1; }
echo "ok gate text in the install document matches the fixture"
FOLDER="$HOST/public_html/fmb.com"
SAVED="$(mktemp)"
cp "$FOLDER/.htaccess" "$SAVED"
restore() { cp "$SAVED" "$FOLDER/.htaccess"; cmp -s "$SAVED" "$FOLDER/.htaccess" || { echo "RESTORE FAILED" >&2; exit 1; }; }
# Any exit, including an unexpected one under set -e, restores the file and is reported as an annotation.
trap 'rc=$?; restore; if [ "$rc" -ne 0 ] && [ "${GITHUB_ACTIONS:-}" = true ]; then echo "::error title=maintenance-gate::check stopped with exit $rc before the end (see the step log)"; fi; exit "$rc"' EXIT

fail() {
  echo "FAIL $1" >&2
  if [ "${GITHUB_ACTIONS:-}" = true ]; then echo "::error title=maintenance-gate::$1"; fi
  exit 1
}

status() { curl -sS -o /dev/null -w '%{http_code}' "$1"; }
expect() {
  local got
  got="$(status "$1")"
  if [ "$got" != "$2" ]; then
    echo "--- response headers for $1 (got $got):"
    curl -sS -o /dev/null -D - "$1" | tr -d '\r' | head -20
    fail "$1 expected $2 got $got"
  fi
  echo "ok $2 $1"
}

expect "$BASE/fmb.com/login" 200
expect "$BASE/fmb.com/accounts/1" 303   # anonymous deep link before the gate: the app's own redirect to login

cp "$GATE" "$FOLDER/.htaccess"           # gate ON (the File Manager step)
expect "$BASE/fmb.com/" 503
expect "$BASE/fmb.com/login" 503
expect "$BASE/fmb.com/accounts/1" 503
expect "$BASE/fmb.com/assets/app.css" 503
curl -sS -D - -o /dev/null "$BASE/fmb.com/login" | tr -d '\r' > "$SAVED.hdr"
if grep -qi '^Retry-After: 3600' "$SAVED.hdr"; then echo "ok Retry-After present"; else cat "$SAVED.hdr"; fail "Retry-After missing on the 503 response"; fi
expect "$BASE/" 200
expect "$BASE/sibling/" 200
expect "$BASE/sibling/deep/route/" 200

restore                                   # gate OFF (the File Manager restore step)
expect "$BASE/fmb.com/login" 200
expect "$BASE/" 200
echo "maintenance gate check passed"
