#!/bin/bash
# CI ONLY. Proves the FMB maintenance gate under Apache, built the way the operator builds it in File Manager:
# the gate block (tests/fixtures/fmb-maintenance.htaccess) placed above the normal .htaccess text of the FMB folder.
#   bash php/tests/layout/maintenance-gate-check.sh <base-url> <host-dir>
# <host-dir> is the host copy built by make-host.sh (it contains public_html/fmb.com and public_html/sibling).
# Order:
#   1 normal FMB
#   2 gate with the placeholder still in place: fails closed, every FMB path 503 (the loopback address is not allowed)
#   3 gate with loopback allowed (the operator's address in production): FMB normal, domain root and sibling unchanged
#   4 gate with another address allowed: loopback is refused (the allow-list is not open)
#   5 normal file restored: FMB normal
# The normal .htaccess is saved and restored byte-for-byte. Any failure exits non-zero and the trap restores the file.
# Failures are written as ::error annotations (readable in the check run), with the status line and headers of the request.
set -euo pipefail
BASE="${1:?base url}"; HOST="${2:?host dir}"
REPO_ROOT="$(cd "$(dirname "$0")/../../.." && pwd)"
GATE="$REPO_ROOT/php/tests/fixtures/fmb-maintenance.htaccess"
# The install document carries the same gate block in its one apache block. They must be identical.
awk '/^```apache$/{f=1;next} /^```$/{f=0} f' "$REPO_ROOT/handoff/INSTALL-INCREMENT.md" | cmp -s - "$GATE" || { echo "install document gate text differs from the fixture" >&2; exit 1; }
echo "ok gate text in the install document matches the fixture"
FOLDER="$HOST/public_html/fmb.com"
SAVED="$(mktemp)"
TMPG="$(mktemp)"
cp "$FOLDER/.htaccess" "$SAVED"
restore() { cp "$SAVED" "$FOLDER/.htaccess"; cmp -s "$SAVED" "$FOLDER/.htaccess" || { echo "RESTORE FAILED" >&2; exit 1; }; }
# Any exit, including an unexpected one under set -e, restores the file and is reported as an annotation.
trap 'rc=$?; restore; if [ "$rc" -ne 0 ] && [ "${GITHUB_ACTIONS:-}" = true ]; then echo "::error title=maintenance-gate::check stopped with exit $rc before the end (see the step log)"; fi; exit "$rc"' EXIT
# The gate file the operator would create: the block, then the normal text.
gate_file() { cat "$GATE" "$SAVED" > "$TMPG"; cp "$TMPG" "$FOLDER/.htaccess"; }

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

# 2. Placeholder still in place: nothing matches, so every FMB path is refused.
gate_file
expect "$BASE/fmb.com/" 503
expect "$BASE/fmb.com/login" 503
expect "$BASE/fmb.com/accounts/1" 503
expect "$BASE/fmb.com/assets/app.css" 503
curl -sS -D - -o /dev/null "$BASE/fmb.com/login" | tr -d '\r' > "$SAVED.hdr"
if grep -qi '^Retry-After: 3600' "$SAVED.hdr"; then echo "ok Retry-After present"; else cat "$SAVED.hdr"; fail "Retry-After missing on the 503 response"; fi

# 3. The operator's address allowed (loopback stands in for it here): the FMB folder works, the rest is unchanged.
sed 's/OPERATOR_IP_ADDRESS/127\\.0\\.0\\.1/' "$GATE" > "$TMPG.allowed"
cat "$TMPG.allowed" "$SAVED" > "$TMPG"; cp "$TMPG" "$FOLDER/.htaccess"
expect "$BASE/fmb.com/login" 200
expect "$BASE/fmb.com/accounts/1" 303
expect "$BASE/" 200
expect "$BASE/sibling/" 200
expect "$BASE/sibling/deep/route/" 200

# 4. Another address allowed: loopback is refused.
sed 's/OPERATOR_IP_ADDRESS/10\\.255\\.255\\.1/' "$GATE" > "$TMPG.other"
cat "$TMPG.other" "$SAVED" > "$TMPG"; cp "$TMPG" "$FOLDER/.htaccess"
expect "$BASE/fmb.com/login" 503
expect "$BASE/fmb.com/" 503
expect "$BASE/" 200

# 5. Normal file restored (the File Manager restore step).
restore
expect "$BASE/fmb.com/login" 200
expect "$BASE/" 200
echo "maintenance gate check passed"
