#!/usr/bin/env bash
# MCP protocol smoke checks for /beehexa-mcp against a running store.
# Usage: dev/smoke/mcp.sh [base_url] [bearer_token]
#   MCP_ORIGIN: origin URL behind a CDN/tunnel for the reverse-proxy check (default: base_url).
#   base_url default http://localhost:8090; bearer_token optional (needed once auth is on).
set -u
BASE="${1:-http://localhost:8090}"
TOKEN="${2:-${MCP_TOKEN:-}}"
URL="$BASE/beehexa-mcp"
V=2026-07-28
fail=0

pass() { echo "PASS $1"; }
bad()  { echo "FAIL $1: HTTP $STATUS ${BODY:0:300}"; fail=1; }

# post <method> <params-json> [extra curl args...] -> STATUS, BODY (modern envelope + headers)
post() {
    local method="$1" params="$2"; shift 2
    local meta="\"_meta\":{\"io.modelcontextprotocol/protocolVersion\":\"$V\",\"io.modelcontextprotocol/clientCapabilities\":{},\"io.modelcontextprotocol/clientInfo\":{\"name\":\"smoke\",\"version\":\"0\"}}"
    local p="${params%\}}"; [ "$p" = "{" ] && p="{$meta}" || p="$p,$meta}"
    local body="{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"$method\",\"params\":$p}"
    local auth=(); [ -n "$TOKEN" ] && auth=(-H "Authorization: Bearer $TOKEN")
    local out
    out=$(printf '%s' "$body" | curl -s -m 60 -X POST --data-binary @- -w '\n%{http_code}' \
        -H 'Content-Type: application/json' -H 'Accept: application/json, text/event-stream' \
        -H "MCP-Protocol-Version: $V" -H "Mcp-Method: $method" "${auth[@]}" "$@" "$URL")
    STATUS="${out##*$'\n'}"; BODY="${out%$'\n'*}"
}

post server/discover '{}'
[ "$STATUS" = 200 ] && grep -q '"supportedVersions"' <<<"$BODY" && grep -q 'beehexa-magento-mcp' <<<"$BODY" \
    && pass "server/discover (modern) -> supportedVersions + server info" || bad "server/discover"

post tools/list '{}'
[ "$STATUS" = 200 ] && grep -q '"tools"' <<<"$BODY" && pass "tools/list -> 200 with tools" || bad "tools/list"

# Simulates a reverse proxy in front of Magento, so it must hit the origin directly ($MCP_ORIGIN):
# a CDN such as Cloudflare refuses a rewritten Host header itself.
STORE_HOST="${BASE#*://}"; STORE_HOST="${STORE_HOST%%/*}"
SAVED_URL="$URL"; URL="${MCP_ORIGIN:-$BASE}/beehexa-mcp"
post tools/list '{}' -H 'Host: internal-upstream' -H "X-Forwarded-Host: $STORE_HOST" -H "X-Forwarded-Proto: ${BASE%%://*}"
[ "$STATUS" = 200 ] && pass "internal Host + X-Forwarded-Host=store host -> allowed" || bad "X-Forwarded-Host"
post tools/list '{}' -H 'Host: evil.example.com' -H "X-Forwarded-Proto: ${BASE%%://*}"
# Must be OUR 403 (DNS-rebinding middleware, text/plain), not a CDN page.
[ "$STATUS" = 403 ] && grep -q 'Invalid Host header' <<<"$BODY" && pass "Host: evil.example.com -> 403 from the endpoint" || bad "evil Host"
URL="$SAVED_URL"

# Handshake era (pre-2026-07-28 clients, e.g. MCP Inspector 2.18): sessionless.
classic() { # method params-json -> STATUS, BODY, HDRS
    local auth=(); [ -n "$TOKEN" ] && auth=(-H "Authorization: Bearer $TOKEN")
    local out
    out=$(curl -s -m 60 -X POST -D /tmp/mcp-smoke-hdrs -w '\n%{http_code}' -H 'Content-Type: application/json' \
        -H 'Accept: application/json, text/event-stream' "${auth[@]}" \
        --data "{\"jsonrpc\":\"2.0\",\"id\":1,\"method\":\"$1\",\"params\":$2}" "$URL")
    STATUS="${out##*$'\n'}"; BODY="${out%$'\n'*}"
}
classic initialize '{"protocolVersion":"2025-11-25","capabilities":{},"clientInfo":{"name":"smoke","version":"0"}}'
[ "$STATUS" = 200 ] && grep -q '"protocolVersion":"2025-11-25"' <<<"$BODY" \
    && pass "bare initialize (2025-11-25) -> 200" || bad "bare initialize"
grep -qi '^mcp-session-id' /tmp/mcp-smoke-hdrs && { echo "FAIL initialize issued Mcp-Session-Id (must be sessionless)"; fail=1; } \
    || pass "initialize issues no Mcp-Session-Id"
classic tools/list '{}'
[ "$STATUS" = 200 ] && grep -q '"tools"' <<<"$BODY" && pass "handshake-era tools/list without session -> 200" || bad "classic tools/list"

exit $fail
