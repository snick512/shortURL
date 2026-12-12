#!/usr/bin/env bash
# Terminal analytics client. Bearer tokens stay out of query strings.
set -Eeuo pipefail

API_KEY="feQeqI_l0SrpK"
API_KEY="${SHORTURL_API_KEY:-$API_KEY}"
API_URL="${SHORTURL_API_URL:-https://go.tyclifford.com/api.php}"

command -v curl >/dev/null || { echo "curl is required." >&2; exit 1; }
command -v jq >/dev/null || { echo "jq is required." >&2; exit 1; }
[[ -n "$API_KEY" ]] || { echo "Set SHORTURL_API_KEY to a dashboard API key with stats:read permission." >&2; exit 1; }
trap 'exit 0' INT TERM

while true; do
    [[ -z "${TERM:-}" ]] || clear || true
    printf 'Shortener Analytics · last 30 days\nUpdated: %s\n\n' "$(date)"
    if response=$(curl --silent --show-error --fail-with-body --connect-timeout 10 --max-time 30 \
        --header "Authorization: Bearer $API_KEY" "$API_URL"); then
        if ! printf '%s' "$response" | jq -e '.success == true' >/dev/null; then
            echo "API returned an error: $response" >&2
            exit 1
        fi
        printf '%s' "$response" | jq -r '
            (.data // .) |
            "Total Clicks: \(.total // 0)\n",
            "Top Short Links:",
            (.topShorts[]? | "  \(.short): \(.c)"),
            "\nTop Countries:",
            (.topCountries[]? | "  \(.country): \(.c)"),
            "\nRecent Visits:",
            (.recent[]? | "  [\(.ts)] /\(.short) from \(.country // "Unknown")")'
    else
        printf 'API request failed: %s\n' "$response" >&2
        exit 1
    fi
    sleep 10
done
