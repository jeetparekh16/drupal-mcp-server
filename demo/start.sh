#!/usr/bin/env bash
# Container entrypoint: rebuild the demo site from the seed, then serve it.
set -euo pipefail
SITE="${SITE:-/srv/site}"
if ! "$(dirname "$0")/setup.sh" "$SITE" > /tmp/setup.log 2>&1; then
  cat /tmp/setup.log
  exit 1
fi
tail -8 /tmp/setup.log
# Behind a hosting platform's HTTPS proxy: accept its host name and trust
# X-Forwarded-Proto, so OAuth metadata advertises https URLs.
cat >> "$SITE/web/sites/default/settings.php" <<'PHP'
$settings['trusted_host_patterns'] = ['.*'];
$settings['reverse_proxy'] = TRUE;
$settings['reverse_proxy_addresses'] = [$_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'];
PHP
cd "$SITE/web"
exec php -S "0.0.0.0:${PORT:-8080}" .ht.router.php
