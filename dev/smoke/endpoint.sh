#!/usr/bin/env bash
# Smoke checks for the /beehexa-mcp endpoint against a running store.
# Usage: dev/smoke/endpoint.sh [base_url]   (default http://localhost:8090)
set -u
BASE="${1:-http://localhost:8090}"
URL="$BASE/beehexa-mcp"
fail=0

check() { # name expected_status actual_status [body_grep] [body]
    local name="$1" want="$2" got="$3" pattern="${4:-}" body="${5:-}"
    if [ "$got" != "$want" ]; then
        echo "FAIL $name: HTTP $got (want $want)"; fail=1; return
    fi
    if [ -n "$pattern" ] && ! grep -qE -- "$pattern" <<<"$body"; then
        echo "FAIL $name: body does not match /$pattern/: ${body:0:200}"; fail=1; return
    fi
    echo "PASS $name"
}

req() { # method body -> sets STATUS, BODY
    local out
    local data=()
    [ -n "$2" ] && data=(--data-binary @-)
    out=$(printf '%s' "$2" | curl -s -m 60 -X "$1" -H 'Content-Type: application/json' \
        -H 'Accept: application/json, text/event-stream' "${data[@]}" -w '\n%{http_code}' "$URL")
    STATUS="${out##*$'\n'}"; BODY="${out%$'\n'*}"
}

req GET "";     check "GET -> 405" 405 "$STATUS"
req DELETE "";  check "DELETE -> 405" 405 "$STATUS"
req POST 'not-json'; check "POST non-JSON -> 400 parse error" 400 "$STATUS" '"code":-32700' "$BODY"
big=$(head -c 300000 /dev/zero | tr '\0' 'a')
req POST "{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"ping\",\"params\":{\"x\":\"$big\"}}"
check "POST oversized -> 400" 400 "$STATUS" '"code":-32600' "$BODY"
# Handshake-era JSON-RPC ping: must reach the MCP transport, not Magento's 404/403/CSRF page.
req POST '{"jsonrpc":"2.0","id":1,"method":"ping"}'
check "POST JSON-RPC reaches MCP transport (not 404/403/CSRF)" 200 "$STATUS" '"jsonrpc":"2.0"' "$BODY"

exit $fail
