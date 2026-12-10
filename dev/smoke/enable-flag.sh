#!/usr/bin/env bash
# Endpoint enable flag: disabled -> 404 for every method (even with a valid token), enabled -> served.
# Runs bin/magento inside the dev php container.
# Usage: dev/smoke/enable-flag.sh [base_url] [bearer_token] [compose_dir]
set -u
BASE="${1:-http://localhost:8090}"
TOKEN="${2:-${MCP_TOKEN:-}}"
COMPOSE_DIR="${3:-/srv/magento/mcp-dev}"
URL="$BASE/beehexa-mcp"
fail=0
[ -z "$TOKEN" ] && { echo "Need a token (arg 2 or MCP_TOKEN)"; exit 2; }

magento() { (cd "$COMPOSE_DIR" && docker compose exec -T php php bin/magento "$@" >/dev/null); }
code() { curl -s -o /dev/null -w '%{http_code}' -m 60 -X "$1" -H "Authorization: Bearer $TOKEN" \
    -H 'Content-Type: application/json' -H 'Accept: application/json, text/event-stream' \
    ${2:+--data "$2"} "$URL"; }
expect() { [ "$2" = "$3" ] && echo "PASS $1" || { echo "FAIL $1: HTTP $3 (want $2)"; fail=1; }; }

PING='{"jsonrpc":"2.0","id":1,"method":"ping"}'

magento config:set beehexa_mcp/general/enabled 0 && magento cache:clean config
expect "disabled: POST with valid token -> 404" 404 "$(code POST "$PING")"
expect "disabled: GET -> 404" 404 "$(code GET)"

magento config:set beehexa_mcp/general/enabled 1 && magento cache:clean config
expect "enabled: POST with valid token -> 200" 200 "$(code POST "$PING")"
expect "enabled: GET -> 405" 405 "$(code GET)"

exit $fail
