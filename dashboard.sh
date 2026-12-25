#!/usr/bin/env bash
# Terminal analytics client. Bearer tokens stay out of query strings.
set -Eeuo pipefail

API_KEY="${SHORTURL_API_KEY:-}"
API_URL="${SHORTURL_API_URL:-https://go.tyclifford.com/api.php}"

command -v curl >/dev/null || { echo "curl is required." >&2; exit 1; }
command -v jq >/dev/null || { echo "jq is required." >&2; exit 1; }
[[ -n "$API_KEY" ]] || { echo "Set SHORTURL_API_KEY to a dashboard API key with stats:read permission." >&2; exit 1; }
[[ ${#API_KEY} -le 512 && "$API_KEY" != *[[:space:][:cntrl:]]* ]] || { echo "The API key must be at most 512 characters without whitespace or control characters." >&2; exit 1; }
[[ "$API_URL" =~ ^https:// || "$API_URL" =~ ^http://(localhost|127\.0\.0\.1)(:[0-9]{1,5})?(/|$) ]] || { echo "Use an HTTPS API endpoint (HTTP is allowed only on loopback for development)." >&2; exit 1; }
trap 'exit 0' INT TERM

while true; do
    [[ -z "${TERM:-}" ]] || clear || true
    printf 'Shortener Analytics · last 30 days\nUpdated: %s\n\n' "$(date)"
    if response=$(printf 'Authorization: Bearer %s\n' "$API_KEY" | curl --disable --proto '=http,https' --silent --show-error --fail-with-body --connect-timeout 10 --max-time 30 \
        --header @- "$API_URL"); then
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
