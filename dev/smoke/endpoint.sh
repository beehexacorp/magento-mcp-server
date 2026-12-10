#!/usr/bin/env bash
# Smoke checks for the /beehexa-mcp endpoint (HTTP layer + auth) against a running store.
# Usage: dev/smoke/endpoint.sh [base_url] [bearer_token]
#   base_url default http://localhost:8090; token defaults to $MCP_TOKEN.
set -u
BASE="${1:-http://localhost:8090}"
TOKEN="${2:-${MCP_TOKEN:-}}"
URL="$BASE/beehexa-mcp"
fail=0
[ -z "$TOKEN" ] && { echo "Need a token: dev/smoke/endpoint.sh <base_url> <token> (or MCP_TOKEN)"; exit 2; }

check() { # name expected_status actual_status [body_grep] [body]
    local name="$1" want="$2" got="$3" pattern="${4:-}" body="${5:-}"
    if [ "$got" != "$want" ]; then
        echo "FAIL $name: HTTP $got (want $want) ${body:0:200}"; fail=1; return
    fi
    if [ -n "$pattern" ] && ! grep -qE -- "$pattern" <<<"$body"; then
        echo "FAIL $name: body does not match /$pattern/: ${body:0:200}"; fail=1; return
    fi
    echo "PASS $name"
}

req() { # method body [authorization-header-value|-] -> STATUS, BODY; headers in /tmp/mcp-endpoint-hdrs
    local auth="${3-Bearer $TOKEN}" data=() hdr=()
    [ -n "$2" ] && data=(--data-binary @-)
    [ "$auth" != "-" ] && hdr=(-H "Authorization: $auth")
    local out
    out=$(printf '%s' "$2" | curl -s -m 60 -X "$1" -D /tmp/mcp-endpoint-hdrs -H 'Content-Type: application/json' \
        -H 'Accept: application/json, text/event-stream' "${hdr[@]}" "${data[@]}" -w '\n%{http_code}' "$URL")
    STATUS="${out##*$'\n'}"; BODY="${out%$'\n'*}"
}

PING='{"jsonrpc":"2.0","id":1,"method":"ping"}'

req GET "";     check "GET -> 405" 405 "$STATUS"
req DELETE "";  check "DELETE -> 405" 405 "$STATUS"

req POST "$PING" -;                      check "no Authorization -> 401" 401 "$STATUS" '"code":-32001' "$BODY"
grep -qi '^www-authenticate: Bearer' /tmp/mcp-endpoint-hdrs && echo "PASS 401 carries WWW-Authenticate: Bearer" \
    || { echo "FAIL 401 without WWW-Authenticate"; fail=1; }
req POST "$PING" "Bearer bhxmcp_wrong";   check "wrong token -> 401" 401 "$STATUS"
req POST "$PING" "Basic $(printf 'a:b' | base64)"; check "Basic auth -> 401" 401 "$STATUS"
req POST "$PING" "$TOKEN";                check "token without Bearer scheme -> 401" 401 "$STATUS"
req POST 'not-json' -;                    check "unauthenticated garbage -> 401 (auth before parse)" 401 "$STATUS"

req POST 'not-json'; check "POST non-JSON -> 400 parse error" 400 "$STATUS" '"code":-32700' "$BODY"
big=$(head -c 300000 /dev/zero | tr '\0' 'a')
req POST "{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"ping\",\"params\":{\"x\":\"$big\"}}"
check "POST oversized -> 400" 400 "$STATUS" '"code":-32600' "$BODY"
# Handshake-era JSON-RPC ping: must reach the MCP transport, not Magento's 404/403/CSRF page.
req POST "$PING"
check "valid token: POST reaches MCP transport" 200 "$STATUS" '"jsonrpc":"2.0"' "$BODY"
# private_content_version is Magento PageCache's marker on every frontend POST (no session); PHPSESSID means a session started.
grep -qi '^set-cookie: PHPSESSID' /tmp/mcp-endpoint-hdrs && { echo "FAIL PHP session started (PHPSESSID cookie)"; fail=1; } \
    || echo "PASS no PHPSESSID (no PHP session started)"

exit $fail
