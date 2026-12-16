# Beehexa MCP Server — Magento 2 module

A **read-only remote MCP server** (Model Context Protocol) inside your Magento 2 store. AI agents such as Claude Code,
the HexaSync chatbot or MCP Inspector connect over HTTP and look up orders, products and stock. They cannot change
anything.

- Package: `beehexacorp/module-mcp-server`, module `Beehexa_McpServer`
- Endpoint: `https://<your-store>/beehexa-mcp`
- Status: MVP (0.1.0-dev). Private; not on Packagist yet.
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
2. **Create the access token:** `HexaSync > MCP Server > Generate Token`. The token is shown **once**; only a hash
   is stored. *Regenerate* invalidates the old token immediately. From the CLI:
   ```bash
   php bin/magento beehexa:mcp:token:generate              # first token
   php bin/magento beehexa:mcp:token:generate --regenerate # replace it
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

## Tools

Five tools; every one advertises `readOnlyHint: true`. No tool writes.

| Tool | Arguments | Returns |
|---|---|---|
| `get_inventory` | `sku`, `website?` | With MSI: salable qty per stock (and the websites it serves) and qty per source. Without MSI: stock item qty / in-stock. Composite products: `qty: null` plus a note to query child SKUs. |
| `find_product` | `query`, `by?` = `auto` \| `sku` \| `name`, `page?`, `page_size?` (≤ 100) | `auto`: exact SKU if one exists, else name contains. Returns id, sku, name, type, status, visibility, price. |
| `get_order` | `increment_id` **or** `entity_id`, `store?` | Status, totals, line items, dates in UTC and store-local. `increment_id` is unique per store view only; without `store`, every match comes back with its `store_code`. |
| `list_orders` | `status?`, `date_from?`, `date_to?` (YYYY-MM-DD, store-local, inclusive), `store?`, `page?`, `page_size?` (≤ 100) | Order summaries, newest first. No dates = last 7 days. At most 90 days per call. The timezone used is echoed back. |
| `list_low_stock` | `limit?` (default 10, ≤ 100), `website?`, `max_qty?` | The lowest-stock products across the catalog, lowest first ("10 items with the smallest salable qty"). With MSI: salable qty per stock (on hand + reservations − out-of-stock threshold), ranked in one query per stock and re-checked with Magento's `GetProductSalableQty`. Without MSI: stock item qty. Composite, Manage Stock = No and disabled products are not ranked. |

Limits are enforced: `page_size > 100` is rejected by the input schema (JSON-RPC `-32602`, which names the limit),
and a range over 90 days is a tool error. Unknown SKUs, orders and store codes return a clean tool error, never a 500.

## Security and privacy

- **Read-only** by construction, and separate from the HexaSync integration (whose token can write).
- **Bearer token**: 256-bit random, stored as a SHA-256 hash, compared in constant time. A missing or wrong token
  gets `401` with `WWW-Authenticate: Bearer`, and the request body is never read.
- **Personal data is off by default.** Output is an allowlist, so names, e-mail, phone, addresses and order
  comments are dropped. `Stores > Configuration > Beehexa > MCP Server > Privacy > Expose Customer Personal Data`
  adds contact data, addresses and status history. Remember that this data then goes to the agent's model
  provider. `remote_ip`, `x_forwarded_for` and payment additional information are **never** returned.
- **Host check (DNS-rebinding protection):** only the hosts of the store views' base URLs are accepted. Behind a
  reverse proxy, a store host in `X-Forwarded-Host` is accepted. No CORS grant: this is a server-to-server API.
- **Request handling:** request bodies are capped at 256 KiB. `GET`/`DELETE` → 405. Responses are `no-store` and
  never full-page cached. No PHP session is started for the endpoint.
- ACL: `Beehexa_McpServer::config` (under `Beehexa_Base::hexasync`, which this module declares) protects the admin
  page and the configuration section.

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
| `beehexa_mcp/privacy/expose_pii` | `0` | Include customer contact data, addresses and comments |
| `beehexa_mcp/auth/token_hash` | — | `sha256:<hex>` of the token; managed by the admin page / CLI |

## Development

```text
Controller/Index/Index.php       POST /beehexa-mcp: enable gate → auth → body checks → MCP transport
Model/Mcp/ServerFactory.php      mcp/sdk server + transport; tools injected via etc/di.xml
Model/Tool/*                     the five tools (ToolInterface)
Model/Output/OrderMapper.php     order allowlist (+ PII fields when enabled)
Model/Input/DateRange.php        store-local dates → UTC [from, to)
Model/Auth/*                     token manager, Bearer validator
dev/fixtures/                    restricted admin role; known orders for tests
dev/smoke/                       end-to-end checks (curl / Python)
Test/Unit/                       PHPUnit
```

Add a tool: implement `Model/Tool/ToolInterface` with a public `execute(...)` whose parameter names match the input
schema, throw `Mcp\Server\Exception\ToolCallException` for errors the agent should see, and register the class in
`etc/di.xml` under `ServerFactory`'s `tools` argument.

Tests, from the Magento root of a dev store with sample data (the order fixture refuses to run unless
`system/smtp/disable = 1`; the stock fixture changes the stock of 13 sample SKUs):

```bash
vendor/bin/phpunit -c dev/tests/unit/phpunit.xml.dist vendor/beehexacorp/module-mcp-server/Test/Unit
php vendor/beehexacorp/module-mcp-server/dev/fixtures/orders.php    # known orders, re-dated to "now"
php vendor/beehexacorp/module-mcp-server/dev/fixtures/stock.php     # known low stock levels + a reservation

# from the module repo, against the running store:
MCP_TOKEN=<token> dev/smoke/all.sh http://localhost:8090 <docker-compose-dir>
```

When developing with a Composer **path** repository, keep the module **inside** the Magento root (e.g.
`dev-modules/`). Magento refuses to read templates that a symlink resolves to outside the root.

## License

Proprietary — © Beehexa. All rights reserved.
