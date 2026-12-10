#!/usr/bin/env bash
# Call one MCP tool and print the JSON-RPC response (handshake era, sessionless).
# Usage: dev/smoke/call.sh <tool_name> '<arguments-json>' [base_url]   (token from $MCP_TOKEN)
set -u
TOOL="$1"; ARGS="${2:-{\}}"; BASE="${3:-http://localhost:8090}"
printf '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"%s","arguments":%s}}' "$TOOL" "$ARGS" |
curl -s -m 120 -X POST --data-binary @- -H 'Content-Type: application/json' \
    -H 'Accept: application/json, text/event-stream' -H "Authorization: Bearer ${MCP_TOKEN:?set MCP_TOKEN}" \
    "$BASE/beehexa-mcp"
