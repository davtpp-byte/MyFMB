#!/bin/bash
# Builds the one downloadable cPanel release ZIP from a commit (committed files only):
#   fmb-app/   -> private folder, goes to ~/fmb-app/
#   fmb.com/   -> public folder,  goes to ~/public_html/fmb.com/
#   INSTALL-cPanel.txt
# Hidden files (.htaccess) are included. The owner's root public_html/.htaccess is never part of the ZIP.
# The ZIP is extracted to a scratch folder and checked with verify-release.sh before it is reported as ok.
#   bash php/tools/build-zip.sh [commit]        -> dist/fmb-acctfolder-release.zip
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
cd "$ROOT"
REF="${1:-HEAD}"
bash php/tools/build-release.sh "$REF" >/dev/null
OUT="dist/fmb-acctfolder-release.zip"
rm -f "$OUT"
python3 - "$OUT" <<'PY'
import os, sys, zipfile
out = sys.argv[1]
folders = [("fmb-app", "dist/fmb-app"), ("fmb.com", "dist/fmb.com")]
with zipfile.ZipFile(out, "w", zipfile.ZIP_DEFLATED) as z:
    for arc, src in folders:
        for dp, dn, fn in os.walk(src):
            dn.sort()
            for f in sorted(fn):
                full = os.path.join(dp, f)
                rel = os.path.relpath(full, src).replace(os.sep, "/")
                z.write(full, arc + "/" + rel)
    z.write("php/release/INSTALL-cPanel.txt", "INSTALL-cPanel.txt")
PY
SCRATCH="$(mktemp -d)"
trap 'rm -rf "$SCRATCH"' EXIT
python3 -c "import sys,zipfile; zipfile.ZipFile(sys.argv[1]).extractall(sys.argv[2])" "$OUT" "$SCRATCH"
for hidden in fmb-app/config/.htaccess fmb-app/storage/.htaccess fmb.com/.htaccess; do
  [ -f "$SCRATCH/$hidden" ] || { echo "MISSING hidden file in ZIP: $hidden" >&2; exit 1; }
done
bash php/tools/verify-release.sh "$SCRATCH/fmb-app" "$SCRATCH/fmb.com"

# The temporary preflight is a SEPARATE download: it is never part of the permanent folders.
PF="dist/fmb-preflight-TEMPORARY.zip"
rm -f "$PF"
python3 - "$PF" <<'PY'
import sys, zipfile
with zipfile.ZipFile(sys.argv[1], "w", zipfile.ZIP_DEFLATED) as z:
    z.write("php/release/fmb-preflight.php", "fmb-preflight-TEMP/fmb-preflight.php")
PY
# The placeholder token must still be in the shipped copy (the real one is typed on the host, never shipped).
python3 - "$PF" <<'PY'
import re, sys, zipfile
t = zipfile.ZipFile(sys.argv[1]).read('fmb-preflight-TEMP/fmb-preflight.php').decode()
assert 'REPLACE-WITH-YOUR-OWN-LONG-RANDOM-TOKEN' in t, 'token placeholder missing'
# A real call only: a line of code that calls phpinfo (comment lines are excluded).
assert not re.search(r'^(?!\s*(\*|//|#)).*\bphpinfo\s*\(', t, re.M), 'phpinfo call found'
print('preflight content checks: ok')
PY
# The temporary setup diagnostic is also a SEPARATE download (read-only; unpacks to fmb-diag/ beside fmb-app/).
DG="dist/fmb-diag-TEMPORARY.zip"
rm -f "$DG"
python3 - "$DG" <<'PY'
import re, sys, zipfile
with zipfile.ZipFile(sys.argv[1], "w", zipfile.ZIP_DEFLATED) as z:
    z.write("php/release/diag/diagnose.php", "fmb-diag/diagnose.php")
t = zipfile.ZipFile(sys.argv[1]).read('fmb-diag/diagnose.php').decode()
assert not re.search(r'^(?!\s*(\*|//|#)).*\bphpinfo\s*\(', t, re.M), 'phpinfo call found'
assert 'getMessage()' not in t, 'the diagnostic must not print exception messages'
print('diagnostic content checks: ok')
PY
echo "diagnostic: $DG"
sha256sum "$DG"
echo "preflight: $PF"
sha256sum "$PF"
echo "zip: $OUT ($(python3 -c "import zipfile,sys;print(len(zipfile.ZipFile(sys.argv[1]).namelist()))" "$OUT") entries)"
sha256sum "$OUT"
