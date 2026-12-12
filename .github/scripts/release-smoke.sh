#!/usr/bin/env bash
# Read-only checks. No admin credentials or API bodies in the job log.
set -euo pipefail
dir="$1"
url="${SITE_URL:-https://cottageholidaysblakeney.co.uk}"
release=$(cat "$dir/.deploy-commit")
scratch=$(mktemp -d)
trap 'rm -rf "$scratch"' EXIT
asset=$(grep -Eo 'src="app\.js\?v=[0-9]+' "$dir/index.html" | cut -d'"' -f2)
[[ "$asset" =~ ^app\.js\?v=[0-9]+$ ]]
get() {
    curl -fsS --compressed --max-time 25 --retry 1 -H 'Cache-Control: no-cache' "${url%/}/$1" -o "$scratch/out"
}
check_site() {
    get "?release=$release" && grep -Fq "src=\"$asset\"" "$scratch/out" &&
        grep -Fq 'data-ssr="home"' "$scratch/out" || return 1
    get "$asset" && cmp -s "$dir/app.js" "$scratch/out" || return 1
    get "bootstrap.php?release=$release" &&
        jq -e '.ok == true and (.rates.properties | length > 0) and (.content.content | type == "object")
              and .reviews.v == 2 and (.reviews.props | type == "object") and (.square | type == "object")' \
            "$scratch/out" >/dev/null || return 1
    local slug
    slug=$(jq -r '[.rates.properties[] | select(.archived != true and .unlisted != true)][0].slug // ""' "$scratch/out") || return 1
    local feature
    if [ -d "$dir/assets/releases" ]; then
        for feature in "$dir"/assets/releases/*/*.js; do
            get "${feature#*/}" && cmp -s "$feature" "$scratch/out" || return 1
        done
    fi
    if [[ "$slug" =~ ^[a-z0-9-]+$ ]]; then
        get "cottages/$slug?release=$release" && grep -Fq 'id="seo-graph"' "$scratch/out" &&
            grep -Fq "$asset" "$scratch/out" || return 1
    fi
    get "availability.php?all=1&release=$release" &&
        jq -e '(.props | type == "object" and length > 0) and all(.props[]; type == "array")' "$scratch/out" >/dev/null || return 1
}
# Allow the host's PHP cache to notice the new files before declaring failure.
for attempt in 1 2 3; do
    if check_site; then
        echo "Release smoke passed for ${release:0:10}."
        exit 0
    fi
    [ "$attempt" = 3 ] || sleep 6
done
echo "::error::Release failed public page, asset or data checks."
exit 1
