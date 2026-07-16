#!/bin/sh
# Real-browser E2E: prove honest-tracking separates a real Chromium session (VERIFIED)
# from a curl direct add-to-cart (SUSPICIOUS) on a served WooCommerce store.
# Usage: ./run.sh   (from tests/e2e/)
set -e
cd "$(dirname "$0")"

COMPOSE="docker compose -f docker-compose.yml"
WP="$COMPOSE exec -T cli php -d memory_limit=512M /usr/local/bin/wp --path=/var/www/html --allow-root"

cleanup() { $COMPOSE down -v >/dev/null 2>&1 || true; }
trap cleanup EXIT

echo "== boot db + web + cli + pw =="
$COMPOSE down -v >/dev/null 2>&1 || true
$COMPOSE up -d

echo "== wait for cli + wp-config (web populates the volume) =="
until $COMPOSE exec -T cli true 2>/dev/null; do sleep 2; done
until $COMPOSE exec -T cli test -f /var/www/html/wp-config.php 2>/dev/null; do sleep 2; done

echo "== install WordPress + WooCommerce =="
$WP core is-installed 2>/dev/null || $WP core install --url=http://web --title="HCR e2e" \
  --admin_user=admin --admin_password=admin --admin_email=admin@example.com --skip-email
$WP rewrite structure '/%postname%/' --hard >/dev/null 2>&1 || true
$WP rewrite flush --hard >/dev/null 2>&1 || true
$WP plugin is-active woocommerce 2>/dev/null || $WP plugin install woocommerce --activate

echo "== REST reachability check =="
$COMPOSE exec -T cli php -r '$h=@get_headers("http://web/wp-json/"); echo ($h && strpos($h[0],"200")!==false) ? "REST_OK ".$h[0]."\n" : "REST_PROBLEM ".($h[0]??"no-response")."\n";'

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

echo "== create a simple product =="
PRODUCT_ID=$($WP wc product create --name="Test Widget" --type=simple --regular_price=19 \
  --status=publish --user=1 --porcelain | tr -d '\r')
PRODUCT_URL=$($WP eval "echo get_permalink($PRODUCT_ID);" | tr -d '\r')
echo "product id = $PRODUCT_ID  url = $PRODUCT_URL"

echo "== clear tracking tables for a clean run =="
$WP db query "DELETE FROM wp_cartright_carts" >/dev/null 2>&1 || true
$WP db query "DELETE FROM wp_cartright_signals" >/dev/null 2>&1 || true

echo "== install playwright + its matching chromium (self-consistent) =="
# The mcr image ships some browsers but not the npm package, and versions can drift.
# Install a pinned playwright and let it fetch its exact matching chromium into a
# writable path — decoupled from whatever the image preinstalled.
$COMPOSE exec -T -e PLAYWRIGHT_BROWSERS_PATH=/tmp/pw pw sh -c \
  'cd /test && npm i playwright@1.61.1 --no-save --no-audit --no-fund >/tmp/npm.log 2>&1 && npx playwright install chromium >>/tmp/npm.log 2>&1 || { tail -25 /tmp/npm.log; exit 1; }'

echo "== (1) REAL BROWSER: Chromium loads product page + adds to cart =="
$COMPOSE exec -T -e PLAYWRIGHT_BROWSERS_PATH=/tmp/pw -e NODE_PATH=/test/node_modules \
  -e PRODUCT_ID="$PRODUCT_ID" -e PRODUCT_URL="$PRODUCT_URL" -e BASE=http://web pw node /test/browser-test.js

echo "== (2) CURL DIRECT: bot add-to-cart, no JS, no beacon =="
$COMPOSE exec -T cli php -r '
  $ctx = stream_context_create(["http" => ["method" => "GET", "header" => "User-Agent: curl/8.4.0", "timeout" => 15, "ignore_errors" => true]]);
  @file_get_contents("http://web/?add-to-cart='"$PRODUCT_ID"'", false, $ctx);
  echo isset($http_response_header[0]) ? $http_response_header[0] . "\n" : "no-response\n";
'

echo "== assert classification =="
$COMPOSE exec -T -u root cli sh -c 'cp /plugin-src/tests/e2e/assert.php /tmp/assert.php'
OUT=$($WP eval-file /tmp/assert.php)
echo "$OUT"

echo "$OUT" | grep -q "E2E_OK" && { echo "== ✅ real-browser E2E passed =="; exit 0; } || { echo "== ❌ E2E failed =="; exit 1; }
