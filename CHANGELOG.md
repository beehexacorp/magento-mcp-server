# Changelog

## Unreleased (0.1.0)

First version: a read-only remote MCP server inside Magento 2.

### Tools

All are read-only (`readOnlyHint: true`).

- `list_low_stock` (new 2026-12-16): the lowest-stock products across the catalog, lowest first, e.g. "the 10
  items with the smallest salable qty". Optional `limit` (≤ 100), `website`, `max_qty`.
  - With MSI it ranks salable qty per stock (on hand + reservations − out-of-stock threshold) in one SQL query, then
    re-checks the top candidates with Magento's `GetProductSalableQty`. Without MSI it uses the stock item qty.
  - Composite, Manage Stock = No and disabled products are not ranked.
- `get_inventory`: stock for one SKU.
  - With MSI: salable qty per stock and qty per source. Without MSI: falls back to the stock item.
  - Composite products return `qty: null` and a note to query their child SKUs.
- `find_product`: by exact SKU, SKU contains, or name contains. Allowlisted fields only.
- `get_order`: by `increment_id` (with optional store view) or `entity_id`. An `increment_id` shared by several
  store views returns every match with its store code.
- `list_orders`: by status, store-local date range and store view.
  - No dates = last 7 days; at most 90 days.
  - Dates are converted to UTC correctly in any timezone.
  - Paginated (≤ 100 per page).

### Endpoint and protocol

- `POST /beehexa-mcp` on the official PHP SDK `mcp/sdk` 0.10. Serves both protocol eras without sessions:
  `initialize` clients (e.g. MCP Inspector 2.18) and `_meta` clients (e.g. Claude Code).
- `GET`/`DELETE` → 405. Request bodies capped at 256 KiB. Responses are never cached. No PHP session is started.
- Only store base-URL hosts are accepted (DNS-rebinding protection). Behind a reverse proxy, a store host in
  `X-Forwarded-Host` is accepted. No CORS.

### Security and privacy

- Read-only Bearer token, separate from HexaSync.
  - 256-bit random, stored as a SHA-256 hash, shown once.
  - Regenerating it kills the old token immediately.
  - Missing or invalid token → 401, before the body is read.
- Endpoint off by default; when off, it answers 404.
- Order output is an allowlist: no names, e-mail, phone, addresses or comments.
  - Opt-in `expose_pii` adds contact data, addresses and status history.
  - IP addresses and payment additional information are never returned.

### Admin and CLI

- **HexaSync > MCP Server**: endpoint URLs, status, and Generate / Regenerate token.
- ACL `Beehexa_McpServer::config`, plus `Beehexa_Base::hexasync` so restricted roles see the menu.
- Stores > Configuration > Beehexa > MCP Server: enable flag and the privacy flag.
- `bin/magento beehexa:mcp:token:generate [--regenerate]`.

### Tests and dev tooling

- PHPUnit suite: 82 tests.
- End-to-end smoke scripts (`dev/smoke/all.sh`), which also run through a public tunnel URL.
- Fixtures: known orders (incl. timezone edges and a duplicate `increment_id` across store views), known low stock
  levels, and a restricted admin role.

### Verified

- Magento 2.4.8-p5 on PHP 8.3: full checklist and `setup:di:compile`.
- Install on 2.4.7-p10 on PHP 8.2 with an existing lock.
- MCP Inspector 2.18 and Claude Code.
