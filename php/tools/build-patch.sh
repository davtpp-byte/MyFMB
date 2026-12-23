#!/bin/bash
# Builds an INCREMENTAL cPanel package: only the deployable files that differ between two commits.
#   bash php/tools/build-patch.sh <base-commit> <tip-commit> <package-name> <output-dir>
#
# Deployable = php/app and php/public, minus the development-only views (as build-release.sh does). Tests, tools,
# browser checks and CI files are never included. Each file keeps its cPanel destination:
#   php/app/...    -> ~/fmb-app/app/...
#   php/public/... -> ~/public_html/fmb.com/...
# The script stops if the change set contains a migration (a schema change needs its own review and the host's
# installed set checked first), a deletion (removed files are never removed by copying), or a file outside the two
# deployable trees. Set ALLOW_MIGRATIONS=1 only after that review.
# Output: <output-dir>/<package-name>.zip with the files, SHA256SUMS.txt, package.patch and README.txt.
# ORDER_FILE=<path> adds PACKAGE-ORDER.md (dependencies and install order) to the ZIP root.
# The ZIP is extracted to a scratch folder and every file is compared byte-for-byte with the tip commit, and every
# hash is re-checked, before the script reports success.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
cd "$ROOT"
BASE="${1:?base commit}"; TIP="${2:?tip commit}"; NAME="${3:?package name}"; OUTDIR="${4:?output dir}"
BASE_SHA="$(git rev-parse --verify "${BASE}^{commit}")"
TIP_SHA="$(git rev-parse --verify "${TIP}^{commit}")"

# The Telegram registration helper is the one file outside app/ and public/ that is deployed (to ~/fmb-app/bin).
HELPER=php/bin/telegram-register-webhook.php
ALL="$(git diff --no-renames --name-status "$BASE_SHA" "$TIP_SHA" -- php/app php/public $HELPER)"
if printf '%s\n' "$ALL" | grep -q '^D'; then
  echo "build-patch: the change set deletes a file. Deletions are reviewed by hand, not packaged:" >&2
  printf '%s\n' "$ALL" | grep '^D' >&2
  exit 1
fi
FILES="$(printf '%s\n' "$ALL" | awk 'NF {print $2}' | grep -v '^php/app/views/dev/' || true)"
if [ "${EXCLUDE_MIGRATIONS:-0}" = "1" ]; then
  # A migration ships in its own package (installed first). This package carries the code only.
  FILES="$(printf '%s\n' "$FILES" | grep -v '^php/app/migrations/' || true)"
fi
if [ -z "$FILES" ]; then
  echo "build-patch: no deployable file changed between $BASE_SHA and $TIP_SHA. No package is built." >&2
  exit 2
fi
MIGRATIONS="$(printf '%s\n' "$FILES" | grep '^php/app/migrations/' || true)"
if [ -n "$MIGRATIONS" ] && [ "${ALLOW_MIGRATIONS:-0}" != "1" ]; then
  echo "build-patch: the change set includes migrations. Review them against the host's installed set first:" >&2
  printf '%s\n' "$MIGRATIONS" >&2
  exit 1
fi

STAGE="$(mktemp -d)"
VER="$(mktemp -d)"
trap 'rm -rf "$STAGE" "$VER"' EXIT
PKG="$STAGE/$NAME"
mkdir -p "$PKG"
while IFS= read -r f; do
  case "$f" in
    php/app/*)    dest="fmb-app/app/${f#php/app/}" ;;
    php/public/*) dest="fmb.com/${f#php/public/}" ;;
    php/bin/telegram-register-webhook.php) dest="fmb-app/bin/telegram-register-webhook.php" ;;
    *) echo "build-patch: not a deployable path: $f" >&2; exit 1 ;;
  esac
  mkdir -p "$(dirname "$PKG/$dest")"
  git show "$TIP_SHA:$f" > "$PKG/$dest"
done <<< "$FILES"

# Hashes and cPanel destinations, one line per file.
python3 - "$PKG" <<'PY'
import hashlib, os, sys
pkg = sys.argv[1]
rows = []
for dp, dn, fn in os.walk(pkg):
    for f in fn:
        rel = os.path.relpath(os.path.join(dp, f), pkg).replace(os.sep, "/")
        if rel.startswith("fmb-app/app/"):
            dest = "~/fmb-app/app/" + rel[len("fmb-app/app/"):]
        elif rel.startswith("fmb-app/bin/"):
            dest = "~/fmb-app/bin/" + rel[len("fmb-app/bin/"):]
        else:
            dest = "~/public_html/fmb.com/" + rel[len("fmb.com/"):]
        rows.append((dest, hashlib.sha256(open(os.path.join(dp, f), "rb").read()).hexdigest()))
with open(os.path.join(pkg, "SHA256SUMS.txt"), "w") as out:
    for dest, h in sorted(rows):
        out.write(f"{h}  {dest}\n")
PY

git diff --no-renames "$BASE_SHA" "$TIP_SHA" -- $FILES > "$PKG/package.patch"

{
  echo "Incremental package: $NAME"
  echo "Base commit: $BASE_SHA"
  echo "Tip commit:  $TIP_SHA"
  echo ""
  echo "Replace each file below with the same name at its destination. Nothing else is copied."
  echo "Do not touch ~/fmb-app/config/.env, ~/fmb-app/storage/, the database, or the owner's root public_html/.htaccess."
  echo "Compare each file's SHA-256 with SHA256SUMS.txt (sha256sum on the host, if available)."
  if [ -n "${ORDER_FILE:-}" ]; then echo "Install packages in the order given in PACKAGE-ORDER.md."; else echo "Install order and steps: see INSTALL-INCREMENT.md (not part of this ZIP)."; fi
  echo "After replacing shared-site files, hard-refresh the browser (Ctrl+F5) so app.css and shell.js are fetched again."
  echo ""
  echo "Files:"
  sed 's/^/  /' "$PKG/SHA256SUMS.txt"
} > "$PKG/README.txt"

# Optional install-order document (ORDER_FILE=<path>): copied to the ZIP root as PACKAGE-ORDER.md. It is not a deployable
# file, so it has no cPanel destination and is not in SHA256SUMS; it is included so the README's reference resolves.
if [ -n "${ORDER_FILE:-}" ]; then
  [ -f "$ORDER_FILE" ] || { echo "build-patch: ORDER_FILE not found: $ORDER_FILE" >&2; exit 1; }
  cp "$ORDER_FILE" "$PKG/PACKAGE-ORDER.md"
fi

mkdir -p "$OUTDIR"
ZIP="$OUTDIR/$NAME.zip"
rm -f "$ZIP"
python3 - "$PKG" "$ZIP" <<'PY'
import os, sys, zipfile
pkg, out = sys.argv[1], sys.argv[2]
with zipfile.ZipFile(out, "w", zipfile.ZIP_DEFLATED) as z:
    for name in ["README.txt", "SHA256SUMS.txt", "package.patch"] + (["PACKAGE-ORDER.md"] if os.path.exists(os.path.join(pkg, "PACKAGE-ORDER.md")) else []):
        z.write(os.path.join(pkg, name), name)
    for root in ["fmb-app", "fmb.com"]:
        for dp, dn, fn in os.walk(os.path.join(pkg, root)):
            dn.sort()
            for f in sorted(fn):
                full = os.path.join(dp, f)
                z.write(full, os.path.relpath(full, pkg).replace(os.sep, "/"))
PY

# Verify: extract, compare every file byte-for-byte with the tip commit, and re-check every hash.
unzip -q "$ZIP" -d "$VER"
while IFS= read -r p; do
  case "$p" in
    fmb-app/app/*) src="php/app/${p#fmb-app/app/}" ;;
    fmb.com/*)     src="php/public/${p#fmb.com/}" ;;
    fmb-app/bin/telegram-register-webhook.php) src="php/bin/telegram-register-webhook.php" ;;
    *) continue ;;
  esac
  git show "$TIP_SHA:$src" | cmp -s - "$VER/$p" || { echo "build-patch: $p differs from $TIP_SHA:$src" >&2; exit 1; }
done < <(cd "$VER" && find fmb-app fmb.com -type f | sort)
python3 - "$VER" <<'PY'
import hashlib, os, sys
root = sys.argv[1]
bad = 0
for line in open(os.path.join(root, "SHA256SUMS.txt")):
    h, dest = line.rstrip("\n").split("  ", 1)
    if dest.startswith("~/fmb-app/app/"):
        rel = "fmb-app/app/" + dest[len("~/fmb-app/app/"):]
    elif dest.startswith("~/fmb-app/bin/"):
        rel = "fmb-app/bin/" + dest[len("~/fmb-app/bin/"):]
    elif dest.startswith("~/public_html/fmb.com/"):
        rel = "fmb.com/" + dest[len("~/public_html/fmb.com/"):]
    else:
        print("build-patch: unknown destination " + dest)
        bad = 1
        continue
    if hashlib.sha256(open(os.path.join(root, rel), "rb").read()).hexdigest() != h:
        print("build-patch: hash mismatch " + rel)
        bad = 1
sys.exit(bad)
PY
COUNT="$(printf '%s\n' "$FILES" | wc -l | tr -d ' ')"
echo "build-patch: $ZIP ok ($COUNT deployable files; base $BASE_SHA; tip $TIP_SHA)"
echo "sha256 $(sha256sum "$ZIP" | cut -d' ' -f1)"
