#!/bin/sh
# Run the pure-PHP test suite via Docker (no local PHP needed).
# Usage: ./run-tests.sh
set -e
cd "$(dirname "$0")"

echo "== lint =="
docker run --rm -v "$PWD":/app -w /app php:8.2-cli sh -c '
  ec=0
  for f in cartright.php $(find src -name "*.php") $(find tests -name "*.php"); do
    out=$(php -l "$f" 2>&1)
    echo "$out" | grep -q "No syntax errors" || { echo "$out"; ec=1; }
  done
  exit $ec
'
echo "  all files OK"

echo "== unit tests (pure PHP, no WordPress) =="
for t in tests/*_test.php; do
  docker run --rm -v "$PWD":/app -w /app php:8.2-cli php "$t"
done

echo
echo "For the real-WordPress+WooCommerce integration test:  cd tests/integration && ./run.sh"
