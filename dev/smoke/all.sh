#!/usr/bin/env bash
# Run the whole end-to-end checklist against the dev stack.
# Usage: MCP_TOKEN=... [MCP_ORIGIN=http://localhost:8090] dev/smoke/all.sh [base_url] [compose_dir]
#   base_url may be the public tunnel URL; MCP_ORIGIN then points at the origin for the reverse-proxy check.
# Prereqs: endpoint enabled, a token in $MCP_TOKEN, dev/fixtures/orders.php has run (re-dates orders).
set -u
BASE="${1:-http://localhost:8090}"; COMPOSE_DIR="${2:-/srv/magento/mcp-dev}"
DIR="$(cd "$(dirname "$0")" && pwd)"
: "${MCP_TOKEN:?set MCP_TOKEN}"
rc=0
run() { echo "=== $(basename "$1")"; "$@" || rc=1; }  # never echo args: they may hold the token

(cd "$COMPOSE_DIR" && docker compose exec -T php php dev-modules/magento-mcp-server/dev/fixtures/orders.php >/dev/null \
    && docker compose exec -T php php dev-modules/magento-mcp-server/dev/fixtures/stock.php >/dev/null \
    && docker compose exec -T php php dev-modules/magento-mcp-server/dev/fixtures/websites.php >/dev/null) \
    || { echo "fixture failed"; exit 1; }
run "$DIR/endpoint.sh" "$BASE"
MCP_ORIGIN="${MCP_ORIGIN:-$BASE}" run "$DIR/mcp.sh" "$BASE"
run "$DIR/enable-flag.sh" "$BASE" "" "$COMPOSE_DIR"   # token via $MCP_TOKEN
echo "=== tools.py"; EXPECT_TOOLS=find_product,get_creditmemo,get_inventory,get_invoice,get_order,get_shipment,list_creditmemos,list_invoices,list_low_stock,list_orders,list_shipments python3 -I "$DIR/tools.py" "$BASE" || rc=1
run "$DIR/pii.sh" "$BASE" "$COMPOSE_DIR"
echo "=== platform.py"; python3 -I "$DIR/platform.py" "$BASE" "$COMPOSE_DIR" || rc=1
echo "=== oauth.py"; python3 -I "$DIR/oauth.py" "$BASE" "$COMPOSE_DIR" || rc=1
# Admin UI, if the dev stack's credential files are readable (user/password lines, never echoed).
CREDS="${MCP_CREDS_DIR:-/srv/magento-data/credentials}"
cred() { grep -i "^$2" "$1" | head -1 | sed 's/^[^:=]*[:=] *//'; }
if [ -r "$CREDS/mcp-dev-admin.txt" ] && [ -r "$CREDS/mcp-dev-limited-admin.txt" ]; then
    echo "=== admin.sh (full admin)"
    "$DIR/admin.sh" "$(cred "$CREDS/mcp-dev-admin.txt" user)" "$(cred "$CREDS/mcp-dev-admin.txt" password)" "$BASE" || rc=1
    echo "=== admin.sh (MCP Server-only role)"
    EXPECT_AUDIT=0 "$DIR/admin.sh" "$(cred "$CREDS/mcp-dev-limited-admin.txt" user)" \
        "$(cred "$CREDS/mcp-dev-limited-admin.txt" password)" "$BASE" || rc=1
else
    echo "=== admin.sh skipped (no credential files in $CREDS)"
fi
echo "=== unit tests"
UNIT=$(cd "$COMPOSE_DIR" && docker compose exec -T php vendor/bin/phpunit -c dev/tests/unit/phpunit.xml.dist \
    vendor/beehexacorp/module-mcp-server/Test/Unit 2>&1)
grep -E '^(OK|Tests:|FAILURES|ERRORS)' <<<"$UNIT"
# Only an "OK" summary is green (grep's own status used to hide failures).
grep -q '^OK' <<<"$UNIT" || { echo "FAIL unit tests"; rc=1; }

echo; [ $rc = 0 ] && echo "ALL GREEN" || echo "SOMETHING FAILED (see above)"
exit $rc
