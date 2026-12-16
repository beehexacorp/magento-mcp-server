#!/usr/bin/env python3
"""Platform checks on the dev stack: tokens (create/revoke/expiry), tool access, scope, PII per token,
rate limit, audit log. Creates its own tokens through bin/magento and revokes them at the end.

Usage: python3 -I dev/smoke/platform.py [base_url] [compose_dir]
Needs: endpoint enabled; dev/fixtures/orders.php has run.
"""
import json
import os
import re
import subprocess
import sys
import urllib.error
import urllib.request

BASE = sys.argv[1] if len(sys.argv) > 1 else "http://localhost:8090"
COMPOSE_DIR = sys.argv[2] if len(sys.argv) > 2 else "/srv/magento/mcp-dev"
MODULE = "dev-modules/magento-mcp-server"
failures = 0
created = []  # token ids to revoke at the end


def php(*args):
    out = subprocess.run(["docker", "compose", "exec", "-T", "php", "php", *args], cwd=COMPOSE_DIR,
                         capture_output=True, text=True)
    if out.returncode != 0:
        raise RuntimeError(f"php {args[0]} failed: {out.stdout}{out.stderr}")
    return out.stdout


def magento(*args):
    return php("bin/magento", *args)


def sql(statement, *binds):
    return json.loads(php(f"{MODULE}/dev/fixtures/sql.php", statement, *map(str, binds)))


def create_token(name, *options):
    out = magento("beehexa:mcp:token:create", name, *options)
    m = re.search(r"Token #(\d+) .*\n(bhxmcp_[0-9a-f]{64})", out)
    if not m:
        raise RuntimeError("token:create output not understood")
    created.append(int(m.group(1)))
    return int(m.group(1)), m.group(2)


def rpc(token, method, params=None, headers=None):
    """-> (http_status, decoded body or None, response headers)"""
    body = {"jsonrpc": "2.0", "id": 1, "method": method}
    if params is not None:
        body["params"] = params
    req = urllib.request.Request(BASE + "/beehexa-mcp", data=json.dumps(body).encode(), headers={
        "Content-Type": "application/json",
        "Accept": "application/json, text/event-stream",
        **({"Authorization": "Bearer " + token} if token else {}),
        **(headers or {}),
    })
    try:
        with urllib.request.urlopen(req, timeout=120) as resp:
            raw = resp.read()
            return resp.status, (json.loads(raw) if raw else None), resp.headers
    except urllib.error.HTTPError as e:
        raw = e.read()
        try:
            return e.code, json.loads(raw), e.headers
        except ValueError:
            return e.code, None, e.headers


def call_tool(token, name, args):
    return rpc(token, "tools/call", {"name": name, "arguments": args})


def tool_names(token):
    status, body, _ = rpc(token, "tools/list")
    return sorted(t["name"] for t in body["result"]["tools"]) if status == 200 else None


def check(name, ok, detail=""):
    global failures
    print(("PASS " if ok else "FAIL ") + name + ("" if ok else f": {detail}"))
    failures += 0 if ok else 1


def tokens_section():
    a_id, a = create_token("smoke A")
    b_id, b = create_token("smoke B", "--expires-days=1")
    check("two tokens both work", rpc(a, "ping")[0] == 200 and rpc(b, "ping")[0] == 200)

    listing = magento("beehexa:mcp:token:list")
    check("token:list shows both, no secret", "smoke A" in listing and "smoke B" in listing
          and a not in listing and b not in listing)

    magento("beehexa:mcp:token:revoke", str(a_id))
    check("revoked token -> 401", rpc(a, "ping")[0] == 401)
    check("other token still 200", rpc(b, "ping")[0] == 200)

    sql("UPDATE beehexa_mcp_token SET expires_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE token_id = ?", b_id)
    check("expired token -> 401", rpc(b, "ping")[0] == 401)

    c_id, c = create_token("smoke C")
    rpc(c, "ping")
    row = sql("SELECT last_used_at FROM beehexa_mcp_token WHERE token_id = ?", c_id)[0]
    check("last_used_at recorded", row["last_used_at"] is not None, row)


ALL_TOOLS = ["find_product", "get_inventory", "get_order", "list_low_stock", "list_orders"]


def tools_section():
    _, t = create_token("smoke tools", "--tools=get_inventory,find_product")
    check("restricted token: tools/list = its tools", tool_names(t) == ["find_product", "get_inventory"], tool_names(t))
    status, body, _ = call_tool(t, "list_orders", {})
    check("restricted token: other tool refused", status == 200 and "error" in (body or {}), body)
    status, body, _ = call_tool(t, "get_inventory", {"sku": "24-MB01"})
    check("restricted token: allowed tool works", status == 200 and not body["result"].get("isError"), body)

    try:
        magento("beehexa:mcp:token:create", "smoke bad", "--tools=drop_table")
        check("unknown tool name refused by token:create", False, "accepted")
    except RuntimeError as e:
        check("unknown tool name refused by token:create", "Unknown tool" in str(e), str(e)[-200:])

    _, u = create_token("smoke unrestricted")
    magento("config:set", "beehexa_mcp/tools/disabled", "find_product")
    magento("cache:clean", "config")
    try:
        check("globally disabled tool hidden", tool_names(u) == [n for n in ALL_TOOLS if n != "find_product"], tool_names(u))
        check("globally disabled tool hidden even if token allows it", tool_names(t) == ["get_inventory"], tool_names(t))
    finally:
        sql("DELETE FROM core_config_data WHERE path = ?", "beehexa_mcp/tools/disabled")
        magento("cache:clean", "config")
    check("re-enabled: all tools back", tool_names(u) == ALL_TOOLS, tool_names(u))


SECTIONS = [tokens_section, tools_section]

try:
    for section in SECTIONS:
        print(f"--- {section.__name__}")
        section()
finally:
    for token_id in created:
        try:
            magento("beehexa:mcp:token:revoke", str(token_id))
        except RuntimeError:
            pass

sys.exit(1 if failures else 0)
