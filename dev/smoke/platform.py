#!/usr/bin/env python3
"""Platform checks on the dev stack: tokens (create/revoke/expiry), tool access, scope, PII per token,
rate limit, audit log. Creates its own tokens through bin/magento and revokes them at the end.

Usage: python3 -I dev/smoke/platform.py [base_url] [compose_dir]
Needs: endpoint enabled; dev/fixtures/orders.php has run.
"""
import datetime
import json
import os
import re
import subprocess
import sys
import time
import urllib.error
import urllib.request

BASE = sys.argv[1] if len(sys.argv) > 1 else "http://localhost:8090"
COMPOSE_DIR = sys.argv[2] if len(sys.argv) > 2 else "/srv/magento/mcp-dev"
MODULE = "dev-modules/magento-mcp-server"
VAR = os.environ.get("FIXTURE_VAR", "/srv/magento/magento2-mcp-dev/var")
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


ALL_TOOLS = ["find_product", "get_creditmemo", "get_inventory", "get_invoice", "get_order", "get_shipment",
             "list_creditmemos", "list_invoices", "list_low_stock", "list_orders", "list_shipments"]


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


def sc_of(body):
    """structuredContent of a successful tool call, or None."""
    res = (body or {}).get("result") or {}
    return None if res.get("isError") else res.get("structuredContent")


def is_tool_error(body, text=None):
    res = (body or {}).get("result") or {}
    msg = json.dumps(res.get("content", ""))
    return res.get("isError") is True and (text is None or text in msg)


def scope_section():
    web = json.load(open(os.path.join(VAR, "mcp-fixture-websites.json")))
    orders = json.load(open(os.path.join(VAR, "mcp-fixture-orders.json")))["orders"]
    base_order = orders["today_0030"]
    b2b_order = web["order"]
    day = datetime.date.fromisoformat(b2b_order["created_at_utc"][:10])
    window = {"date_from": str(day - datetime.timedelta(days=1)), "date_to": str(day + datetime.timedelta(days=1))}

    _, b2b = create_token("smoke b2b", "--websites=" + web["website"])
    _, base = create_token("smoke base", "--websites=base")
    _, every = create_token("smoke every website")

    # orders
    sc = sc_of(call_tool(b2b, "list_orders", window)[1])
    check("b2b token: list_orders sees its website's order",
          sc and [o["increment_id"] for o in sc["orders"]] == [b2b_order["increment_id"]], sc)
    sc = sc_of(call_tool(base, "list_orders", window)[1])
    check("base token: list_orders does not see the b2b order",
          sc is not None and b2b_order["increment_id"] not in [o["increment_id"] for o in sc["orders"]], sc)
    body = call_tool(b2b, "get_order", {"entity_id": base_order["entity_id"]})[1]
    check("b2b token: base order by entity_id = not found", is_tool_error(body, "No order"), body)
    body = call_tool(b2b, "get_order", {"increment_id": base_order["increment_id"]})[1]
    check("b2b token: base order by increment_id = not found", is_tool_error(body, "No order"), body)
    body = call_tool(base, "get_order", {"entity_id": b2b_order["entity_id"]})[1]
    check("base token: b2b order = not found", is_tool_error(body, "No order"), body)
    sc = sc_of(call_tool(every, "get_order", {"entity_id": b2b_order["entity_id"]})[1])
    check("unrestricted token: b2b order found", sc and sc["orders"][0]["increment_id"] == b2b_order["increment_id"], sc)
    body = call_tool(b2b, "list_orders", {"store": "default"})[1]
    check("b2b token: out-of-scope store code = unknown, known list scoped",
          is_tool_error(body, 'Unknown store view code \\"default\\". Known: ' + web["store"] + "."), body)

    # sales documents follow their order's store view
    days10 = orders["days10"]
    for tool, key in (("get_invoice", "invoices"), ("get_shipment", "shipments")):
        body = call_tool(b2b, tool, {"order_increment_id": days10["increment_id"]})[1]
        check(f"b2b token: {tool} of a base order = not found", is_tool_error(body, "No "), body)
        sc = sc_of(call_tool(base, tool, {"order_increment_id": days10["increment_id"]})[1])
        check(f"base token: {tool} of a base order found", sc and sc["count"] == 1 and sc[key][0]["store_code"] == "default", sc)
    body = call_tool(b2b, "get_invoice", {"entity_id": int(days10["documents"]["invoice"][0]["entity_id"])})[1]
    check("b2b token: base invoice by entity_id = not found", is_tool_error(body, "No invoice"), body)
    sc = sc_of(call_tool(b2b, "list_invoices", {"date_from": str(day - datetime.timedelta(days=30)), "date_to": str(day + datetime.timedelta(days=1))})[1])
    check("b2b token: list_invoices sees none of the base invoices", sc is not None and sc["total_count"] == 0, sc)

    # products
    sc = sc_of(call_tool(b2b, "find_product", {"query": "24-MB01"})[1])
    check("b2b token: base product not found", sc and sc["total_count"] == 0, sc)
    sc = sc_of(call_tool(b2b, "find_product", {"query": "MCP B2B", "by": "name"})[1])
    check("b2b token: its product found by name", sc and [i["sku"] for i in sc["items"]] == [web["sku"]], sc)
    # This URL resolves to the base website's store view; the b2b token must still read b2b store values.
    for args in ({"query": web["sku"]}, {"query": "MCP-B2B", "by": "sku"}):
        out = json.dumps(call_tool(b2b, "find_product", args)[1])
        check(f"b2b token: no base store-view values ({args})", "LEAK" not in out and "MCP B2B Only Product" in out, out[:300])
    out = json.dumps(call_tool(b2b, "get_inventory", {"sku": web["sku"]})[1])
    check("b2b token: get_inventory name from its own store view", "LEAK" not in out, out[:300])
    sc = sc_of(call_tool(base, "find_product", {"query": web["sku"]})[1])
    check("base token: b2b-only product not found", sc and sc["total_count"] == 0, sc)

    # inventory
    body = call_tool(b2b, "get_inventory", {"sku": "24-MB01"})[1]
    check("b2b token: get_inventory of a base product = not found", is_tool_error(body, "No product"), body)
    sc = sc_of(call_tool(b2b, "get_inventory", {"sku": web["sku"]})[1])
    check("b2b token: only its stock and its source",
          sc and [s["stock_id"] for s in sc["stocks"]] == [web["stock_id"]] and sc["qty"] == 2
          and [s["source_code"] for s in sc["sources"]] == [web["source"]], sc)
    sc = sc_of(call_tool(every, "get_inventory", {"sku": web["sku"]})[1])
    check("unrestricted token: sees every source of the product",
          sc and web["source"] in [s["source_code"] for s in sc["sources"]] and len(sc["stocks"]) >= 2, sc)
    sc = sc_of(call_tool(base, "get_inventory", {"sku": "24-MB01"})[1])
    check("base token: 24-MB01 has one stock, qty 100", sc and len(sc["stocks"]) == 1 and sc["qty"] == 100, sc)
    body = call_tool(base, "get_inventory", {"sku": web["sku"]})[1]
    check("base token: b2b-only product = not found", is_tool_error(body, "No product"), body)

    sc = sc_of(call_tool(b2b, "list_low_stock", {})[1])
    check("b2b token: list_low_stock = its product on its stock (salable 2)",
          sc and [(i["sku"], i["stock_id"], i["salable_qty"]) for i in sc["items"]] == [(web["sku"], web["stock_id"], 2)], sc)
    sc = sc_of(call_tool(base, "list_low_stock", {"limit": 100})[1])
    check("base token: list_low_stock never shows the b2b product",
          sc and web["sku"] not in [i["sku"] for i in sc["items"]] and all(i["websites"] == ["base"] for i in sc["items"]), sc)
    body = call_tool(b2b, "list_low_stock", {"website": "base"})[1]
    check("b2b token: out-of-scope website = unknown, known list scoped",
          is_tool_error(body, 'Unknown website code \\"base\\". Known: ' + web["website"] + "."), body)

    try:
        magento("beehexa:mcp:token:create", "smoke bad site", "--websites=nope")
        check("unknown website code refused by token:create", False, "accepted")
    except RuntimeError as e:
        check("unknown website code refused by token:create", "Unknown website" in str(e), str(e)[-200:])


def pii_section():
    order = json.load(open(os.path.join(VAR, "mcp-fixture-orders.json")))["orders"]["today_0030"]
    _, plain = create_token("smoke no pii")
    _, pii = create_token("smoke pii", "--allow-pii")
    magento("config:set", "beehexa_mcp/privacy/expose_pii", "1")
    magento("cache:clean", "config")
    try:
        a = json.dumps(call_tool(plain, "get_order", {"entity_id": order["entity_id"]})[1])
        b = json.dumps(call_tool(pii, "get_order", {"entity_id": order["entity_id"]})[1])
        check("switch on + token without --allow-pii -> no personal data",
              "mcp-fixture.example.test" not in a and "billing_address" not in a, a[:300])
        check("switch on + token with --allow-pii -> personal data", "mcp-fixture.example.test" in b and "billing_address" in b, b[:300])
    finally:
        magento("config:set", "beehexa_mcp/privacy/expose_pii", "0")
        magento("cache:clean", "config")
    b = json.dumps(call_tool(pii, "get_order", {"entity_id": order["entity_id"]})[1])
    check("switch off + token with --allow-pii -> no personal data", "mcp-fixture.example.test" not in b, b[:300])


def fresh_window(always=False):
    """Wait for a new rate-limit minute: always, or only if fewer than 15 s are left in this one."""
    left = 60 - time.time() % 60
    if always or left < 15:
        time.sleep(left + 0.5)


def rate_section():
    _, t = create_token("smoke rate", "--rate-limit=3")
    fresh_window()
    codes = [rpc(t, "ping")[0] for _ in range(3)]
    status, body, headers = rpc(t, "ping")
    check("token limit 3/min: 3 x 200 then 429", codes == [200, 200, 200] and status == 429, (codes, status))
    retry = int(headers.get("Retry-After", "0"))
    check("429 has Retry-After within the minute and JSON-RPC -32029",
          1 <= retry <= 60 and (body or {}).get("error", {}).get("code") == -32029, (retry, body))
    _, other = create_token("smoke rate other")
    check("other token unaffected", rpc(other, "ping")[0] == 200)

    magento("config:set", "beehexa_mcp/limits/failed_auth_per_minute", "3")
    magento("cache:clean", "config")
    try:
        fresh_window(always=True)  # earlier sections' failed logins count in the current minute
        bad = "bhxmcp_" + "0" * 64
        codes = [rpc(bad, "ping")[0] for _ in range(4)]
        check("failed auth 3/min per IP: 3 x 401 then 429", codes == [401, 401, 401, 429], codes)
        check("valid token still works from that IP", rpc(other, "ping")[0] == 200)
    finally:
        sql("DELETE FROM core_config_data WHERE path = ?", "beehexa_mcp/limits/failed_auth_per_minute")
        magento("cache:clean", "config")


def audit_rows(token_id):
    return sql("SELECT * FROM beehexa_mcp_audit_log WHERE token_id = ? ORDER BY log_id", token_id)


def audit_section():
    t_id, t = create_token("smoke audit")
    call_tool(t, "get_inventory", {"sku": "24-MB01"})
    call_tool(t, "get_inventory", {"sku": "NO-SUCH-SKU"})
    call_tool(t, "drop_everything", {})
    rpc(t, "ping")
    rpc(t, "tools/list")
    rows = audit_rows(t_id)
    got = [(r["rpc_method"], r["tool_name"], r["outcome"]) for r in rows]
    check("audit: one row per request, ping skipped, outcomes right", got == [
        ("tools/call", "get_inventory", "ok"),
        ("tools/call", "get_inventory", "tool_error"),
        ("tools/call", "drop_everything", "rpc_error"),
        ("tools/list", None, "ok"),
    ], got)
    first = rows[0] if rows else {}
    check("audit: token name, arguments, IP, status, duration recorded",
          first.get("token_name") == "smoke audit" and first.get("arguments") == '{"sku":"24-MB01"}'
          and first.get("remote_ip") and first.get("http_status") == "200" and first.get("duration_ms") is not None, first)
    check("audit: tool error message kept", rows[1:2] and "NO-SUCH-SKU" in (rows[1]["error_message"] or ""), rows[1:2])

    order = json.load(open(os.path.join(VAR, "mcp-fixture-orders.json")))["orders"]["today_0030"]
    p_id, p = create_token("smoke audit pii", "--allow-pii")
    magento("config:set", "beehexa_mcp/privacy/expose_pii", "1")
    magento("cache:clean", "config")
    try:
        call_tool(p, "get_order", {"entity_id": order["entity_id"]})
        call_tool(p, "get_inventory", {"sku": "24-MB01"})
    finally:
        magento("config:set", "beehexa_mcp/privacy/expose_pii", "0")
        magento("cache:clean", "config")
    flags = [(r["tool_name"], r["pii_returned"]) for r in audit_rows(p_id)]
    check("audit: personal data flagged only on the response that had it",
          flags == [("get_order", "1"), ("get_inventory", "0")], flags)

    r_id, r = create_token("smoke audit rate", "--rate-limit=1")
    fresh_window()
    rpc(r, "tools/list")
    rpc(r, "tools/list")
    rpc(r, "tools/list")
    outcomes = [x["outcome"] for x in audit_rows(r_id)]
    check("audit: rate-limited requests recorded once per minute", outcomes == ["ok", "rate_limited"], outcomes)

    before = int(sql("SELECT COALESCE(MAX(log_id), 0) AS m FROM beehexa_mcp_audit_log")[0]["m"])
    rpc("bhxmcp_" + "1" * 64, "ping")
    recent = sql("SELECT COUNT(*) AS n FROM beehexa_mcp_audit_log WHERE outcome = 'unauthorized' "
                 "AND created_at >= UTC_TIMESTAMP() - INTERVAL 2 MINUTE")[0]["n"]
    check("audit: failed login recorded (at most once per IP per minute)", int(recent) >= 1, recent)
    rpc("bhxmcp_" + "1" * 64, "ping")
    new_unauth = sql("SELECT COUNT(*) AS n FROM beehexa_mcp_audit_log WHERE outcome = 'unauthorized' AND log_id > ?", before)[0]["n"]
    check("audit: repeated failed logins in the same minute not recorded again", int(new_unauth) <= 1, new_unauth)

    sql("INSERT INTO beehexa_mcp_audit_log (created_at, outcome, remote_ip, error_message) "
        "VALUES (UTC_TIMESTAMP() - INTERVAL 200 DAY, 'ok', '192.0.2.1', 'smoke old row')")
    deleted = php("-r", "require 'app/bootstrap.php'; echo \\Magento\\Framework\\App\\Bootstrap::create(BP, $_SERVER)"
                  "->getObjectManager()->get(\\Beehexa\\McpServer\\Cron\\CleanAuditLog::class)->execute();")
    left = sql("SELECT COUNT(*) AS n FROM beehexa_mcp_audit_log WHERE error_message = 'smoke old row'")[0]["n"]
    check("audit: cleanup cron deletes rows past retention, keeps recent ones",
          int(left) == 0 and int(deleted) >= 1 and audit_rows(t_id), (deleted, left))


def health_section():
    req = urllib.request.Request(BASE + "/beehexa-mcp/health", headers={"Accept": "application/json"})
    try:
        with urllib.request.urlopen(req, timeout=60) as resp:
            status, body, headers = resp.status, json.loads(resp.read()), resp.headers
    except urllib.error.HTTPError as e:
        status, body, headers = e.code, None, e.headers
    check("health: 200 JSON without a token", status == 200 and body and body.get("status") == "ok", (status, body))
    check("health: issuer = scheme + host of the public URL", body and body.get("issuer") == BASE.lower().rstrip("/"), body)
    check("health: connectors flag present, no-store", body is not None and "connectors" in body
          and "no-store" in (headers.get("Cache-Control") or ""), headers.get("Cache-Control") if headers else None)


def lifecycle_section():
    d_id, d = create_token("smoke default expiry")
    n_id, n = create_token("smoke never", "--expires-days=0")
    rows = {int(r["token_id"]): r for r in sql("SELECT token_id, expires_at, ip_allowlist FROM beehexa_mcp_token WHERE token_id IN (?, ?)", d_id, n_id)}
    exp = rows[d_id]["expires_at"]
    days = (datetime.datetime.fromisoformat(exp) - datetime.datetime.now(datetime.timezone.utc).replace(tzinfo=None)).days if exp else None
    check("token without --expires-days gets the configured default (90 days)", days is not None and 88 <= days <= 90, exp)
    check("--expires-days=0 = never", rows[n_id]["expires_at"] is None, rows[n_id])

    rpc(d, "tools/list")  # ping is not audited
    seen = sql("SELECT remote_ip FROM beehexa_mcp_audit_log WHERE token_id = ? ORDER BY log_id DESC LIMIT 1", d_id)
    ip = seen[0]["remote_ip"] if seen else None
    check("audit records the client address", bool(ip) and ip != "unknown", seen)
    ok_id, ok = create_token("smoke ips ok", f"--ips=192.0.2.0/24,{ip}")
    no_id, no = create_token("smoke ips other", "--ips=203.0.113.0/24,2001:db8::/32")
    check("token allowlisted for our address -> 200", rpc(ok, "ping")[0] == 200)
    status, body, headers = rpc(no, "ping")
    check("token allowlisted for another address -> 401 + challenge", status == 401 and "Bearer" in (headers.get("WWW-Authenticate") or ""), (status, body))
    row = sql("SELECT error_message FROM beehexa_mcp_audit_log WHERE outcome = 'unauthorized' AND remote_ip = ? ORDER BY log_id DESC LIMIT 1", ip)
    check("audit: refusal names the address rule", bool(row) and "address" in (row[0]["error_message"] or ""), row)
    check("token:list shows the allowlist", "From: 203.0.113.0/24" in magento("beehexa:mcp:token:list"))
    try:
        magento("beehexa:mcp:token:create", "smoke ips bad", "--ips=shop.example")
        check("token:create refuses a hostname in --ips", False)
    except RuntimeError as e:
        check("token:create refuses a hostname in --ips", "Not an IP address" in str(e), str(e)[:200])


SECTIONS = [health_section, lifecycle_section, tokens_section, tools_section, scope_section, pii_section, audit_section, rate_section]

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
