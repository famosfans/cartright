#!/bin/sh
# Run the official WordPress "Plugin Check" (PCP) against the free core — the same
# automated review the wordpress.org submission runs. Goal: 0 errors.
# Usage: ./run.sh   (from tests/plugin-check/)
set -e
cd "$(dirname "$0")"

COMPOSE="docker compose -f docker-compose.yml"
WP="$COMPOSE exec -T cli php -d memory_limit=512M /usr/local/bin/wp --path=/var/www/html --allow-root"

cleanup() { $COMPOSE down -v >/dev/null 2>&1 || true; }
trap cleanup EXIT

echo "== boot db + cli =="
$COMPOSE down -v >/dev/null 2>&1 || true
$COMPOSE up -d
until $COMPOSE exec -T cli true 2>/dev/null; do sleep 2; done

echo "== install WordPress =="
$WP core download --force
$WP config create --dbhost=db --dbname=wp --dbuser=root --dbpass=root --force
$WP core install --url=http://localhost --title="HCR plugin-check" \
  --admin_user=admin --admin_password=admin --admin_email=admin@example.com --skip-email

echo "== install the EXACT shipping plugin (built dist if present, else raw files) =="
$COMPOSE exec -T -u root cli sh -c '
  P=/var/www/html/wp-content/plugins
  rm -rf $P/cartright
  if [ -d /plugin-src/dist/cartright ]; then
    cp -r /plugin-src/dist/cartright $P/cartright   # the real submission artifact
  else
    mkdir -p $P/cartright
    cp -r /plugin-src/cartright.php /plugin-src/src /plugin-src/assets \
          /plugin-src/readme.txt $P/cartright/
  fi
  chown -R 33:33 $P/cartright
'

echo "== install + activate Plugin Check =="
$WP plugin install plugin-check --activate

echo "== run Plugin Check (errors + warnings) =="
set +e
$WP plugin check cartright \
  --severity=5 --format=table 2>/tmp/pc.err | tee /tmp/pc.out
echo "--- warnings (severity>=4) ---"
$WP plugin check cartright --format=table 2>>/tmp/pc.err | tee /tmp/pc.full
set -e

echo
echo "== ERROR summary =="
if grep -qiE "\bERROR\b" /tmp/pc.full; then
  echo "❌ Plugin Check reported ERRORS:"
  grep -iE "\bERROR\b" /tmp/pc.full
  exit 1
else
  echo "✅ No ERRORS from Plugin Check."
fi
