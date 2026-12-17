#!/usr/bin/env bash
# Call one MCP tool and print the JSON-RPC response (handshake era, sessionless).
# Usage: dev/smoke/call.sh <tool_name> '<arguments-json>' [base_url]   (token from $MCP_TOKEN)
# On 429 (the suite can exceed the token's per-minute limit) it waits Retry-After and tries once more.
set -u
TOOL="$1"; ARGS="${2:-{\}}"; BASE="${3:-http://localhost:8090}"
BODY=$(printf '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"%s","arguments":%s}}' "$TOOL" "$ARGS")
HDR=$(mktemp); trap 'rm -f "$HDR"' EXIT
for attempt in 1 2; do
    OUT=$(curl -s -m 120 -D "$HDR" -X POST --data-binary "$BODY" -H 'Content-Type: application/json' \
        -H 'Accept: application/json, text/event-stream' -H "Authorization: Bearer ${MCP_TOKEN:?set MCP_TOKEN}" "$BASE/beehexa-mcp")
    if grep -q '^HTTP/[0-9.]* 429' "$HDR" && [ "$attempt" = 1 ]; then
        sleep "$(( $(grep -i '^retry-after:' "$HDR" | tr -dc '0-9') + 1 ))"
        continue
    fi
    printf '%s' "$OUT"
    break
done
