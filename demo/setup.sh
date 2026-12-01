#!/usr/bin/env bash
# Builds a Drupal 11 demo site with MCP Gateway installed and seeded.
#
#   ./demo/setup.sh [target-dir]      (default: ./mcp-demo-site)
#
# Needs PHP 8.3+ with pdo_sqlite and gd, and Composer. Uses SQLite, so no
# database server is required. Prints the admin login and two MCP tokens.
set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
MODULE="$(dirname "$HERE")"
TARGET="${1:-$PWD/mcp-demo-site}"
ADMIN_PASS="${ADMIN_PASS:-$(php -r 'echo bin2hex(random_bytes(8));')}"
SITE_NAME="${SITE_NAME:-Community Health Resource Hub}"
export COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_NO_INTERACTION=1

if [ ! -d "$TARGET/web/core" ]; then
  composer create-project drupal/recommended-project:^11 "$TARGET"
  composer --working-dir="$TARGET" require drush/drush
fi
cd "$TARGET"
DRUSH="$TARGET/vendor/bin/drush"

mkdir -p web/modules/custom db
rm -rf web/modules/custom/mcp_gateway
mkdir web/modules/custom/mcp_gateway
# Copy the module without the demo folder or git metadata.
tar -C "$MODULE" --exclude=./demo --exclude=./.git --exclude=./mcp-demo-site -cf - . | tar -C web/modules/custom/mcp_gateway -xf -

chmod -R u+w web/sites/default 2>/dev/null || true
rm -f web/sites/default/settings.php db/site.sqlite

cd web
"$DRUSH" site:install core/recipes/standard -y \
  --db-url="sqlite://localhost/$TARGET/db/site.sqlite" \
  --site-name="$SITE_NAME" --account-name=admin --account-pass="$ADMIN_PASS"
# Apply the content model recipes explicitly so article and page always exist.
for recipe in page_content_type article_content_type article_tags basic_html_format_editor full_html_format_editor content_editor_role; do
  "$DRUSH" recipe "core/recipes/$recipe" >/dev/null
done
"$DRUSH" en mcp_gateway -y
# The public demo console: demo sites only.
rm -rf "$TARGET/web/modules/custom/mcp_demo"
cp -r "$HERE/mcp_demo" "$TARGET/web/modules/custom/mcp_demo"
"$DRUSH" en mcp_demo -y
"$DRUSH" cr
TOKEN_FILE="$TARGET/db/tokens.json" "$DRUSH" php:script "$HERE/seed.php"
"$DRUSH" cr

cat <<EOF

Demo site ready in $TARGET
  Start it:  cd $TARGET/web && php -S 127.0.0.1:8080 .ht.router.php
  Admin:     admin / $ADMIN_PASS
  Console:   http://127.0.0.1:8080/try (no login)
  Demo:      maria / maria-demo (AI editor), sam / sam-demo (read only)
  Tokens:    $TARGET/db/tokens.json
  Smoke test (server running):  TOKEN_FILE=$TARGET/db/tokens.json $HERE/smoke.sh
EOF
