#!/bin/bash
# Fails if a release folder contains anything that must not be uploaded, or lacks anything it needs.
#   bash php/tools/verify-release.sh <dir>
set -euo pipefail
DIR="${1:?usage: verify-release.sh <dir>}"
fail=0
bad() { echo "FORBIDDEN: $1" >&2; fail=1; }
miss() { echo "MISSING:   $1" >&2; fail=1; }

# 1. Paths that must never be uploaded.
for name in tests tools browser node_modules out golden fixtures .git .github assets-src; do
  while IFS= read -r p; do bad "$p"; done < <(find "$DIR" -name "$name" -print)
done
while IFS= read -r p; do bad "$p"; done < <(find "$DIR" \( -name '*.ts' -o -name '*.mjs' -o -name 'package*.json' -o -name 'tailwind*' \) -print)
while IFS= read -r p; do bad "$p"; done < <(find "$DIR" \( -name 'seed.php' -o -name 'ledger.php' -o -name 'telegram-child.php' -o -name 'clean-install.sh' -o -name 'require-tests.sh' -o -name 'run.php' \) -print)
while IFS= read -r p; do bad "$p (development view)"; done < <(find "$DIR" -path '*/views/dev*' -print)
# Databases, dumps, backups, archives and secrets.
while IFS= read -r p; do bad "$p"; done < <(find "$DIR" \( -name '*.db' -o -name '*.db-*' -o -name '*.sqlite*' -o -name '*.bak' -o -name '*.orig' -o -name '*.tgz' -o -name '*.tar*' -o -name '*.zip' -o -name '*.log' -o -name '*.lock' -o -name '*.pem' -o -name '*.key' \) -print)
while IFS= read -r p; do bad "$p"; done < <(find "$DIR" \( -name '.env' -o -name '.env.*' -o -name 'env.local' \) ! -name 'env.example' -print)
while IFS= read -r p; do case "$p" in */app/migrations/*) ;; *) bad "$p (SQL outside migrations)";; esac; done < <(find "$DIR" -name '*.sql' -print)

# 2. Secrets and test values must not be present in code.
if grep -rIl -e 'ci-root-password' -e 'Long-enough-password' -e 'Customer-password-1' -e 'BEGIN PRIVATE KEY' "$DIR" >/tmp/fmb-secret-hits 2>/dev/null && [ -s /tmp/fmb-secret-hits ]; then
  while IFS= read -r p; do bad "$p (contains a test or secret value)"; done < /tmp/fmb-secret-hits
fi
rm -f /tmp/fmb-secret-hits

# 3. Required files.
for f in public/index.php public/.htaccess public/assets/app.css app/bootstrap.php app/routes.php \
         app/migrations/0001_initial_schema.sql app/migrations/0002_features.sql \
         app/migrations/0003_bill_payments.sql app/migrations/0004_remaining_features.sql \
         bin/migrate.php bin/create-admin.php bin/worker.php bin/backfill-history.php \
         config/env.example config/.htaccess storage/.htaccess RELEASE.txt; do
  [ -f "$DIR/$f" ] || miss "$f"
done

# 4. Every PHP file must lint (when the php CLI is available).
if command -v php >/dev/null 2>&1; then
  while IFS= read -r p; do
    php -l "$p" >/dev/null || { echo "SYNTAX: $p" >&2; fail=1; }
  done < <(find "$DIR" -name '*.php' -print)
fi

if [ "$fail" -ne 0 ]; then
  echo "verify-release: FAILED" >&2
  exit 1
fi
echo "verify-release: ok ($(find "$DIR" -type f | wc -l) files)"
