#!/usr/bin/env python3
"""Tool-level smoke checks with known answers from the Magento sample-data store.

Usage: MCP_TOKEN=... python3 -I dev/smoke/tools.py [base_url]
Each case calls tools/call over HTTP and checks the structured result (or the tool error).
"""
import json
import os
import sys
import time
import urllib.error
import urllib.request

BASE = sys.argv[1] if len(sys.argv) > 1 else "http://localhost:8090"
TOKEN = os.environ["MCP_TOKEN"]
# Written by dev/fixtures/orders.php (run it first; it re-dates orders relative to "now").
MANIFEST = os.environ.get("FIXTURE_MANIFEST", "/srv/magento/magento2-mcp-dev/var/mcp-fixture-orders.json")
PII_STRINGS = ["Fixture", "mcp-fixture.example.test", "Test Street", "5550100", "Los Angeles", "90001"]
failures = 0


def call(tool, args, method="tools/call"):
    body = json.dumps({"jsonrpc": "2.0", "id": 1, "method": method,
                       "params": {"name": tool, "arguments": args} if tool else {}}).encode()
    req = urllib.request.Request(BASE + "/beehexa-mcp", data=body, headers={
        "Content-Type": "application/json",
        "Accept": "application/json, text/event-stream",
        "Authorization": "Bearer " + TOKEN,
    })
    try:
        with urllib.request.urlopen(req, timeout=120) as resp:
            return json.load(resp)
    except urllib.error.HTTPError as e:
        if e.code != 429:
            raise
        # The suite can exceed the token's per-minute limit: wait for the next window, once.
        time.sleep(int(e.headers.get("Retry-After", "60")) + 1)
        with urllib.request.urlopen(req, timeout=120) as resp:
            return json.load(resp)


def check(name, ok, detail=""):
    global failures
    print(("PASS " if ok else "FAIL ") + name + ("" if ok else f": {detail}"))
    failures += 0 if ok else 1


def result(tool, args):
    r = call(tool, args)
    if "error" in r:
        return None, r["error"]
    res = r["result"]
    return res, res.get("structuredContent")


# --- tools/list ---------------------------------------------------------------------------------
tools = call(None, None, method="tools/list")["result"]["tools"]
names = sorted(t["name"] for t in tools)
check("every tool is readOnlyHint=true", all(t.get("annotations", {}).get("readOnlyHint") is True for t in tools), names)
EXPECTED_TOOLS = [n for n in os.environ.get("EXPECT_TOOLS", "").split(",") if n]
if EXPECTED_TOOLS:
    check(f"tools/list is exactly {sorted(EXPECTED_TOOLS)}", names == sorted(EXPECTED_TOOLS), names)

# --- get_inventory ------------------------------------------------------------------------------
if "get_inventory" in names:
    res, sc = result("get_inventory", {"sku": "24-MB01"})
    base = [st for st in (sc or {}).get("stocks", []) if "base" in st["websites"]]
    check("get_inventory 24-MB01: base stock salable 100, in stock, MSI default source 100; "
          "qty only when there is a single stock",
          sc and base and base[0]["salable_qty"] == 100 and sc["is_in_stock"] is True and sc["msi"] is True
          and sc["qty"] == (100 if len(sc["stocks"]) == 1 else None)
          and sc["sources"] == [{"source_code": "default", "quantity": 100, "in_stock": True}], sc)
    res, sc = result("get_inventory", {"sku": "MH01-XS-Black", "website": "base"})
    check("get_inventory MH01-XS-Black website=base: salable 100 on Default Stock",
          sc and sc["qty"] == 100 and sc["stocks"][0]["websites"] == ["base"], sc)
    for sku in ("MH01", "24-WG080"):
        res, sc = result("get_inventory", {"sku": sku})
        check(f"get_inventory {sku} (composite): qty null + note, not an error",
              sc and sc["qty"] is None and "child" in sc.get("note", "") and not res.get("isError"), sc)
    res, sc = result("get_inventory", {"sku": "NO-SUCH-SKU"})
    check("get_inventory unknown SKU -> isError with clean message",
          res and res.get("isError") is True and 'No product with SKU "NO-SUCH-SKU"' in res["content"][0]["text"], res)
    res, sc = result("get_inventory", {"sku": "24-MB01", "website": "nope"})
    check("get_inventory unknown website -> isError listing known codes",
          res and res.get("isError") is True and "base" in res["content"][0]["text"], res)

# --- find_product -------------------------------------------------------------------------------
if "find_product" in names:
    # dev/fixtures/stock.php leaves 24-WB02 at qty 0 (out of stock); a merchant lookup must still find it.
    res, sc = result("find_product", {"query": "24-WB0", "by": "sku"})
    check("find_product includes out-of-stock products (24-WB02)",
          sc and "24-WB02" in [i["sku"] for i in sc["items"]], sc and [i["sku"] for i in sc["items"]])
    res, sc = result("find_product", {"query": "24-MB01"})
    check("find_product auto exact SKU 24-MB01 -> 1 item, price 34",
          sc and sc["matched_by"] == "sku_exact" and sc["total_count"] == 1
          and sc["items"][0]["sku"] == "24-MB01" and sc["items"][0]["price"] == 34, sc)
    res, sc = result("find_product", {"query": "Duffle"})
    check("find_product auto 'Duffle' -> name contains, 3 matches",
          sc and sc["matched_by"] == "name_contains" and sc["total_count"] == 3 and len(sc["items"]) == 3, sc)
    res, sc = result("find_product", {"query": "24-MB", "by": "sku"})
    check("find_product by=sku '24-MB' -> 6", sc and sc["total_count"] == 6, sc)
    res, sc = result("find_product", {"query": "MH01", "by": "sku", "page_size": 5, "page": 2})
    check("find_product by=sku 'MH01' page 2 of size 5 -> total 16, 5 items",
          sc and sc["total_count"] == 16 and len(sc["items"]) == 5 and sc["page"] == 2, sc)
    res, err = result("find_product", {"query": "Hoodie", "by": "name", "page_size": 500})
    check("find_product page_size 500 -> clear invalid-params error naming the 100 limit",
          res is None and err["code"] == -32602 and "100" in err["message"], err)
    res, sc = result("find_product", {"query": "Hoodie", "by": "name", "page_size": 100})
    check("find_product 'Hoodie' page_size 100 -> 100 items of 198",
          sc and sc["total_count"] == 198 and len(sc["items"]) == 100, sc)
    res, sc = result("find_product", {"query": "zzz-no-such-thing"})
    check("find_product no match -> empty list, not error",
          sc and sc["items"] == [] and sc["total_count"] == 0 and not res.get("isError"), res)
    keys = set().union(*(i.keys() for i in result("find_product", {"query": "Hoodie", "by": "name"})[1]["items"]))
    check("find_product items are allowlisted", keys == {"id", "sku", "name", "type", "status", "visibility", "price"}, keys)

# --- get_order ----------------------------------------------------------------------------------
if "get_order" in names:
    fx = json.load(open(MANIFEST))["orders"]
    t = fx["today_0030"]
    res, sc = result("get_order", {"entity_id": t["entity_id"]})
    o = sc and sc["orders"][0]
    check("get_order entity_id -> right order, status, store-local 00:30, item sku",
          o and o["increment_id"] == t["increment_id"] and o["status"] == "pending"
          and o["created_at_local"].startswith(t["created_at_local"].replace(" ", "T"))
          and o["created_at"].startswith(t["created_at_utc"].replace(" ", "T"))
          and o["items"][0]["sku"] == t["sku"], o)
    blob = json.dumps(sc)
    check("get_order output has no PII (names, e-mail, address, phone)",
          not [p for p in PII_STRINGS if p in blob], [p for p in PII_STRINGS if p in blob])
    res, sc = result("get_order", {"increment_id": t["increment_id"]})
    check("get_order duplicate increment_id without store -> both orders, store codes, note",
          sc and sc["count"] == 2 and sorted(x["store_code"] for x in sc["orders"]) == ["default", "mcp_second"]
          and "store" in sc.get("note", ""), sc)
    res, sc = result("get_order", {"increment_id": t["increment_id"], "store": "mcp_second"})
    check("get_order duplicate increment_id + store=mcp_second -> that store's order only",
          sc and sc["count"] == 1 and sc["orders"][0]["entity_id"] == fx["second_dup"]["entity_id"], sc)
    d = fx["days10"]
    res, sc = result("get_order", {"increment_id": d["increment_id"], "store": "default"})
    o = sc and sc["orders"][0]
    check("get_order complete order -> invoiced + shipped qty 1",
          o and o["status"] == "complete" and o["items"][0]["qty_invoiced"] == 1 and o["items"][0]["qty_shipped"] == 1, o)
    res, sc = result("get_order", {"increment_id": "NO-SUCH-ORDER"})
    check("get_order unknown increment_id -> isError", res and res.get("isError") is True, res)
    res, sc = result("get_order", {"entity_id": 999999})
    check("get_order unknown entity_id -> isError", res and res.get("isError") is True, res)
    res, sc = result("get_order", {})
    check("get_order without identifier -> isError", res and res.get("isError") is True, res)

# --- invoices / shipments / credit memos --------------------------------------------------------
if {"get_invoice", "get_shipment", "get_creditmemo"} <= set(names):
    import datetime
    import zoneinfo
    man = json.load(open(MANIFEST))
    fx = man["orders"]
    today = datetime.datetime.now(zoneinfo.ZoneInfo(man["timezone"])).date()
    day = lambda n: (today - datetime.timedelta(days=n)).isoformat()
    y, d10 = fx["yesterday_2330"], fx["days10"]
    res, sc = result("get_invoice", {"order_increment_id": y["increment_id"]})
    inv = sc and sc["invoices"][0]
    check("get_invoice by order number -> paid invoice, order's date, line item",
          inv and inv["increment_id"] == y["documents"]["invoice"][0]["increment_id"] and inv["status"] == "paid"
          and inv["order_increment_id"] == y["increment_id"] and inv["created_at"].startswith(y["created_at_utc"].replace(" ", "T"))
          and inv["items"][0]["sku"] == y["sku"] and inv["grand_total"] > 0, inv)
    check("get_invoice has no payment transaction / PII",
          inv and "transaction_id" not in inv and not [p for p in PII_STRINGS if p in json.dumps(sc)], inv)
    res, sc = result("get_invoice", {"increment_id": inv["increment_id"], "store": "default"})
    check("get_invoice by its own number + store", sc and sc["count"] == 1 and sc["invoices"][0]["entity_id"] == inv["entity_id"], sc)
    res, sc = result("get_invoice", {"entity_id": inv["entity_id"]})
    check("get_invoice by entity_id", sc and sc["invoices"][0]["increment_id"] == inv["increment_id"], sc)
    res, sc = result("get_invoice", {"order_increment_id": fx["today_0030"]["increment_id"]})
    check("get_invoice for an un-invoiced order -> isError", res and res.get("isError") is True, res)
    res, sc = result("get_invoice", {"entity_id": 999999})
    check("get_invoice unknown entity_id -> isError", res and res.get("isError") is True, res)

    res, sc = result("get_shipment", {"order_increment_id": d10["increment_id"]})
    sh = sc and sc["shipments"][0]
    check("get_shipment -> tracking number and carrier of the fixture",
          sh and sh["tracks"] == [{"carrier_code": "custom", "title": "Fixture Carrier", "track_number": "FIX-TRACK-10"}]
          and sh["total_qty"] == 1 and sh["items"][0]["sku"] == d10["sku"], sh)

    res, sc = result("get_creditmemo", {"order_increment_id": y["increment_id"]})
    cm = sc and sc["creditmemos"][0]
    check("get_creditmemo -> refunded memo for the invoiced order (1 unit, no shipping)",
          cm and cm["status"] == "refunded" and cm["items"][0]["qty"] == 1 and cm["shipping_amount"] == 0
          and cm["grand_total"] == cm["subtotal"], cm)
    res, sc = result("get_creditmemo", {"order_increment_id": d10["increment_id"]})
    check("get_creditmemo for an un-refunded order -> isError", res and res.get("isError") is True, res)

    res, sc = result("list_invoices", {})
    check("list_invoices default 7 days -> yesterday's invoice only (days10 outside)",
          sc and [i["order_increment_id"] for i in sc["invoices"]] == [y["increment_id"]] and "items" not in sc["invoices"][0], sc)
    res, sc = result("list_invoices", {"date_from": day(12), "date_to": day(8)})
    # Only fixture orders are asserted: sample-data documents may drift into this window as days pass.
    ids = [i["order_increment_id"] for i in sc["invoices"]] if sc else []
    check("list_invoices window around day 10 -> days10's invoice, not yesterday's",
          d10["increment_id"] in ids and y["increment_id"] not in ids, sc)
    res, sc = result("list_invoices", {"status": "canceled"})
    check("list_invoices status=canceled -> none", sc and sc["total_count"] == 0, sc)
    res, err = result("list_invoices", {"status": "bogus"})
    check("list_invoices unknown status -> invalid-params (enum)", res is None and err["code"] == -32602, err)
    res, sc = result("list_shipments", {"date_from": day(12), "date_to": day(8)})
    tracks = [t["track_number"] for sh in (sc["shipments"] if sc else []) for t in sh["tracks"]]
    check("list_shipments window around day 10 -> the tracked shipment", tracks == ["FIX-TRACK-10"], sc)
    res, sc = result("list_creditmemos", {"status": "refunded"})
    check("list_creditmemos refunded last 7 days -> yesterday's memo",
          sc and [c["order_increment_id"] for c in sc["creditmemos"]] == [y["increment_id"]], sc)

# --- list_orders --------------------------------------------------------------------------------
if "list_orders" in names:
    import datetime
    import zoneinfo
    man = json.load(open(MANIFEST))
    fx, tz = man["orders"], zoneinfo.ZoneInfo(man["timezone"])
    today = datetime.datetime.now(tz).date()
    day = lambda n: (today - datetime.timedelta(days=n)).isoformat()
    fixture_ids = {v["entity_id"]: k for k, v in fx.items()}

    def listed(args):
        res, sc = result("list_orders", dict(args, page_size=100))
        if not sc:
            return None, res
        got = {fixture_ids[o["entity_id"]] for o in sc["orders"] if o["entity_id"] in fixture_ids}
        in_window = all(sc["date_from"] <= o["created_at_local"][:10] <= sc["date_to"] for o in sc["orders"])
        return sc, (got, in_window)

    cases = [
        ("no dates -> last 7 days", {}, {"today_0030", "yesterday_2330", "second_dup"}),
        ("today only: 00:30 local in, yesterday 23:30 local out", {"date_from": day(0), "date_to": day(0)}, {"today_0030"}),
        ("yesterday only: 23:30 local in", {"date_from": day(1), "date_to": day(1)}, {"yesterday_2330"}),
        ("status=pending, last 7 days", {"status": "pending"}, {"today_0030", "second_dup"}),
        ("store=mcp_second", {"store": "mcp_second"}, {"second_dup"}),
        ("90-day window 120..31 days ago", {"date_from": day(120), "date_to": day(31)}, {"days40", "days120"}),
        ("status=complete, 30 days", {"status": "complete", "date_from": day(29), "date_to": day(0)}, {"days10"}),
    ]
    for name, args, expected in cases:
        sc, info = listed(args)
        ok = sc is not None and info[0] == expected and info[1]
        if ok and "status" in args:
            ok = all(o["status"] == args["status"] for o in sc["orders"])
        if ok and "store" in args:
            ok = all(o["store_code"] == args["store"] for o in sc["orders"])
        check(f"list_orders {name}", ok, info if sc else info)

    sc, _ = listed({})
    check("list_orders echoes timezone and 7-day window",
          sc and sc["timezone"] == man["timezone"] and sc["days"] == 7 and sc["date_to"] == day(0), sc and {k: sc[k] for k in ("timezone", "date_from", "date_to", "days")})
    total = sc["total_count"]
    res, p2 = result("list_orders", {"page": 2, "page_size": 1})
    check("list_orders pagination page 2 size 1 -> 1 row, same total",
          p2 and len(p2["orders"]) == 1 and p2["total_count"] == total, p2)
    res, past = result("list_orders", {"page": 999, "page_size": 100})
    check("list_orders page past the end -> empty, no repeated rows", past and past["orders"] == [], past and len(past["orders"]))
    res, sc2 = result("list_orders", {"date_from": day(90), "date_to": day(0)})
    check("list_orders 91-day range -> isError naming the 90-day limit",
          res and res.get("isError") is True and "90 days" in res["content"][0]["text"], res)
    res, err = result("list_orders", {"page_size": 101})
    check("list_orders page_size 101 -> invalid-params error naming 100", res is None and "100" in err["message"], err)
    res, sc3 = result("list_orders", {"date_from": "last week"})
    # Rejected either by the input schema ("format": "date", JSON-RPC -32602) or by the tool (isError).
    check("list_orders bad date -> clear error",
          (res is None and sc3["code"] == -32602 and "date" in sc3["message"]) or (res and res.get("isError") is True), sc3 or res)
    res, sc3 = result("list_orders", {"date_from": "2026-02-30"})
    check("list_orders impossible date 2026-02-30 -> clear error",
          (res is None and sc3["code"] == -32602) or (res and res.get("isError") is True), sc3 or res)
    blob = json.dumps(listed({})[0])
    check("list_orders output has no PII", not [p for p in PII_STRINGS if p in blob], [p for p in PII_STRINGS if p in blob])
    keys = set().union(*(o.keys() for o in listed({})[0]["orders"]))
    check("list_orders rows are the summary allowlist", "items" not in keys and "customer_email" not in keys, keys)

# --- list_low_stock -----------------------------------------------------------------------------
if "list_low_stock" in names:
    STOCK = os.environ.get("FIXTURE_STOCK", "/srv/magento/magento2-mcp-dev/var/mcp-fixture-stock.json")
    st = json.load(open(STOCK))
    expected = [(e["sku"], e["salable_qty"]) for e in st["expected_lowest_10"]]
    # The stock fixture's known answers are for the base website (Default Stock); other websites'
    # stocks (dev/fixtures/websites.php) are checked by platform.py.
    res, sc = result("list_low_stock", {"website": "base"})
    got = sc and [(i["sku"], i["salable_qty"]) for i in sc["items"]]
    check("list_low_stock base -> the fixture's 10 lowest salable qty, in order (reservation counted)",
          sc and sc["msi"] is True and got == expected, got)
    skus = {i["sku"] for i in sc["items"]} if sc else set()
    check("list_low_stock excludes disabled, unmanaged, composite and the 11th",
          sc and not skus & {st["disabled"], st["unmanaged"], st["eleventh"], "24-WG080", "24-WG085_Group", "MH01"}, skus)
    res, sc = result("list_low_stock", {"limit": 50, "max_qty": 2, "website": "base"})
    check("list_low_stock base max_qty=2 -> exactly the items at or below 2",
          sc and [(i["sku"], i["salable_qty"]) for i in sc["items"]] == expected[:3], sc and sc["items"])
    res, sc = result("list_low_stock", {"limit": 3, "website": "base"})
    check("list_low_stock limit=3 website=base -> 3 items on Default Stock",
          sc and len(sc["items"]) == 3 and all(i["websites"] == ["base"] for i in sc["items"]), sc)
    res, err = result("list_low_stock", {"limit": 101})
    check("list_low_stock limit 101 -> invalid-params error naming 100", res is None and "100" in err["message"], err)
    res, sc = result("list_low_stock", {})
    check("list_low_stock all websites -> every stock's products, still sorted",
          sc and [i["salable_qty"] for i in sc["items"]] == sorted(i["salable_qty"] for i in sc["items"]), sc)
    res, sc = result("list_low_stock", {"website": "nope"})
    check("list_low_stock unknown website -> isError", res and res.get("isError") is True, res)

sys.exit(1 if failures else 0)
