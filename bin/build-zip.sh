#!/usr/bin/env bash
# Builds the installable plugin zip from a git ref. Only needs git: no
# WordPress and no WP-CLI. The working copy is not touched, and uncommitted
# changes are not included.
#
#   bin/build-zip.sh [ref] [output.zip]
#
#   ref         what to package (default: origin/main, fetched first)
#   output.zip  default: /tmp/nube360-for-woocommerce.zip
#
# The files left out are the ones listed in .distignore of that ref.

set -euo pipefail

slug=nube360-for-woocommerce
ref=${1:-origin/main}
output=${2:-/tmp/$slug.zip}
[[ $output == /* ]] || output="$PWD/$output"

cd "$(dirname "$0")/.."

[[ $ref != origin/* ]] || git fetch -q origin
git rev-parse -q --verify "$ref^{commit}" >/dev/null || { echo "Unknown git ref: $ref" >&2; exit 1; }

# git rejects an exclusion that matches nothing, so only list what the ref has.
excludes=()
while IFS= read -r path; do
	[[ -z $path || $path == \#* ]] && continue
	[[ -z $(git ls-tree "$ref" -- "$path") ]] || excludes+=(":(exclude)$path")
done < <(git show "$ref:.distignore")

git archive --format=zip --prefix="$slug/" -o "$output" "$ref" -- . ${excludes[@]+"${excludes[@]}"}

echo "$output ($(git log -1 --format='%h %s' "$ref"))"
