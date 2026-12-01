#!/bin/bash
# Builds the two upload folders from a git COMMIT (committed files only; working-tree edits are never included).
#   bash php/tools/build-release.sh [commit]
#
#   dist/fmb-app/  -> upload to  ~/fmb-app/              PRIVATE: application, config template, storage. Not web-reachable.
#   dist/fmb.com/  -> upload to  ~/public_html/fmb.com/  PUBLIC:  index.php, .htaccess, assets/ only.
#
# Also writes dist/fmb-app.tar.gz and dist/fmb.com.tar.gz (the same folders as archives).
# Nothing else is produced, and the repository itself is never uploaded.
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

PRIV="$OUT/fmb-app"
PUB="$OUT/fmb.com"
rm -rf "$PRIV" "$PUB" "$OUT/fmb-app.tar.gz" "$OUT/fmb.com.tar.gz"
mkdir -p "$PRIV/config" "$PRIV/storage"
mv "$P/app" "$P/bin" "$PRIV/"
mv "$P/config/env.example" "$P/config/.htaccess" "$PRIV/config/"
# Logs and locks live here at run time. The folder is protected even if the host ignores the parent layout.
printf 'Require all denied\n' > "$PRIV/storage/.htaccess"
printf 'commit=%s\nbuilt_utc=%s\nphp_min=8.2\nweb_folder=~/public_html/fmb.com\napp_folder=~/fmb-app\n' \
  "$SHA" "$(date -u +%Y-%m-%dT%H:%M:%SZ)" > "$PRIV/RELEASE.txt"
mv "$P/public" "$PUB"

bash "$ROOT/php/tools/verify-release.sh" "$PRIV" "$PUB"
tar -C "$OUT" -czf "$OUT/fmb-app.tar.gz" fmb-app
tar -C "$OUT" -czf "$OUT/fmb.com.tar.gz" fmb.com
echo "built: $PRIV  and  $PUB (commit $SHA)"
echo "archives: $OUT/fmb-app.tar.gz  $OUT/fmb.com.tar.gz"
