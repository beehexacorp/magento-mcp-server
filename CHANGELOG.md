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
  - Only products assigned to a website the stock serves are ranked (fixed 2026-12-16: a stray source item made
    products of other websites show up at salable qty 0).
- `get_inventory`: stock for one SKU.
  - With MSI: salable qty per stock and qty per source. Without MSI: falls back to the stock item.
  - Composite products return `qty: null` and a note to query their child SKUs.
- `find_product`: by exact SKU, SKU contains, or name contains. Allowlisted fields only.
  - Finds out-of-stock products too (fixed 2026-12-16: they were hidden when "Display Out of Stock Products" is No).
- `get_order`: by `increment_id` (with optional store view) or `entity_id`. An `increment_id` shared by several
  store views returns every match with its store code.
- `get_invoice` / `list_invoices`, `get_shipment` / `list_shipments` (carrier, tracking numbers, MSI source),
  `get_creditmemo` / `list_creditmemos` (added 2026-12-17): by document number, id or order number; lists by
  status and store-local date window like `list_orders`. Addresses and comments only with personal data
  allowed; payment transaction ids never.
- `list_orders`: by status, store-local date range and store view.
  - No dates = last 7 days; at most 90 days.
  - Dates are converted to UTC correctly in any timezone.
  - Paginated (≤ 100 per page).

### Sellable (2026-12-18)

- Package renamed `beehexacorp/module-mcp-server` → **`beehexa/module-mcp-server`** (2026-12-19). Existing installs:
  `composer remove beehexacorp/module-mcp-server --no-update && composer require beehexa/module-mcp-server`.
- Magento Coding Standard: zero errors (`phpcs.xml.dist`); PHPStan level 1 clean (`phpstan.neon.dist`); GitHub
  Actions CI (lint + PHPCS on PHP 8.2–8.4; unit tests, PHPStan, `setup:di:compile` on Magento 2.4.6–2.4.8).
- Packaging: `composer.json` version 0.1.0, `php ^8.2`, `magento/framework ^103.0.6`; `i18n/en_US.csv`;
  `Setup/Uninstall` (`module:uninstall` drops tables and settings).
- `beehexa_mcp/limits/max_seconds` (30): time limit per MCP request.
- Admin: Diagnostics table on HexaSync > MCP Server (versions, endpoint, offloader header, mail, cron runs, audit).
- Renamed `DocumentKind` → `DocumentKindInterface` (Magento naming); no behaviour change.

### Going live (2026-12-18)

- `GET /beehexa-mcp/health`: token-less status for uptime monitors; reports the OAuth issuer the store builds for the
  request. **Check connector setup** fetches it and explains an `http://` issuer behind an https base URL (SSL
  offloader header) or a host mismatch.
- Static tokens: configurable default expiry (`beehexa_mcp/tokens/default_expiry_days`, 90; `--expires-days=0` =
  never) and an optional allowed-address list (`--ips=`, admin form; IPv4/IPv6 and CIDR). A token used elsewhere
  counts as a wrong token for that address (failed-login limit, audited with the reason).
- Connections of an admin account are revoked when its password changes, it is deactivated or deleted
  (`admin_user_save_after` / `admin_user_delete_after`).
- Notifications: admin notification inbox entries and e-mails for a new connection (to the person who connected and
  to optional security contacts) and for a flood of failed logins (once per IP per hour). Config group
  `beehexa_mcp/notifications`.
- README: "Going live" (SSL offloader header, client IP, Varnish pass, `/.well-known/`, WAF/bot rules, monitoring).

### Endpoint and protocol

- `POST /beehexa-mcp` on the official PHP SDK `mcp/sdk` 0.10. Serves both protocol eras without sessions:
  `initialize` clients (e.g. MCP Inspector 2.18) and `_meta` clients (e.g. Claude Code).
- `GET`/`DELETE` → 405. Request bodies capped at 256 KiB. Responses are never cached. No PHP session is started.
- Only store base-URL hosts are accepted (DNS-rebinding protection). Behind a reverse proxy, a store host in
  `X-Forwarded-Host` is accepted. No CORS.

### Tokens and access (added 2026-12-16)

- One read-only Bearer token per client, separate from HexaSync (table `beehexa_mcp_token`).
  - 256-bit random, stored as a SHA-256 hash, shown once.
  - Optional expiry; revoke one token without touching the others; last-used time.
  - Missing, invalid, expired or revoked token → 401, before the body is read.
  - The single token of earlier builds is migrated as "Default (migrated)" and keeps working.
- Per-token limits: which tools, which websites, personal data yes/no, requests per minute.
  - Website-limited tokens only see orders, products, stocks and sources of their websites; anything else is
    "not found" / "unknown".
- Tools can be switched off for every token (Configuration > Tools > Disabled Tools).
  - They read store-scoped values from their own websites' store views, whichever store URL they call.
- Rate limits: per token (default 60/min) and per IP for wrong tokens (default 20/min) → 429 + `Retry-After`.
  A valid token is never blocked by someone else's failures.
- Audit log of every request (token, IP, tool, arguments, result, duration, personal data returned), with an
  admin grid, its own ACL, and nightly cleanup (default 90 days). Failed logins: at most one row per IP and
  60 rows in total per minute.

### Connectors / OAuth (in progress, 2026-12-17)

- Configuration > Connectors (OAuth), off by default. When on: OAuth discovery documents at
  `/.well-known/oauth-protected-resource[/beehexa-mcp]`, `/.well-known/oauth-authorization-server` and
  `/.well-known/openid-configuration` (one issuer per store domain), and the 401 challenge names the resource
  metadata and scopes. Scopes: `catalog:read`, `inventory:read`, `orders:read`, `invoices:read`, `shipments:read`,
  `creditmemos:read`, `customers:pii`, `offline_access`.
- Client registration at `/beehexa-mcp/oauth/register` (RFC 7591, public clients) and client-id metadata
  documents (CIMD, fetched with SSRF guards and cached 24 h). Only allowed apps (Claude, ChatGPT, Claude Code by
  default; configurable) may register; unused dynamic clients are deleted after 30 days.
- Authorization code flow with PKCE (S256 only): `/beehexa-mcp/oauth/authorize` sends the person to the Magento
  admin login and a consent page (HexaSync ACL "Connect AI apps"), where they untick data they don't want to share
  and pick websites; Magento's post-login and 2FA detours are resumed automatically. Codes are single use (60 s);
  every authorize response carries `iss`. `/beehexa-mcp/oauth/token` issues one-hour access tokens (rows in the
  token table, restricted like admin-issued tokens) and rotating refresh tokens (reuse revokes the connection);
  `/beehexa-mcp/oauth/revoke` (RFC 7009). What a person can grant = store policy ∩ their admin role's ACL,
  re-evaluated on every token issue **and on every request** (a role change, a deactivated account or a policy
  change applies at once). `tools/list` names each tool's scope in `_meta.securitySchemes`.
- **HexaSync > MCP Connections**: every connection (admin user, app, data, websites, connected / last used) with
  Revoke; ACL `Beehexa_McpServer::connections`. The audit log records the admin user and app behind OAuth calls.
  "Check connector setup" on the MCP Server page fetches the store's own discovery URLs and reports problems
  (e.g. a web server swallowing `/.well-known/`).
- Hardening after review (2026-12-17): `authorize` is rate limited per IP; client-id metadata documents are only
  fetched for Claude Code or when "Allow Other Apps" is on, and refusals are cached; the consent page is tied to the
  browser that started the request and warns when it was not (pasted link); scheme comes from Magento's SSL
  offloader setting, not a client header; `http://[::1]:<port>` loopback redirects work. Note: the redirect to the
  consent page does reveal the admin path to anyone who can register a client — do not treat the admin path as
  a secret.

### Security and privacy

- Endpoint off by default; when off, it answers 404.
- Order output is an allowlist: no names, e-mail, phone, addresses or comments.
  - Opt-in `expose_pii` adds contact data, addresses and status history, only for tokens allowed to see
    personal data.
  - IP addresses and payment additional information are never returned.

### Admin and CLI

- **HexaSync > MCP Server**: endpoint URLs, status, token list with create / revoke.
- **HexaSync > MCP Audit Log**: grid with filters.
- ACL `Beehexa_McpServer::config` and `Beehexa_McpServer::audit_log`, plus `Beehexa_Base::hexasync` so restricted
  roles see the menu.
- Stores > Configuration > Beehexa > MCP Server: enable flag, privacy flag, disabled tools, rate limits, audit log.
- `bin/magento beehexa:mcp:token:create|list|revoke` (replaces `token:generate`).

### Tests and dev tooling

- PHPUnit suite: 141 tests.
- End-to-end smoke scripts (`dev/smoke/all.sh`), which also run through a public tunnel URL.
- Fixtures: known orders (incl. timezone edges and a duplicate `increment_id` across store views), known low stock
  levels, a second website with its own stock, product and order, and a restricted admin role.
- `dev/smoke/platform.py`: tokens, tool access, website scope, personal data, rate limits, audit log.
- `dev/smoke/all.sh` now fails when unit tests fail (it used to report green) and runs the admin checks too.

### Verified

- Magento 2.4.8-p5 on PHP 8.3: full checklist and `setup:di:compile`.
- Install on 2.4.7-p10 on PHP 8.2 with an existing lock.
- MCP Inspector 2.18 and Claude Code.
