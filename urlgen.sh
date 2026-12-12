#!/usr/bin/env bash
# Create a short URL over POST; optionally copy it to the system clipboard.
set -Eeuo pipefail

API_KEY="rickytickytok"
API_KEY="${SHORTURL_API_KEY:-$API_KEY}"
API_ENDPOINT="${SHORTURL_API_ENDPOINT:-https://go.tyclifford.com/url.php}"

if (( $# < 1 || $# > 2 )); then
    echo "Usage: $0 <URL> [customName]" >&2
    exit 1
fi
command -v curl >/dev/null || { echo "curl is required." >&2; exit 1; }
command -v jq >/dev/null || { echo "jq is required." >&2; exit 1; }
[[ -n "$API_KEY" ]] || { echo "Set SHORTURL_API_KEY to a dashboard API key with links:write permission." >&2; exit 1; }

payload=$(jq -n --arg url "$1" --arg short "${2:-}" '{url:$url,short:$short}')
response=$(curl --silent --show-error --fail-with-body --connect-timeout 10 --max-time 30 \
    --header "Authorization: Bearer $API_KEY" \
    --header 'Content-Type: application/json' \
    --data "$payload" "$API_ENDPOINT") || { echo "$response" >&2; exit 1; }

printf '%s\n' "$response" | jq .
short_link=$(printf '%s' "$response" | jq -er '.data.shortLink // .shortLink')
if command -v wl-copy >/dev/null && [[ -n "${WAYLAND_DISPLAY:-}" ]]; then
    printf '%s' "$short_link" | wl-copy
    echo "Copied: $short_link"
elif command -v xclip >/dev/null && [[ -n "${DISPLAY:-}" ]]; then
    printf '%s' "$short_link" | xclip -selection clipboard
    echo "Copied: $short_link"
elif command -v pbcopy >/dev/null; then
    printf '%s' "$short_link" | pbcopy
    echo "Copied: $short_link"
else
    echo "Short link: $short_link"
fi
