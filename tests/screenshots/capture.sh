#!/bin/sh
# Capture real wp-admin screenshots for the WordPress.org listing.
# Boots a served WooCommerce, installs both plugins, seeds honest tracking data + a Pro
# license, then drives Chromium (Playwright) to screenshot the dashboard.
# Usage: ./capture.sh   (from tests/screenshots/)
set -e
cd "$(dirname "$0")"

COMPOSE="docker compose -f docker-compose.yml"
WP="$COMPOSE exec -T cli php -d memory_limit=512M /usr/local/bin/wp --path=/var/www/html --allow-root"

cleanup() { $COMPOSE down -v >/dev/null 2>&1 || true; }
trap cleanup EXIT

mkdir -p out

echo "== boot db + web + cli + pw =="
$COMPOSE down -v >/dev/null 2>&1 || true
$COMPOSE up -d

echo "== wait for cli + wp-config =="
until $COMPOSE exec -T cli true 2>/dev/null; do sleep 2; done
until $COMPOSE exec -T cli test -f /var/www/html/wp-config.php 2>/dev/null; do sleep 2; done

echo "== install WordPress + WooCommerce =="
$WP core is-installed 2>/dev/null || $WP core install --url=http://web --title="Cartright" \
  --admin_user=admin --admin_password=admin --admin_email=admin@example.com --skip-email
$WP rewrite structure '/%postname%/' --hard >/dev/null 2>&1 || true
$WP rewrite flush --hard >/dev/null 2>&1 || true
$WP plugin is-active woocommerce 2>/dev/null || $WP plugin install woocommerce --activate

echo "== install core + pro plugins =="
$COMPOSE exec -T -u root cli sh -c '
  P=/var/www/html/wp-content/plugins
  rm -rf $P/cartright $P/honest-cart-recovery-pro
  mkdir -p $P/cartright $P/honest-cart-recovery-pro
  cp -r /plugin-src/cartright.php /plugin-src/src /plugin-src/assets $P/cartright/
  cp -r /pro-src/honest-cart-recovery-pro.php /pro-src/src $P/honest-cart-recovery-pro/
  chown -R 33:33 $P/cartright $P/honest-cart-recovery-pro
'
$WP plugin activate cartright honest-cart-recovery-pro

echo "== provision an ephemeral Pro license (test keypair, never the prod key) =="
GEN=$($COMPOSE exec -T cli php /pro-src/bin/generate-license.php --genkeys)
TESTPUB=$(echo "$GEN"  | awk '/^PUBLIC/{print $NF}')
TESTPRIV=$(echo "$GEN" | awk '/^PRIVATE/{print $NF}')
[ -n "$TESTPUB" ] && [ -n "$TESTPRIV" ] || { echo "!! keygen failed"; exit 1; }
$WP config set HCR_LICENSE_PUBKEY "$TESTPUB" >/dev/null
SIGNED=$($COMPOSE exec -T cli php /pro-src/bin/generate-license.php --priv "$TESTPRIV" --plan lifetime --sites 1 --id ord_shots)
TESTKEY=$(echo "$SIGNED" | awk '/^KEY:/{print $NF}')
[ -n "$TESTKEY" ] || { echo "!! signing failed"; exit 1; }

echo "== take the store out of 'coming soon' mode (clean screenshots) =="
$WP option update woocommerce_coming_soon 'no' >/dev/null 2>&1 || true
$WP option update woocommerce_store_pages_only 'no' >/dev/null 2>&1 || true

echo "== seed honest tracking data + activate license =="
$COMPOSE exec -T -u root cli sh -c 'cp /plugin-src/tests/screenshots/seed.php /tmp/seed.php'
$COMPOSE exec -T -e HCR_TEST_KEY="$TESTKEY" cli \
  php -d memory_limit=512M /usr/local/bin/wp --path=/var/www/html --allow-root eval-file /tmp/seed.php

echo "== install playwright + matching chromium =="
$COMPOSE exec -T -e PLAYWRIGHT_BROWSERS_PATH=/tmp/pw pw sh -c \
  'cd /test && npm i playwright@1.61.1 --no-save --no-audit --no-fund >/tmp/npm.log 2>&1 && npx playwright install chromium >>/tmp/npm.log 2>&1 || { tail -25 /tmp/npm.log; exit 1; }'

echo "== capture screenshots =="
$COMPOSE exec -T -e PLAYWRIGHT_BROWSERS_PATH=/tmp/pw -e NODE_PATH=/test/node_modules \
  -e BASE=http://web -e OUT=/test/out pw node /test/shoot.js

echo "== screenshots written to tests/screenshots/out/ =="
ls -la out/
