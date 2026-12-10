#!/usr/bin/env bash
# Admin UI checks as a given admin user: HexaSync > MCP Server menu is visible, the page shows the
# endpoint URL, and Generate/Regenerate issues a token shown once that works against /beehexa-mcp.
# Usage: dev/smoke/admin.sh <admin_user> <admin_password> [base_url] [new_token_out_file]
#   Regenerates the token! If new_token_out_file is given, the new token is written there (mode 600).
set -u
USER_NAME="$1"; PASS="$2"; BASE="${3:-http://localhost:8090}"; OUT="${4:-}"
JAR=$(mktemp); PAGE=$(mktemp); trap 'rm -f "$JAR" "$PAGE"' EXIT
fail=0
pass() { echo "PASS $1"; }
bad() { echo "FAIL $1"; fail=1; }

fk() { grep -o 'name="form_key" type="hidden" value="[^"]*"' "$PAGE" | head -1 | sed 's/.*value="//;s/"$//'; }

curl -s -c "$JAR" -b "$JAR" -o "$PAGE" "$BASE/admin/"
curl -s -c "$JAR" -b "$JAR" -L -o "$PAGE" "$BASE/admin/" \
    --data-urlencode "login[username]=$USER_NAME" --data-urlencode "login[password]=$PASS" --data-urlencode "form_key=$(fk)"
grep -q 'admin__menu' "$PAGE" && pass "logged in as $USER_NAME" || { bad "login as $USER_NAME"; exit 1; }

MENU_URL=$(grep -o 'href="[^"]*beehexa_mcp/config/index[^"]*"' "$PAGE" | head -1 | sed 's/^href="//;s/"$//')
[ -n "$MENU_URL" ] && pass "menu link HexaSync > MCP Server visible" || { bad "menu link missing"; exit 1; }

curl -s -c "$JAR" -b "$JAR" -o "$PAGE" "$MENU_URL"
grep -q '/beehexa-mcp</code>' "$PAGE" && pass "page shows endpoint URL" || bad "endpoint URL missing on page"
grep -q 'beehexa-mcp-token-form' "$PAGE" && pass "page has token form" || bad "token form missing"

ACTION=$(grep -o 'id="beehexa-mcp-token-form" action="[^"]*"' "$PAGE" | sed 's/.*action="//;s/"$//')
curl -s -c "$JAR" -b "$JAR" -D "$PAGE.hdr" -o "$PAGE" "$ACTION" --data-urlencode "form_key=$(fk)"
TOKEN=$(grep -o 'id="beehexa-mcp-issued-token" value="bhxmcp_[0-9a-f]*"' "$PAGE" | sed 's/.*value="//;s/"$//')
[ -n "$TOKEN" ] && pass "regenerate shows the new token once" || { bad "no token in regenerate response"; exit 1; }
grep -qi '^cache-control:.*no-store' "$PAGE.hdr" && pass "token page is no-store" || bad "token page cacheable"
rm -f "$PAGE.hdr"

curl -s -c "$JAR" -b "$JAR" -o "$PAGE" "$MENU_URL"
grep -q "$TOKEN" "$PAGE" && bad "token visible again on reload" || pass "token not shown again on reload"

code=$(curl -s -o /dev/null -w '%{http_code}' -X POST -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
    -H 'Accept: application/json, text/event-stream' --data '{"jsonrpc":"2.0","id":1,"method":"ping"}' "$BASE/beehexa-mcp")
[ "$code" = 200 ] && pass "issued token works on /beehexa-mcp" || bad "issued token rejected (HTTP $code)"

if [ -n "$OUT" ]; then (umask 077; printf '%s\n' "$TOKEN" > "$OUT"); fi
exit $fail
