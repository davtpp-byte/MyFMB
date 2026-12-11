#!/bin/bash
# Fails if a release folder holds anything that must not be uploaded, or lacks anything it needs.
#   bash php/tools/verify-release.sh <private-dir> <public-dir>
#   private-dir = dist/fmb-app   (-> ~/fmb-app)
#   public-dir  = dist/fmb.com   (-> ~/public_html/fmb.com)
set -euo pipefail
PRIV="${1:?usage: verify-release.sh <private-dir> <public-dir>}"
PUB="${2:?usage: verify-release.sh <private-dir> <public-dir>}"
fail=0
bad() { echo "FORBIDDEN: $1" >&2; fail=1; }
miss() { echo "MISSING:   $1" >&2; fail=1; }
TMPLIST="$(mktemp)"
trap 'rm -f "$TMPLIST"' EXIT

for DIR in "$PRIV" "$PUB"; do
  # 1. Paths that must never be uploaded.
  for name in tests tools browser node_modules out golden fixtures .git .github assets-src; do
    while IFS= read -r p; do bad "$p"; done < <(find "$DIR" -name "$name" -print)
  done
  while IFS= read -r p; do bad "$p"; done < <(find "$DIR" \( -name '*.ts' -o -name '*.mjs' -o -name 'package*.json' -o -name 'tailwind*' \) -print)
  while IFS= read -r p; do bad "$p"; done < <(find "$DIR" \( -name 'seed.php' -o -name 'ledger.php' -o -name 'telegram-child.php' -o -name 'clean-install.sh' -o -name 'require-tests.sh' -o -name 'run.php' -o -name 'router*.php' \) -print)
  while IFS= read -r p; do bad "$p (development view)"; done < <(find "$DIR" -path '*/views/dev*' -print)
  # Databases, dumps, backups, archives and secrets.
  while IFS= read -r p; do bad "$p"; done < <(find "$DIR" \( -name '*.db' -o -name '*.db-*' -o -name '*.sqlite*' -o -name '*.bak' -o -name '*.orig' -o -name '*.tgz' -o -name '*.tar*' -o -name '*.zip' -o -name '*.log' -o -name '*.lock' -o -name '*.pem' -o -name '*.key' \) -print)
  while IFS= read -r p; do bad "$p"; done < <(find "$DIR" \( -name '.env' -o -name '.env.*' -o -name 'env.local' \) ! -name 'env.example' -print)
  while IFS= read -r p; do case "$p" in */app/migrations/*) ;; *) bad "$p (SQL outside migrations)";; esac; done < <(find "$DIR" -name '*.sql' -print)
  # 2. Secrets and test values must not be present in code.
  if grep -rIl -e 'ci-root-password' -e 'Long-enough-password' -e 'Customer-password-1' -e 'BEGIN PRIVATE KEY' "$DIR" >"$TMPLIST" 2>/dev/null && [ -s "$TMPLIST" ]; then
    while IFS= read -r p; do bad "$p (contains a test or secret value)"; done < "$TMPLIST"
  fi
done

# 3. The private folder must hold no web entry point and no public folder.
[ ! -e "$PRIV/public" ] || bad "$PRIV/public (the web folder is uploaded separately)"
while IFS= read -r p; do bad "$p (web entry point in the private folder)"; done < <(find "$PRIV" -maxdepth 1 -name '*.php' -print)

# 4. The public folder is an allowlist: only the entry point, its .htaccess, and static assets.
while IFS= read -r p; do
  rel="${p#"$PUB"/}"
  case "$rel" in
    index.php|.htaccess|RELEASE.txt) ;;
    assets/*.css|assets/*.svg|assets/*.png|assets/*.jpg|assets/*.jpeg|assets/*.ico|assets/*.webp) ;;
    assets/shell.js) ;;  # the one script the pages load (services sheet); exact name only
    assets) ;;
    *) bad "$p (not on the public allowlist)";;
  esac
done < <(find "$PUB" -mindepth 1 \( -type f -o -type d \) -print)

# 5. Required files.
for f in app/bootstrap.php app/routes.php \
         app/migrations/0001_initial_schema.sql app/migrations/0002_features.sql \
         app/migrations/0003_bill_payments.sql app/migrations/0004_remaining_features.sql \
         app/migrations/0005_admin_mfa_optout.sql \
         bin/migrate.php bin/create-admin.php bin/setup-once.php bin/worker.php bin/backfill-history.php \
         config/env.example config/.htaccess storage/.htaccess RELEASE.txt; do
  [ -f "$PRIV/$f" ] || miss "$PRIV/$f"
done
for f in index.php .htaccess assets/app.css; do
  [ -f "$PUB/$f" ] || miss "$PUB/$f"
done

# 6. Every PHP file must lint (when the php CLI is available).
if command -v php >/dev/null 2>&1; then
  while IFS= read -r p; do
    php -l "$p" >/dev/null || { echo "SYNTAX: $p" >&2; fail=1; }
  done < <(find "$PRIV" "$PUB" -name '*.php' -print)
fi

if [ "$fail" -ne 0 ]; then
  echo "verify-release: FAILED" >&2
  exit 1
fi
echo "verify-release: ok ($(find "$PRIV" -type f | wc -l) private files, $(find "$PUB" -type f | wc -l) public files)"
