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
# CI ONLY overlay: the simulator view is removed from the release (build-release.sh) on purpose. The test host
# needs it, because the browser flows press the simulator under a development environment. Shipped folders never get it.
REPO_ROOT="$(cd "$(dirname "$0")/../../.." && pwd)"
mkdir -p "$HOST/fmb-app/app/views/dev"
cp "$REPO_ROOT/php/app/views/dev/"*.php "$HOST/fmb-app/app/views/dev/"
# The owner's EXACT existing root .htaccess (received from the host). It is copied byte-for-byte and never edited.
# The host's own file must be compared with this fixture before any install (see docs/cpanel-deployment.md, section 0).
REPO_ROOT_FIXTURE="$(cd "$(dirname "$0")/../.." && pwd)/tests/fixtures/owner-public_html.htaccess"
cp "$REPO_ROOT_FIXTURE" "$HOST/public_html/.htaccess"
cmp -s "$REPO_ROOT_FIXTURE" "$HOST/public_html/.htaccess" || { echo "root .htaccess copy differs from the owner's file" >&2; exit 1; }
echo '<!doctype html><title>root site</title><p>root site</p>' > "$HOST/public_html/index.html"
mkdir -p "$HOST/public_html/sibling/deep/route"
echo '<!doctype html><title>sibling site</title><p>sibling site</p>' > "$HOST/public_html/sibling/index.html"
echo '<!doctype html><title>sibling deep</title><p>sibling deep</p>' > "$HOST/public_html/sibling/deep/route/index.html"
echo "host ready: $HOST"
