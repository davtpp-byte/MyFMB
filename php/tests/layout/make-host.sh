#!/bin/bash
# CI ONLY. Builds a copy of the cPanel account layout from the two release folders:
#   <host>/fmb-app/                 <- dist/fmb-app   (private)
#   <host>/public_html/fmb.com/     <- dist/fmb.com   (public web folder)
#   <host>/public_html/...          <- a stand-in for the owner's EXISTING root .htaccess and a sibling site
# The stand-in root rules are NOT the owner's real rules. The real redacted copy must be reviewed before deploy.
#   bash php/tests/layout/make-host.sh <host-dir> <private-dir> <public-dir>
set -euo pipefail
HOST="${1:?host dir}"; PRIV="${2:?private dir}"; PUB="${3:?public dir}"
rm -rf "$HOST"
mkdir -p "$HOST/fmb-app" "$HOST/public_html/fmb.com"
cp -R "$PRIV/." "$HOST/fmb-app/"
cp -R "$PUB/." "$HOST/public_html/fmb.com/"
mkdir -p "$HOST/fmb-app/storage"
# Stand-in root .htaccess: directory listings off, dotfiles and config-like files denied, nothing else.
cat > "$HOST/public_html/.htaccess" <<'HT'
# STAND-IN for the existing root .htaccess (CI only).
Options -Indexes
<IfModule mod_rewrite.c>
  RewriteEngine On
  RewriteRule (^|/)\. - [F,L]
</IfModule>
<FilesMatch "\.(sql|env|log|ini|bak)$">
  Require all denied
</FilesMatch>
HT
echo '<!doctype html><title>root site</title><p>root site</p>' > "$HOST/public_html/index.html"
mkdir -p "$HOST/public_html/sibling/deep/route"
echo '<!doctype html><title>sibling site</title><p>sibling site</p>' > "$HOST/public_html/sibling/index.html"
echo '<!doctype html><title>sibling deep</title><p>sibling deep</p>' > "$HOST/public_html/sibling/deep/route/index.html"
echo "host ready: $HOST"
