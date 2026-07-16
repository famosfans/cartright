#!/bin/sh
# Build the exact distribution ZIP that gets uploaded to WordPress.org.
# Ships ONLY the runtime plugin (main file + src/ + assets/beacon.js + readme.txt).
# Excludes tests, dev docs, .gitignore, and .wordpress-org/ (listing images go to the
# SVN /assets directory after approval, NOT inside the plugin ZIP).
# Usage: ./build-dist.sh   → produces dist/cartright.zip
set -e
cd "$(dirname "$0")"

SLUG="cartright"
OUT="dist"
STAGE="$OUT/$SLUG"

rm -rf "$OUT"
mkdir -p "$STAGE/src" "$STAGE/assets"

# Shipping files only.
cp cartright.php "$STAGE/"
cp readme.txt "$STAGE/"
cp assets/beacon.js "$STAGE/assets/"
# copy the whole src/ tree
( cd src && find . -name '*.php' -print0 | while IFS= read -r -d '' f; do
    mkdir -p "../$STAGE/src/$(dirname "$f")"
    cp "$f" "../$STAGE/src/$f"
  done )

# Guard: make sure no stray dev files slipped in.
if find "$STAGE" \( -name '*test*' -o -name '.gitignore' -o -name 'README.md' -o -name 'run-tests.sh' \) | grep -q .; then
  echo "!! dev file leaked into dist:"; find "$STAGE" \( -name '*test*' -o -name '.gitignore' -o -name 'README.md' -o -name 'run-tests.sh' \)
  exit 1
fi

# Version sanity: header Version must equal readme Stable tag.
HV=$(grep -E '^\s*\*?\s*Version:' "$STAGE/cartright.php" | head -1 | sed -E 's/.*Version:[[:space:]]*//' | tr -d '\r')
ST=$(grep -E '^Stable tag:' "$STAGE/readme.txt" | sed -E 's/Stable tag:[[:space:]]*//' | tr -d '\r')
echo "header Version = $HV   readme Stable tag = $ST"
[ "$HV" = "$ST" ] || { echo "!! version mismatch (would fail .org stable_tag check)"; exit 1; }

# Zip it (folder-rooted, as .org expects).
( cd "$OUT" && zip -rq "$SLUG.zip" "$SLUG" )

echo "== dist contents =="
find "$STAGE" -type f | sort | sed "s#^$OUT/##"
echo
echo "== zip =="
ls -la "$OUT/$SLUG.zip"
echo "✅ built $OUT/$SLUG.zip"
