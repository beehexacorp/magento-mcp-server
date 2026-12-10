#!/usr/bin/env bash
# PII flag end to end on the dev stack: default output has no customer data; expose_pii=1 adds it;
# IPs never appear. Restores expose_pii=0. Needs dev/fixtures/orders.php to have run.
# Usage: MCP_TOKEN=... dev/smoke/pii.sh [base_url] [compose_dir]
set -u
BASE="${1:-http://localhost:8090}"; COMPOSE_DIR="${2:-/srv/magento/mcp-dev}"
DIR="$(cd "$(dirname "$0")" && pwd)"
MANIFEST="${FIXTURE_MANIFEST:-/srv/magento/magento2-mcp-dev/var/mcp-fixture-orders.json}"
ID=$(python3 -I -c 'import json,sys; print(json.load(open(sys.argv[1]))["orders"]["today_0030"]["entity_id"])' "$MANIFEST")
fail=0
magento() { (cd "$COMPOSE_DIR" && docker compose exec -T php php bin/magento "$@" >/dev/null); }
has() { grep -q -- "$2" <<<"$1"; }
ok() { echo "PASS $1"; }; ko() { echo "FAIL $1"; fail=1; }

magento config:set beehexa_mcp/privacy/expose_pii 0 && magento cache:clean config
OUT=$("$DIR/call.sh" get_order "{\"entity_id\":$ID}" "$BASE"; "$DIR/call.sh" list_orders '{}' "$BASE")
for s in mcp-fixture.example.test 'Test Street' 5550100 'Los Angeles' '"customer"' billing_address status_history customer_email; do
    has "$OUT" "$s" && ko "expose_pii=0: '$s' leaked" || ok "expose_pii=0: no '$s'"
done

magento config:set beehexa_mcp/privacy/expose_pii 1 && magento cache:clean config
OUT=$("$DIR/call.sh" get_order "{\"entity_id\":$ID}" "$BASE"; "$DIR/call.sh" list_orders '{}' "$BASE")
for s in 'today_0030@mcp-fixture.example.test' 'Test Street' 'Los Angeles' '"billing_address"' '"shipping_address"' '"customer_email"'; do
    has "$OUT" "$s" && ok "expose_pii=1: has '$s'" || ko "expose_pii=1: missing '$s'"
done
for s in 203.0.113.7 198.51.100.1 remote_ip x_forwarded_for additional_information; do
    has "$OUT" "$s" && ko "expose_pii=1: '$s' must never appear" || ok "expose_pii=1: still no '$s'"
done

magento config:set beehexa_mcp/privacy/expose_pii 0 && magento cache:clean config
exit $fail
