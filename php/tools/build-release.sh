#!/bin/bash
# Builds the cPanel upload folder from a git COMMIT (committed files only; working-tree edits are never included).
#   bash php/tools/build-release.sh [commit]        -> dist/fmb-app/  and  dist/fmb-app.tar.gz
# Upload the CONTENTS of dist/fmb-app/ to ~/fmb-app/ on the host, then point the domain's document root at
# ~/fmb-app/public. Nothing else is uploaded, and the repository itself is never uploaded.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
REV="${1:-HEAD}"
OUT="$ROOT/dist"
cd "$ROOT"
SHA="$(git rev-parse --verify "${REV}^{commit}")"
STAGE="$(mktemp -d)"
trap 'rm -rf "$STAGE"' EXIT

# Only these paths, from the commit. Tests, tools, fixtures, browser checks, golden generators, CI files
# and development-only views are never listed here.
git archive --format=tar "$SHA" php/public php/app php/bin php/config/env.example php/config/.htaccess | tar -x -C "$STAGE"
P="$STAGE/php"

# Development-only: the simulator page is never shipped. Its routes return an error (not the page) outside mock mode,
# and mock mode is refused in production by configuration (php/app/src/Fmb/Telegram/Config.php).
rm -rf "$P/app/views/dev"

FINAL="$OUT/fmb-app"
rm -rf "$FINAL" "$OUT/fmb-app.tar.gz"
mkdir -p "$FINAL/config" "$FINAL/storage"
mv "$P/public" "$P/app" "$P/bin" "$FINAL/"
mv "$P/config/env.example" "$P/config/.htaccess" "$FINAL/config/"
# Logs and locks live here at run time. The folder is protected even if the host ignores the parent layout.
printf 'Require all denied\n' > "$FINAL/storage/.htaccess"
printf 'commit=%s\nbuilt_utc=%s\nphp_required=8.3\n' "$SHA" "$(date -u +%Y-%m-%dT%H:%M:%SZ)" > "$FINAL/RELEASE.txt"

bash "$ROOT/php/tools/verify-release.sh" "$FINAL"
tar -C "$OUT" -czf "$OUT/fmb-app.tar.gz" fmb-app
echo "built: $FINAL (commit $SHA)"
echo "archive: $OUT/fmb-app.tar.gz"
