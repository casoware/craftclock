#!/usr/bin/env bash
# Build dist/casoware-craftclock.zip, the file WordPress installs and the updater downloads.
# Usage: bin/build-zip.sh [tree-ish] [expected-version]
set -euo pipefail
cd "$(dirname "$0")/.."

ref="${1:-HEAD}"
expected="${2:-}"

header="$(git show "$ref:casoware-craftclock.php" | sed -nE 's/^ \* Version: (.+)$/\1/p')"
constant="$(git show "$ref:casoware-craftclock.php" | sed -nE "s/^define\( 'CWCC_VERSION', '([^']+)' \);.*/\1/p")"
stable="$(git show "$ref:readme.txt" | sed -nE 's/^Stable tag: (.+)$/\1/p')"
asset="$(git show "$ref:assets/js/blocks.asset.php" | sed -nE "s/^[[:space:]]*'version' => '([^']+)',.*/\1/p")"

[[ "$header" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo "Plugin header version is not x.y.z: '$header'" >&2; exit 1; }
for found in "$constant" "$stable" "$asset" "${expected:-$header}"; do
	if [[ "$found" != "$header" ]]; then
		echo "Versions differ: header=$header constant=$constant stable-tag=$stable asset=$asset expected=${expected:-any}" >&2
		exit 1
	fi
done

mkdir -p dist
git archive --format=zip --prefix=casoware-craftclock/ -o dist/casoware-craftclock.zip "$ref" \
	casoware-craftclock.php includes assets readme.txt LICENSE
echo "dist/casoware-craftclock.zip ($header)"
