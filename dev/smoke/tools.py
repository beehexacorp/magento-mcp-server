#!/usr/bin/env python3
"""Tool-level smoke checks with known answers from the Magento sample-data store.

Usage: MCP_TOKEN=... python3 -I dev/smoke/tools.py [base_url]
Each case calls tools/call over HTTP and checks the structured result (or the tool error).
"""
import json
import os
import sys
import urllib.request

BASE = sys.argv[1] if len(sys.argv) > 1 else "http://localhost:8090"
TOKEN = os.environ["MCP_TOKEN"]
failures = 0


def call(tool, args, method="tools/call"):
    body = json.dumps({"jsonrpc": "2.0", "id": 1, "method": method,
                       "params": {"name": tool, "arguments": args} if tool else {}}).encode()
    req = urllib.request.Request(BASE + "/beehexa-mcp", data=body, headers={
        "Content-Type": "application/json",
        "Accept": "application/json, text/event-stream",
        "Authorization": "Bearer " + TOKEN,
    })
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
    check("get_inventory 24-MB01: qty 100, in stock, MSI default source 100",
          sc and sc["qty"] == 100 and sc["is_in_stock"] is True and sc["msi"] is True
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

sys.exit(1 if failures else 0)
