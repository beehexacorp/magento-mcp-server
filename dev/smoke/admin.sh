#!/usr/bin/env bash
# Admin UI checks as a given admin user: HexaSync > MCP Server menu is visible, the page shows the
# endpoint URL, Create Token issues a token shown once that works against /beehexa-mcp, and Revoke kills it.
# Usage: [EXPECT_AUDIT=0] dev/smoke/admin.sh <admin_user> <admin_password> [base_url] [new_token_out_file]
#   EXPECT_AUDIT=0 for a role without Beehexa_McpServer::audit_log: the audit menu/page must be denied.
#   If new_token_out_file is given, a second (kept) token is created and written there (mode 600).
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

AUDIT_URL=$(grep -o 'href="[^"]*beehexa_mcp/audit/index[^"]*"' "$PAGE" | head -1 | sed 's/^href="//;s/"$//')
if [ "${EXPECT_AUDIT:-1}" = 1 ]; then
    [ -n "$AUDIT_URL" ] && pass "menu link HexaSync > MCP Audit Log visible" || bad "audit menu link missing"
    curl -s -c "$JAR" -b "$JAR" -o "$PAGE.audit" "$AUDIT_URL"
    grep -q 'beehexa_mcp_audit_log_listing' "$PAGE.audit" && pass "audit page renders the grid" || bad "audit grid missing"
    # The grid's own data URL (carries the admin secret key).
    RENDER=$(grep -o '"update_url":"[^"]*mui[^"]*render[^"]*"' "$PAGE.audit" | head -1 | sed 's/^"update_url":"//;s/"$//;s#\\/#/#g')
    curl -s -c "$JAR" -b "$JAR" -o "$PAGE.json" -H 'X-Requested-With: XMLHttpRequest' -H 'Accept: application/json' --get "$RENDER" \
        --data-urlencode "namespace=beehexa_mcp_audit_log_listing" --data-urlencode "isAjax=true" \
        --data-urlencode "paging[pageSize]=5" --data-urlencode "paging[current]=1" \
        --data-urlencode "sorting[field]=log_id" --data-urlencode "sorting[direction]=desc" --data-urlencode "form_key=$(fk)"
    python3 -I -c 'import json,sys; d=json.load(open(sys.argv[1])); i=d["items"]; assert d["totalRecords"]>0 and i and "outcome" in i[0] and int(i[0]["log_id"])>=int(i[-1]["log_id"])' "$PAGE.json" \
        && pass "audit grid data loads, newest first" || bad "audit grid data from $RENDER: $(head -c 300 "$PAGE.json" | tr -d "\n")"
    rm -f "$PAGE.audit" "$PAGE.json"
else
    [ -z "$AUDIT_URL" ] && pass "audit menu hidden for this role" || bad "audit menu visible without permission"
    code=$(curl -s -c "$JAR" -b "$JAR" -o "$PAGE.audit" -w '%{http_code}' "$BASE/admin/beehexa_mcp/audit/index/")
    grep -q 'beehexa_mcp_audit_log_listing' "$PAGE.audit" && bad "audit page served without permission" || pass "audit page denied (HTTP $code)"
    rm -f "$PAGE.audit"
fi

CONN_URL=$(grep -o 'href="[^"]*beehexa_mcp/connections/index[^"]*"' "$PAGE" | head -1 | sed 's/^href="//;s/"$//')
if [ "${EXPECT_AUDIT:-1}" = 1 ]; then
    [ -n "$CONN_URL" ] && pass "menu link HexaSync > MCP Connections visible" || bad "connections menu link missing"
    curl -s -c "$JAR" -b "$JAR" -o "$PAGE.conn" "$CONN_URL"
    grep -q 'beehexa_mcp_connections_listing' "$PAGE.conn" && pass "connections page renders the grid" || bad "connections grid missing"
    rm -f "$PAGE.conn"
else
    [ -z "$CONN_URL" ] && pass "connections menu hidden for this role" || bad "connections menu visible without permission"
fi

MENU_URL=$(grep -o 'href="[^"]*beehexa_mcp/config/index[^"]*"' "$PAGE" | head -1 | sed 's/^href="//;s/"$//')
[ -n "$MENU_URL" ] && pass "menu link HexaSync > MCP Server visible" || { bad "menu link missing"; exit 1; }

curl -s -c "$JAR" -b "$JAR" -o "$PAGE" "$MENU_URL"
grep -q '/beehexa-mcp</code>' "$PAGE" && pass "page shows endpoint URL" || bad "endpoint URL missing on page"
grep -q 'beehexa-mcp-token-form' "$PAGE" && pass "page has token form" || bad "token form missing"
grep -q 'id="beehexa-mcp-connectors"' "$PAGE" && pass "page has the Connectors section" || bad "Connectors section missing"
grep -q 'id="beehexa-mcp-diagnostics"' "$PAGE" && grep -q 'beehexa_mcp_audit_cleanup' "$PAGE" && pass "page has the Diagnostics section with cron rows" || bad "Diagnostics section missing"
grep -q 'name="ip_allowlist"' "$PAGE" && pass "token form has the address allowlist field" || bad "ip_allowlist field missing"
grep -q 'name="tools\[\]"' "$PAGE" && pass "token form offers tools" || bad "token form has no tool choices"
grep -q 'name="websites\[\]"' "$PAGE" && pass "token form offers websites" || bad "token form has no website choices"
CONFIG_URL=$(grep -o 'href="[^"]*section/beehexa_mcp[^"]*"' "$PAGE" | head -1 | sed 's/^href="//;s/"$//')
curl -s -c "$JAR" -b "$JAR" -o "$PAGE.cfg" "$CONFIG_URL"
grep -q 'Disabled Tools' "$PAGE.cfg" && pass "configuration shows Disabled Tools" || bad "Disabled Tools missing in configuration"
grep -q 'Connectors (OAuth)' "$PAGE.cfg" && pass "configuration shows Connectors (OAuth)" || bad "Connectors group missing in configuration"
rm -f "$PAGE.cfg"
curl -s -c "$JAR" -b "$JAR" -o "$PAGE" "$MENU_URL"

ACTION=$(grep -o 'id="beehexa-mcp-token-form" class="admin__fieldset" action="[^"]*"' "$PAGE" | sed 's/.*action="//;s/"$//')
create() {  # $1 = name -> prints the raw token from the response page
    curl -s -c "$JAR" -b "$JAR" -D "$PAGE.hdr" -o "$PAGE" "$ACTION" --data-urlencode "form_key=$(fk)" \
        --data-urlencode "name=$1" --data-urlencode "expires_days=30"
    grep -o 'id="beehexa-mcp-issued-token" value="bhxmcp_[0-9a-f]*"' "$PAGE" | sed 's/.*value="//;s/"$//'
}
ping_code() { curl -s -o /dev/null -w '%{http_code}' -X POST -H "Authorization: Bearer $1" -H 'Content-Type: application/json' \
    -H 'Accept: application/json, text/event-stream' --data '{"jsonrpc":"2.0","id":1,"method":"ping"}' "$BASE/beehexa-mcp"; }

NAME="admin smoke $$"
TOKEN=$(create "$NAME")
[ -n "$TOKEN" ] && pass "create shows the new token once" || { bad "no token in create response"; exit 1; }
grep -qi '^cache-control:.*no-store' "$PAGE.hdr" && pass "token page is no-store" || bad "token page cacheable"
rm -f "$PAGE.hdr"

curl -s -c "$JAR" -b "$JAR" -o "$PAGE" "$MENU_URL"
grep -q "$TOKEN" "$PAGE" && bad "token visible again on reload" || pass "token not shown again on reload"
grep -q "$NAME" "$PAGE" && pass "token listed by name" || bad "token not listed"

[ "$(ping_code "$TOKEN")" = 200 ] && pass "issued token works on /beehexa-mcp" || bad "issued token rejected"

ID=$(python3 -I -c 'import re,sys; h=open(sys.argv[1]).read(); i=h.index(sys.argv[2]); print(re.findall(r"data-token-id=\"(\d+)\"", h[:i])[-1])' "$PAGE" "$NAME")
REVOKE=$(grep -o 'class="beehexa-mcp-revoke" action="[^"]*"' "$PAGE" | head -1 | sed 's/.*action="//;s/"$//')
curl -s -c "$JAR" -b "$JAR" -L -o "$PAGE" "$REVOKE" --data-urlencode "form_key=$(fk)" --data-urlencode "id=$ID"
grep -q 'was revoked' "$PAGE" && pass "revoke confirmed" || bad "no revoke confirmation"
[ "$(ping_code "$TOKEN")" = 401 ] && pass "revoked token -> 401" || bad "revoked token still works"

if [ -n "$OUT" ]; then
    KEPT=$(create "admin smoke kept $$")
    (umask 077; printf '%s\n' "$KEPT" > "$OUT")
fi
exit $fail
