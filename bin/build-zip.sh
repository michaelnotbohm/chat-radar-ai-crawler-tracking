#!/usr/bin/env bash
# Build the distributable plugin zip.
#
#   bin/build-zip.sh
#
# Output:
#   dist/build/chat-radar-ai-crawler-tracking/   staged plugin files
#   dist/chat-radar-ai-crawler-tracking-<version>.zip
#
# The file set is the repository minus everything listed in .distignore.
# crai-config.json is always excluded: the Chat Radar app adds it to its own
# copy of the zip (see bin/bundle-for-app.mjs).
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
SLUG="chat-radar-ai-crawler-tracking"
MAIN="$ROOT/$SLUG.php"

VERSION="$(sed -n 's/^ \* Version:[[:space:]]*\([0-9][0-9.]*\).*$/\1/p' "$MAIN" | head -n 1)"
STABLE="$(sed -n 's/^Stable tag:[[:space:]]*\([0-9][0-9.]*\).*$/\1/p' "$ROOT/readme.txt" | head -n 1)"
CONST="$(sed -n "s/^define( 'CRAI_VERSION', '\([0-9][0-9.]*\)' );$/\1/p" "$MAIN" | head -n 1)"

if [[ -z "$VERSION" || "$VERSION" != "$STABLE" || "$VERSION" != "$CONST" ]]; then
	echo "Version mismatch: header=$VERSION readme Stable tag=$STABLE CRAI_VERSION=$CONST" >&2
	exit 1
fi

DIST="$ROOT/dist"
STAGE="$DIST/build/$SLUG"
ZIP="$DIST/$SLUG-$VERSION.zip"

rm -rf "$DIST/build" "$ZIP"
mkdir -p "$STAGE"

rsync -a --delete --exclude-from="$ROOT/.distignore" --exclude='crai-config.json' --exclude='.DS_Store' "$ROOT/" "$STAGE/"

# Fail if anything hidden slipped through (Plugin Check rejects hidden files).
if find "$STAGE" -name '.*' -not -path "$STAGE" | grep -q .; then
	echo "Hidden files in build:" >&2
	find "$STAGE" -name '.*' -not -path "$STAGE" >&2
	exit 1
fi

# Deterministic timestamps and ordering so repeated builds are identical.
find "$STAGE" -exec touch -h -t 202601010000 {} +
(
	cd "$DIST/build"
	find "$SLUG" -type f | LC_ALL=C sort | TZ=UTC zip -X -q -@ "$ZIP"
)

echo "Built $ZIP"
unzip -Z1 "$ZIP"
