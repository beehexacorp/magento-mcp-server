# Beehexa MCP Server — Magento 2 module

A **read-only remote MCP server** (Model Context Protocol) inside your Magento 2 store. AI agents such as Claude Code,
the HexaSync chatbot or MCP Inspector connect over HTTP and look up orders, products and stock. They cannot change
anything.

- Package: `beehexacorp/module-mcp-server`, module `Beehexa_McpServer`
- Endpoint: `https://<your-store>/beehexa-mcp`
- Status: 0.1.0-dev. Private; not on Packagist yet.
- Design and plan: [beehexacorp/magento-mcp-server-specs](https://github.com/beehexacorp/magento-mcp-server-specs)

## Requirements

| | Supported |
|---|---|
| Magento | 2.4.7+, or 2.4.6 running on PHP 8.2 |
| PHP | `^8.2` (required by `mcp/sdk`) |
| Depends on | [`mcp/sdk`](https://packagist.org/packages/mcp/sdk) `0.10.*`, [`beehexacorp/magento-base`](https://packagist.org/packages/beehexacorp/magento-base) `^2.4` (installed automatically) |

Tested on Magento 2.4.8-p5 (PHP 8.3). Installation verified on 2.4.7-p10 (PHP 8.2).

## Installation

The repository is private. Give Composer a GitHub token that can read it (`auth.json` → `github-oauth`), then run:

```bash
composer config repositories.beehexa-mcp-server vcs https://github.com/beehexacorp/magento-mcp-server
composer require beehexacorp/module-mcp-server:dev-main
php bin/magento module:enable Beehexa_Base Beehexa_McpServer
php bin/magento setup:upgrade
php bin/magento cache:flush
```

Notes:
- `mcp/sdk` pulls in the Composer plugin `php-http/discovery`. The root `composer.json` of Magento 2.4.7+ already
  allows it. On an older root, run `composer config allow-plugins.php-http/discovery true` first, or a
  non-interactive install stops at the plugin prompt.
- Composer 2.9+ blocks packages with security advisories. On an existing store with a `composer.lock` this module
  installs fine. A **brand-new** 2.4.7/2.4.8 project may not resolve because of advisories on Magento core
  dependencies (`league/flysystem`, `web-token/jwt-framework`). That is unrelated to this module.

## Setup

1. **Enable the endpoint:** `Stores > Configuration > Beehexa > MCP Server > General > Enable MCP Endpoint`. It is
   **off by default**; while off, `/beehexa-mcp` answers 404 to everyone.
2. **Create a token per agent or person:** `HexaSync > MCP Server > Create Token`. The token is shown **once**;
   only a hash is stored. Each token can be limited (see [Tokens](#tokens)) and revoked on its own. From the CLI:
   ```bash
   php bin/magento beehexa:mcp:token:create "Claude Code - Jane" --expires-days=90
   php bin/magento beehexa:mcp:token:create "Chatbot EU" --websites=eu --tools=get_order,list_orders --rate-limit=30
   php bin/magento beehexa:mcp:token:list
   php bin/magento beehexa:mcp:token:revoke <id>
   ```
3. **Connect an agent** with the endpoint URL shown on that page and the token:
   ```bash
   # Claude Code
   claude mcp add --transport http magento https://<your-store>/beehexa-mcp \
       --header "Authorization: Bearer <token>"

   # MCP Inspector (CLI mode)
   npx @modelcontextprotocol/inspector --cli https://<your-store>/beehexa-mcp --transport http \
       --header "Authorization: Bearer <token>" --method tools/list
   ```

## Connectors (claude.ai, Claude Desktop, ChatGPT)

Staff can add the store to an AI app as a *custom connector* without handling tokens:

1. Admin: `Stores > Configuration > Beehexa > MCP Server > Connectors (OAuth) > Enable Connectors = Yes`. Review
   *Allowed Apps* (Claude, ChatGPT, Claude Code by default) and *Data Connectors May Read*. Give the roles that may
   connect the ACL **Connect AI apps (OAuth consent)**. Then press **Check connector setup** on
   `HexaSync > MCP Server`: it fetches the store's own discovery URLs and tells you if the web server swallows
   `/.well-known/` (common with certificate tooling) or a CDN alters the 401 challenge.
2. Staff: in the AI app, add a custom connector with the endpoint URL (`https://<your-store>/beehexa-mcp`). The
   browser opens the Magento admin login (with 2FA if enabled), then a consent page listing what the app asked for.
   They untick what they don't want to share, pick websites, and press **Allow**.
3. `HexaSync > MCP Connections` lists every connection (who, which app, what, when) with **Revoke**.

What a connection may read is the intersection of three things: the store's *Data Connectors May Read*, the
person's admin role (each scope maps to one Magento ACL "view" permission: orders need *Sales > Operations >
Orders > Actions > View*, invoices *Invoices*, shipments *Shipments*, credit memos *Credit Memos*, products and
stock *Catalog > Products*, personal data *Customers > All Customers* plus the store's personal-data switch), and
what they chose at consent. This is re-evaluated on every request, so a role change or a deactivated account cuts
the connection at once.

Protocol: OAuth 2.1 authorization code + PKCE (S256), discovery via `/.well-known/oauth-protected-resource[/beehexa-mcp]`
and `/.well-known/oauth-authorization-server` (one issuer per store domain), dynamic client registration (RFC 7591)
and client-id metadata documents, `iss` in authorization responses (RFC 9207), `resource` (RFC 8707), one-hour
access tokens, rotating refresh tokens (reuse revokes the connection; lifetime *Connection Lifetime*), RFC 7009
revocation. Scopes: `catalog:read`, `inventory:read`, `orders:read`, `invoices:read`, `shipments:read`,
`creditmemos:read`, `customers:pii`, `offline_access`. Connectors only ever get read access.

Troubleshooting: "Couldn't reach the MCP server" in claude.ai usually means the discovery URLs are not served
(run *Check connector setup*), the store is not reachable from the app's servers (firewall / WAF / IP allowlist),
or the admin login happens on a different domain that the browser blocks.

## Tokens

Every client gets its own token. Each token has:

| Setting | Admin form / CLI | Effect |
|---|---|---|
| Name | `name` (required) | Shown in the token list and the audit log |
| Expiry | `--expires-days=N` | After that the token gets 401. Default: never |
| Tools | `--tools=a,b` | Only these tools are listed and callable. Default: all tools |
| Websites | `--websites=base,b2b` | Orders, products, stocks and sources of these websites only. Default: all |
| Personal data | `--allow-pii` | May see customer data, **only while** *Expose Customer Personal Data* is on. Default: no |
| Rate limit | `--rate-limit=N` | Requests per minute. Default: the configured limit (60) |

A website-limited token reads store-scoped values (names, status, website prices) from its own websites' store
views, whichever store URL it calls. It cannot tell other websites exist: their orders and products are "not found", their store
and website codes are "unknown", and error messages only list codes in scope. Revoking stops a token immediately
(the row stays for the audit trail). Tools switched off under *Configuration > Tools > Disabled Tools* are off for
every token.

Upgrading from a version with a single token: the existing token keeps working. It appears as
"Default (migrated)", unrestricted and allowed to see personal data (as before, the store switch still decides).

## Tools

Eleven tools; every one advertises `readOnlyHint: true`. No tool writes.

| Tool | Arguments | Returns |
|---|---|---|
| `get_inventory` | `sku`, `website?` | With MSI: salable qty per stock (and the websites it serves) and qty per source. Without MSI: stock item qty / in-stock. Composite products: `qty: null` plus a note to query child SKUs. |
| `find_product` | `query`, `by?` = `auto` \| `sku` \| `name`, `page?`, `page_size?` (≤ 100) | `auto`: exact SKU if one exists, else name contains. Returns id, sku, name, type, status, visibility, price. Out-of-stock products are included even when the storefront hides them. |
| `get_order` | `increment_id` **or** `entity_id`, `store?` | Status, totals, line items, dates in UTC and store-local. `increment_id` is unique per store view only; without `store`, every match comes back with its `store_code`. |
| `list_orders` | `status?`, `date_from?`, `date_to?` (YYYY-MM-DD, store-local, inclusive), `store?`, `page?`, `page_size?` (≤ 100) | Order summaries, newest first. No dates = last 7 days. At most 90 days per call. The timezone used is echoed back. |
| `list_low_stock` | `limit?` (default 10, ≤ 100), `website?`, `max_qty?` | The lowest-stock products across the catalog, lowest first ("10 items with the smallest salable qty"). With MSI: salable qty per stock (on hand + reservations − out-of-stock threshold), ranked in one query per stock and re-checked with Magento's `GetProductSalableQty`. Without MSI: stock item qty. Only products assigned to a website the stock serves are ranked. Composite, Manage Stock = No and disabled products are not ranked. |

| `get_invoice`, `get_shipment`, `get_creditmemo` | `increment_id` **or** `entity_id` **or** `order_increment_id` **or** `order_id`, `store?` | One document by its own number / id, or every document of an order. Header (dates in UTC and store-local, store code, order number), totals or tracking (carrier, tracking number, MSI source), line items. Never payment transaction data. |
| `list_invoices`, `list_shipments`, `list_creditmemos` | `status?` (invoices: open/paid/canceled; credit memos: open/refunded/canceled), `date_from?`, `date_to?`, `store?`, `page?`, `page_size?` (≤ 100) | Summaries in a store-local date window, newest first; same window rules as `list_orders`. |

Limits are enforced: `page_size > 100` is rejected by the input schema (JSON-RPC `-32602`, which names the limit),
and a range over 90 days is a tool error. Unknown SKUs, orders and store codes return a clean tool error, never a 500.

## Security and privacy

- **Read-only** by construction, and separate from the HexaSync integration (whose token can write).
- **Bearer tokens**: 256-bit random, one per client, stored only as a SHA-256 hash and looked up by it. A missing,
  wrong, expired or revoked token gets `401` with `WWW-Authenticate: Bearer`, and the request body is never read.
- **Rate limits**: per token (default 60 requests/minute) and per IP for wrong tokens (default 20/minute). Over the
  limit: `429`, `Retry-After`, JSON-RPC error `-32029`. A valid token is never blocked by someone else's failures.
  Counters live in the Magento cache (fixed one-minute windows; may overshoot slightly under concurrency). Behind a
  proxy or CDN, configure Magento to see the client IP, or all clients share one IP for the failed-login limit.
- **Audit log** (`HexaSync > MCP Audit Log`): one row per request with time, token, IP, User-Agent, tool,
  arguments, result, error, duration and whether personal data was returned. `ping` and notifications are not
  recorded; failed logins and rate-limited requests at most once per minute per IP / token. Kept 90 days by default
  (nightly cron). Logging never fails a request.
- **Personal data is off by default.** Output is an allowlist, so names, e-mail, phone, addresses and order
  comments are dropped. `Stores > Configuration > Beehexa > MCP Server > Privacy > Expose Customer Personal Data`
  adds contact data, addresses and status history, **for tokens allowed to see personal data**. Remember that this
  data then goes to the agent's model provider. `remote_ip`, `x_forwarded_for` and payment additional information are **never** returned.
- **Host check (DNS-rebinding protection):** only the hosts of the store views' base URLs are accepted. Behind a
  reverse proxy, a store host in `X-Forwarded-Host` is accepted. No CORS grant: this is a server-to-server API.
- **Request handling:** request bodies are capped at 256 KiB. `GET`/`DELETE` → 405. Responses are `no-store` and
  never full-page cached. No PHP session is started for the endpoint.
- ACL (under `Beehexa_Base::hexasync`, which this module declares): `Beehexa_McpServer::config` protects the MCP
  Server page (tokens) and the configuration section; `Beehexa_McpServer::audit_log` the audit log;
  `Beehexa_McpServer::connect` lets a role connect AI apps; `Beehexa_McpServer::connections` lets a role see and
  revoke every connection.

## Protocol

Built on the official PHP SDK [`mcp/sdk`](https://github.com/modelcontextprotocol/php-sdk) 0.10. The endpoint serves
both protocol eras **without sessions**:

- clients that open with `initialize` (protocol ≤ 2025-11-25, e.g. MCP Inspector 2.18), and
- clients using the per-request `_meta` envelope (2026-07-28, e.g. Claude Code).

No `Mcp-Session-Id` is issued and nothing is stored on the server: one JSON-RPC message in, one response out, which
suits PHP-FPM.

## Configuration paths

| Path | Default | Meaning |
|---|---|---|
| `beehexa_mcp/general/enabled` | `0` | Endpoint on/off (off → 404) |
| `beehexa_mcp/privacy/expose_pii` | `0` | Include customer contact data, addresses and comments (tokens allowed to see personal data only) |
| `beehexa_mcp/tools/disabled` | — | Comma-separated tools switched off for every token |
| `beehexa_mcp/limits/requests_per_minute` | `60` | Default per-token limit; `0` = none |
| `beehexa_mcp/limits/failed_auth_per_minute` | `20` | Wrong tokens per IP before 429; `0` = none |
| `beehexa_mcp/audit/enabled` | `1` | Record requests in the audit log |
| `beehexa_mcp/audit/retention_days` | `90` | Days to keep audit rows; `0` = forever |

| `beehexa_mcp/oauth/enabled` | `0` | Connectors (OAuth) on/off |
| `beehexa_mcp/oauth/apps` | `claude,chatgpt,claude_code` | Apps allowed to connect |
| `beehexa_mcp/oauth/allow_other_apps` | `0` | Let unknown OAuth clients ask for access |
| `beehexa_mcp/oauth/max_scopes` | all read scopes | The most a connection may be granted |
| `beehexa_mcp/oauth/refresh_token_days` | `30` | Connection lifetime without re-login |

Tokens (admin-issued and OAuth access tokens) live in table `beehexa_mcp_token`, the audit log in
`beehexa_mcp_audit_log`, connectors in `beehexa_mcp_oauth_client` / `_request` / `_grant` / `_refresh`.

## Development

```text
Controller/Index/Index.php       POST /beehexa-mcp: enable gate → auth → rate limit → body checks → MCP transport → audit
Model/Mcp/ServerFactory.php      mcp/sdk server + transport; registers the tools this token may use
Model/Tool/*                     the tools (ToolInterface) and ToolPool (tools injected via etc/di.xml)
Model/Tool/SalesDocument/*       get_*/list_* for invoices, shipments, credit memos: two classes × DocumentKind (di.xml virtual types)
Model/Output/SalesDocumentMapper.php  allowlist for those documents (+ addresses/comments when allowed)
Model/Auth/*                     tokens (table, value object, options), Bearer validator, request context
Model/Scope/ScopeGuard.php       websites / store views a token may read
Model/Privacy/PiiPolicy.php      store switch AND token permission
Model/Http/RateLimiter.php       per-minute counters in the Magento cache
Model/Audit/AuditLogger.php      audit rows; Cron/CleanAuditLog.php removes old ones
Model/OAuth/*                    scopes, issuer/metadata, clients (DCR, CIMD), requests, grants, refresh tokens,
                                 per-request authorization; Controller/Oauth/* the endpoints;
                                 Controller/Adminhtml/Oauth/Consent.php + Observer/Adminhtml/ResumeConsent.php the consent page
Model/Output/OrderMapper.php     order allowlist (+ PII fields when allowed)
Model/Input/DateRange.php        store-local dates → UTC [from, to)
dev/fixtures/                    restricted admin role; known orders, stock, a second website; SQL helper
dev/smoke/                       end-to-end checks (curl / Python)
Test/Unit/                       PHPUnit
```

Add a tool: implement `Model/Tool/ToolInterface` with a public `execute(...)` whose parameter names match the input
schema, throw `Mcp\Server\Exception\ToolCallException` for errors the agent should see, use `ScopeGuard` for
anything store- or website-bound, and register the class in `etc/di.xml` under `ToolPool`'s `tools` argument.

`dev/` (fixtures and smoke scripts) is excluded from release archives (`.gitattributes`) and its PHP scripts refuse
to run outside the CLI; use a source checkout or a path repository to get it.

Tests, from the Magento root of a dev store with sample data (the order fixture refuses to run unless
`system/smtp/disable = 1`; the stock fixture changes the stock of 13 sample SKUs):

```bash
vendor/bin/phpunit -c dev/tests/unit/phpunit.xml.dist vendor/beehexacorp/module-mcp-server/Test/Unit
php vendor/beehexacorp/module-mcp-server/dev/fixtures/orders.php    # known orders (+ invoice, tracked shipment, credit memo), re-dated to "now"
php vendor/beehexacorp/module-mcp-server/dev/fixtures/stock.php     # known low stock levels + a reservation
php vendor/beehexacorp/module-mcp-server/dev/fixtures/websites.php  # website mcp_b2b: own stock, product, order

# from the module repo, against the running store:
MCP_TOKEN=<token> dev/smoke/all.sh http://localhost:8090 <docker-compose-dir>
# connectors only (enables them for the run): python3 -I dev/smoke/oauth.py http://localhost:8090 <docker-compose-dir>
```

When developing with a Composer **path** repository, keep the module **inside** the Magento root (e.g.
`dev-modules/`). Magento refuses to read templates that a symlink resolves to outside the root.

## License

Proprietary — © Beehexa. All rights reserved.
