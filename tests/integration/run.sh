#!/bin/sh
# End-to-end integration test on a REAL WordPress + WooCommerce (via Docker).
# Usage: ./run.sh   (from tests/integration/)
set -e
cd "$(dirname "$0")"

COMPOSE="docker compose -f docker-compose.yml"
# Invoke the wp-cli phar directly with a raised memory limit — the wp wrapper does not
# reliably honor WP_CLI_PHP_ARGS in this image, and WP extraction needs > 128M.
WP="$COMPOSE exec -T cli php -d memory_limit=512M /usr/local/bin/wp --path=/var/www/html --allow-root"

cleanup() { $COMPOSE down -v >/dev/null 2>&1 || true; }
trap cleanup EXIT

echo "== boot db + cli =="
$COMPOSE down -v >/dev/null 2>&1 || true
$COMPOSE up -d

echo "== wait for cli container =="
until $COMPOSE exec -T cli true 2>/dev/null; do sleep 2; done

echo "== install WordPress =="
$WP core download --force
$WP config create --dbhost=db --dbname=wp --dbuser=root --dbpass=root --force
$WP core install --url=http://localhost --title="HCR itest" \
  --admin_user=admin --admin_password=admin --admin_email=admin@example.com --skip-email

echo "== install + activate WooCommerce =="
$WP plugin install woocommerce --activate

echo "== install free core + pro add-on (copy from read-only mounts) =="
$COMPOSE exec -T -u root cli sh -c '
  P=/var/www/html/wp-content/plugins
  rm -rf $P/cartright $P/honest-cart-recovery-pro
  mkdir -p $P/cartright $P/honest-cart-recovery-pro
  cp -r /plugin-src/cartright.php /plugin-src/src /plugin-src/assets $P/cartright/
  cp -r /pro-src/honest-cart-recovery-pro.php /pro-src/src $P/honest-cart-recovery-pro/
  chown -R 33:33 $P/cartright $P/honest-cart-recovery-pro
'
$WP plugin activate cartright
$WP plugin activate honest-cart-recovery-pro

echo "== provision an ephemeral test license keypair =="
# The license test must be self-contained and INDEPENDENT of the embedded production
# public key (a prod-signed key must never live in the repo). So: generate a throwaway
# Ed25519 keypair, override HCR_LICENSE_PUBKEY (plugin uses defined()||define()) with the
# test public key via wp-config, then sign a Lifetime key with the matching private key.
GEN=$($COMPOSE exec -T cli php /pro-src/bin/generate-license.php --genkeys)
TESTPUB=$(echo "$GEN"  | awk '/^PUBLIC/{print $NF}')
TESTPRIV=$(echo "$GEN" | awk '/^PRIVATE/{print $NF}')
[ -n "$TESTPUB" ] && [ -n "$TESTPRIV" ] || { echo "!! keygen failed"; exit 1; }
$WP config set HCR_LICENSE_PUBKEY "$TESTPUB" >/dev/null
SIGNED=$($COMPOSE exec -T cli php /pro-src/bin/generate-license.php --priv "$TESTPRIV" --plan lifetime --sites 1 --id ord_itest)
TESTKEY=$(echo "$SIGNED" | awk '/^KEY:/{print $NF}')
[ -n "$TESTKEY" ] || { echo "!! signing failed"; exit 1; }

echo "== run integration scenario =="
$COMPOSE exec -T -u root cli sh -c 'cp /plugin-src/tests/integration/scenario.php /tmp/scenario.php'
OUT=$($COMPOSE exec -T -e HCR_TEST_KEY="$TESTKEY" cli \
  php -d memory_limit=512M /usr/local/bin/wp --path=/var/www/html --allow-root eval-file /tmp/scenario.php)
echo "$OUT"

echo "$OUT" | grep -q "INTEGRATION_OK" && { echo "== ✅ integration passed =="; exit 0; } || { echo "== ❌ integration failed =="; exit 1; }
