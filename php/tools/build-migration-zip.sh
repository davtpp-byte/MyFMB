#!/bin/bash
# Builds a migration package: one additive SQL file, a README, and SHA256SUMS. It is never run by an installer.
#   bash php/tools/build-migration-zip.sh <commit> <migration-file-in-repo> <package-name> <output-dir>
# Example: bash php/tools/build-migration-zip.sh HEAD php/app/migrations/0006_account_outgoing_holds.sql fmb-migration-0006 out
# The file is read from the commit (not the working tree). The ZIP is written to <output-dir>/<package-name>.zip.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
cd "$ROOT"
COMMIT="${1:?commit}"; FILE="${2:?migration file}"; NAME="${3:?package name}"; OUTDIR="${4:?output dir}"
case "$FILE" in php/app/migrations/*.sql) ;; *) echo "build-migration-zip: only php/app/migrations/*.sql files" >&2; exit 1;; esac
BASENAME="$(basename "$FILE")"
mkdir -p "$OUTDIR"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
git show "${COMMIT}:${FILE}" > "$TMP/$BASENAME"
SHA="$(sha256sum "$TMP/$BASENAME" | cut -d' ' -f1)"
COMMIT_FULL="$(git rev-parse --verify "${COMMIT}^{commit}")"
cat > "$TMP/README.txt" <<TXT
Migration package: $BASENAME
Commit: $COMMIT_FULL
Destination: ~/fmb-app/app/migrations/$BASENAME
SHA-256 of the file: $SHA
Dependency: the migrations before it must already be recorded on the host (see INSTALL-INCREMENT.md).
This package is applied by hand in phpMyAdmin. No installer runs it.
TXT
printf '%s  %s\n' "$SHA" "fmb-app/app/migrations/$BASENAME" > "$TMP/SHA256SUMS.txt"
mkdir -p "$TMP/fmb-app/app/migrations"
mv "$TMP/$BASENAME" "$TMP/fmb-app/app/migrations/$BASENAME"
rm -f "$OUTDIR/$NAME.zip"
( cd "$TMP" && python3 - "$OUTDIR/$NAME.zip" <<'PY'
import sys, zipfile
out = sys.argv[1]
names = ['README.txt', 'SHA256SUMS.txt', 'fmb-app/app/migrations/' + __import__('os').listdir('fmb-app/app/migrations')[0]]
with zipfile.ZipFile(out, 'w', zipfile.ZIP_DEFLATED) as z:
    for n in names:
        z.write(n, n)
PY
)
echo "build-migration-zip: $OUTDIR/$NAME.zip ok (sha256 of the file $SHA, commit $COMMIT_FULL)"
sha256sum "$OUTDIR/$NAME.zip"
