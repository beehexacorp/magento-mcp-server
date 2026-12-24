# Beehexa MCP Server for Magento 2

Let an AI assistant answer questions about your store — *"Is order 000000123 shipped? What's the tracking
number?"*, *"Which products are about to run out?"*, *"How many refunds last week?"* — by reading the store
directly, with the permissions you choose. Nothing can be changed through it.

`Beehexa_McpServer` adds a **read-only remote MCP server** ([Model Context Protocol](https://modelcontextprotocol.io))
to Magento 2 at `https://<your-store>/beehexa-mcp`. Two ways to connect:

| | Who | How |
|---|---|---|
| **Connectors** | Shop staff using claude.ai, Claude Desktop or ChatGPT | Add the store as a custom connector, log in with their Magento admin account, choose what the app may read. No tokens to copy. |
| **Access tokens** | Developers, Claude Code, MCP Inspector, the HexaSync chatbot, your own agents | An admin creates a token (limited to tools, websites, rate), the client sends it as `Authorization: Bearer`. |

- Package [`beehexa/module-mcp-server`](https://packagist.org/packages/beehexa/module-mcp-server) on Packagist, module `Beehexa_McpServer`
- Status: 0.1.0 (first release)
- Design notes and plans: [beehexacorp/magento-mcp-server-specs](https://github.com/beehexacorp/magento-mcp-server-specs)

## Contents

- [Requirements](#requirements)
- [Installation](#installation)
- [Quick start](#quick-start)
- [What the assistant can read (tools)](#what-the-assistant-can-read-tools)
- [Connectors (claude.ai, Claude Desktop, ChatGPT)](#connectors-claudeai-claude-desktop-chatgpt)
- [Access tokens](#access-tokens)
- [Permissions: how the three layers combine](#permissions-how-the-three-layers-combine)
- [Personal data](#personal-data)
- [Audit log and rate limits](#audit-log-and-rate-limits)
- [Going live: proxies, CDNs, caches, monitoring](#going-live-proxies-cdns-caches-monitoring)
- [Configuration reference](#configuration-reference)
- [Admin pages, ACL and CLI](#admin-pages-acl-and-cli)
- [Security notes](#security-notes)
- [Troubleshooting](#troubleshooting)
- [Upgrading](#upgrading)
- [Development](#development)

## Requirements

| | Supported |
|---|---|
| Magento Open Source / Adobe Commerce | 2.4.6 (on PHP 8.2), 2.4.7, 2.4.8 |
| PHP | 8.2, 8.3, 8.4 — the floor is set by `mcp/sdk`, which needs PHP 8.2 |
| Multi-Source Inventory | Optional: with MSI the stock tools report salable quantity per stock and source; without it they fall back to the legacy stock item |
| Search engine | Not needed: the tools read the database, not OpenSearch |
| Dependencies (installed by Composer) | [`mcp/sdk`](https://packagist.org/packages/mcp/sdk) 0.10.x (the official PHP MCP SDK), [`beehexacorp/magento-base`](https://packagist.org/packages/beehexacorp/magento-base) ^2.4 (the HexaSync admin menu) |

Tested on Magento 2.4.8-p5 / PHP 8.3 (full test suite) and installed on 2.4.7-p10 / PHP 8.2. The CI matrix
(`.github/workflows/ci.yml`) covers 2.4.6 / 8.2, 2.4.7 / 8.2 + 8.3 and 2.4.8 / 8.3 + 8.4 when the repository has
repo.magento.com keys.

## Installation

From the Magento root, with Composer (the package is on Packagist, no extra repository needed):

```bash
composer require beehexa/module-mcp-server
php bin/magento module:enable Beehexa_Base Beehexa_McpServer
php bin/magento setup:upgrade
php bin/magento setup:di:compile      # production mode
php bin/magento setup:static-content:deploy -f   # production mode (admin templates)
php bin/magento cache:flush
```

Then turn the endpoint on: `Stores > Configuration > Beehexa > MCP Server > General > Enable MCP Endpoint = Yes`
(it is off after installation) and continue with [Quick start](#quick-start).

Upgrading to a new version:

```bash
composer update beehexa/module-mcp-server
php bin/magento setup:upgrade && php bin/magento setup:di:compile && php bin/magento cache:flush
```

Pin a version range in `composer.json` if you prefer (`"beehexa/module-mcp-server": "^0.1"`). Release notes are in
[CHANGELOG.md](CHANGELOG.md).

Notes

- Installed before 2026-12-19 under the old name `beehexacorp/module-mcp-server`? Switch with
  `composer remove beehexacorp/module-mcp-server --no-update && composer require beehexa/module-mcp-server`;
  tables and settings are kept (same module name).
- `mcp/sdk` depends on the Composer plugin `php-http/discovery`. Magento 2.4.7+ roots already allow it; on an
  older root run `composer config allow-plugins.php-http/discovery true` first, otherwise a non-interactive install
  stops at the plugin prompt.
- Composer 2.9+ refuses packages with open security advisories. An existing store with a `composer.lock` installs
  this module without trouble; a *brand-new* 2.4.7/2.4.8 project may fail to resolve because of advisories on
  Magento's own dependencies (`league/flysystem`, `web-token/jwt-framework`), which has nothing to do with this
  module.
- Cron must run (the module's own jobs clean the audit log and expired OAuth data at night).
- Uninstall: `php bin/magento module:uninstall Beehexa_McpServer` drops the module's tables (tokens, connections,
  audit log) and settings. Export the audit log first if you need to keep it.

## Quick start

**1. Turn the endpoint on.** `Stores > Configuration > Beehexa > MCP Server > General > Enable MCP Endpoint = Yes`.
It is off after installation; while off, `/beehexa-mcp` answers 404 to everybody.

**2a. Staff with claude.ai / Claude Desktop / ChatGPT** — see [Connectors](#connectors-claudeai-claude-desktop-chatgpt):
enable *Connectors (OAuth)*, give their admin role the *Connect AI apps* permission, and let them add
`https://<your-store>/beehexa-mcp` as a custom connector in the app.

**2b. Developers and other clients** — see [Access tokens](#access-tokens): `HexaSync > MCP Server > Create Token`
(shown once), then for example:

```bash
# Claude Code
claude mcp add --transport http magento https://<your-store>/beehexa-mcp \
    --header "Authorization: Bearer <token>"

# MCP Inspector (CLI mode)
npx @modelcontextprotocol/inspector --cli https://<your-store>/beehexa-mcp --transport http \
    --header "Authorization: Bearer <token>" --method tools/list
```

**3. Ask.** Things that work well: *"status of order 000000123"*, *"tracking number for that order"*,
*"was order 000000123 refunded?"*, *"orders placed yesterday"*, *"how much stock of SKU 24-MB01 on the EU
website?"*, *"10 products with the lowest salable quantity"*, *"find products named 'yoga bag'"*,
*"invoices issued last week with status open"*.

## What the assistant can read (tools)

Eleven tools. Every tool is advertised to the client as read-only (`readOnlyHint: true`); there is no tool that
creates, changes or deletes anything. All output is an **allowlist**: only the fields listed here are ever sent.

| Tool | Arguments | What comes back |
|---|---|---|
| `find_product` | `query`, `by?` = `auto` / `sku` / `name`, `page?`, `page_size?` ≤ 100 | `auto`: exact SKU if one exists, else name contains. Id, SKU, name, type, enabled/disabled, visibility, base price. Out-of-stock products are included even when the storefront hides them. |
| `get_inventory` | `sku`, `website?` | With MSI: salable qty per stock (and the websites each stock serves) plus physical qty per source. Without MSI: stock item qty / in stock. Composite products (configurable, bundle, grouped) return `qty: null` and a note to query their children. |
| `list_low_stock` | `limit?` (10, ≤ 100), `website?`, `max_qty?` | The lowest-stock products across the catalog, lowest first. With MSI the measure is salable qty (on hand + open reservations − out-of-stock threshold), ranked in SQL and re-checked with Magento's `GetProductSalableQty`. Composite, "Manage Stock = No" and disabled products are not ranked. |
| `get_order` | `increment_id` **or** `entity_id`, `store?` | Status, state, totals, payment method, line items with ordered / invoiced / shipped / refunded quantities, dates in UTC and store-local. An order number is unique per store view only: without `store`, every match is returned with its `store_code`. |
| `list_orders` | `status?`, `date_from?`, `date_to?`, `store?`, `page?`, `page_size?` ≤ 100 | Summaries, newest first. Dates are calendar days in the store's timezone (echoed back). No dates = last 7 days; at most 90 days per call. |
| `get_invoice`, `get_shipment`, `get_creditmemo` | `increment_id` **or** `entity_id` **or** `order_increment_id` **or** `order_id`, `store?` | One document by its own number or id, or every document of an order. Header (numbers, dates, store), totals (invoice / credit memo), tracking numbers with carrier and the MSI source (shipment), line items. |
| `list_invoices`, `list_shipments`, `list_creditmemos` | `status?`, `date_from?`, `date_to?`, `store?`, `page?`, `page_size?` ≤ 100 | Summaries in a store-local date window, same rules as `list_orders`. Invoice status: open / paid / canceled; credit memo: open / refunded / canceled. |

Never returned, by any tool: payment transaction ids and payment "additional information", customer IP addresses
(`remote_ip`, `x_forwarded_for`), and — unless [personal data](#personal-data) is switched on for the caller —
names, e-mails, phone numbers, addresses and order comments.

Limits are real errors, not silent truncation: `page_size` above 100 is rejected by the input schema (JSON-RPC
`-32602` naming the limit) and a window over 90 days is a tool error. Unknown SKUs, orders and store codes give a
clean tool error, never a 500.

## Connectors (claude.ai, Claude Desktop, ChatGPT)

The module embeds an OAuth 2.1 authorization server, so the AI apps that only support OAuth can connect without
anyone copying a token. The person logs in with their **Magento admin account**; what the app may read is limited by
the store's settings, their admin role, and what they tick on the consent page.

### Admin setup (once)

1. `Stores > Configuration > Beehexa > MCP Server > Connectors (OAuth)`:
   - **Enable Connectors** = Yes.
   - **Allowed Apps**: Claude (claude.ai, Desktop, mobile), ChatGPT, Claude Code are allowed by default. Apps are
     recognised by their OAuth callback addresses; nothing else can ask your staff for access.
   - **Allow Other Apps**: keep **No** unless you run your own MCP client.
   - **Data Connectors May Read**: the most any connection can be granted (default: everything the module can read).
   - **Connection Lifetime**: how long a connection lives without logging in again (default 30 days).
2. Give the admin roles that may connect the ACL permission **HexaSync > Connect AI apps (OAuth consent)**
   (`System > Permissions > User Roles`). Roles that should see and revoke *everyone's* connections also get
   **MCP Connections**.
3. On `HexaSync > MCP Server`, press **Check connector setup**. It fetches the store's own discovery documents over
   the public URL and reports what a connector would see — this is where you learn that the web server swallows
   `/.well-known/` (common with certificate tooling) or that a CDN/WAF rewrites the 401 challenge.

### What staff do

1. In the app, add a custom connector with the endpoint URL `https://<your-store>/beehexa-mcp`
   (claude.ai: *Settings > Connectors > Add custom connector*; ChatGPT: developer mode > connectors).
2. The browser opens the Magento admin login (with 2FA if the store uses it).
3. A consent page shows the app's name, where the browser will be sent back to, and the data the app asked for.
   They untick what they don't want to share, optionally restrict to some websites, and press **Allow**. If they
   never started this in the app themselves — someone sent them the link — the page says so; they should press
   **Deny**.
4. Done. The app refreshes its access by itself until the connection is revoked, expires, or the person loses the
   right to connect.

### Managing connections

`HexaSync > MCP Connections` lists every connection: admin user, app, what it may read, websites, when it was made
and last used, with **Revoke**. Revoking cuts access on the next request. The audit log shows the admin user and
app behind every call made through a connection.

### Scopes

Each scope maps to one Magento "view" permission. A person can only grant what their own role allows.

| Scope | Unlocks | Admin role must have |
|---|---|---|
| `catalog:read` | `find_product` | Catalog > Inventory > Products |
| `inventory:read` | `get_inventory`, `list_low_stock` | Catalog > Inventory > Products |
| `orders:read` | `get_order`, `list_orders` | Sales > Operations > Orders > Actions > View |
| `invoices:read` | `get_invoice`, `list_invoices` | Sales > Operations > Invoices |
| `shipments:read` | `get_shipment`, `list_shipments` | Sales > Operations > Shipments |
| `creditmemos:read` | `get_creditmemo`, `list_creditmemos` | Sales > Operations > Credit Memos |
| `customers:pii` | Names, e-mails, phones, addresses, comments in the tools above | Customers > All Customers, **and** the store's personal-data switch |
| `offline_access` | A refresh token ("stay connected") | — |

### Protocol details (for client developers)

OAuth 2.1 authorization code with PKCE (S256 only). Discovery at `/.well-known/oauth-protected-resource`
(also with the `/beehexa-mcp` suffix) and `/.well-known/oauth-authorization-server` (`openid-configuration` returns
the same document); one issuer per store domain, no path. Clients register dynamically (RFC 7591, public clients
only) or present a client-id metadata document (CIMD). Endpoints under `/beehexa-mcp/oauth/`: `authorize`, `token`
(form-encoded; `authorization_code` and `refresh_token`), `register`, `revoke` (RFC 7009). Authorization responses
carry `iss` (RFC 9207); the `resource` parameter (RFC 8707) is checked against the endpoint URL. Access tokens
last one hour; refresh tokens rotate on every use, and a rotated-away token presented again revokes the connection.
`tools/list` names each tool's scope in `_meta.securitySchemes`. The unauthenticated 401 carries
`WWW-Authenticate: Bearer resource_metadata="…", scope="…"`.

## Access tokens

For clients that send a header: `HexaSync > MCP Server > Create Token` (the token is shown **once**; only a hash
is stored), or on the command line:

```bash
php bin/magento beehexa:mcp:token:create "Claude Code - Jane" --expires-days=90
php bin/magento beehexa:mcp:token:create "Chatbot EU" --websites=eu --tools=get_order,list_orders --rate-limit=30
php bin/magento beehexa:mcp:token:list
php bin/magento beehexa:mcp:token:revoke <id>
```

| Setting | CLI | Effect |
|---|---|---|
| Name | argument | Shown in the token list and the audit log |
| Expiry | `--expires-days=N` | 401 afterwards. Default: the configured default (90 days); `0` = never |
| Tools | `--tools=a,b` | Only these are listed and callable. Default: all |
| Websites | `--websites=base,eu` | Orders, products, stocks and sources of these websites only. Default: all |
| Personal data | `--allow-pii` | May see customer data, only while the store's personal-data switch is on. Default: no |
| Rate limit | `--rate-limit=N` | Requests per minute. Default: the configured limit (60) |
| Allowed addresses | `--ips=a,b/24` | IPs / CIDR ranges (IPv4 and IPv6) the token may be used from; elsewhere it counts as a wrong token. Default: any |

Give every client its own token so one can be revoked without touching the others. Revoking takes effect
immediately (the row stays for the audit trail). A website-limited token cannot tell other websites exist: their
orders and products are "not found", their codes are "unknown", and it reads store-scoped values (names, prices)
from its own websites' store views whichever store URL it calls.

## Permissions: how the three layers combine

What a caller can actually read is the **intersection** of:

1. **Store policy** — *Disabled Tools*, *Data Connectors May Read*, the personal-data switch.
2. **The identity** — a token's own limits (tools, websites, personal data, rate), or for a connector the admin
   role's ACL *as it is right now* plus the account being active.
3. **The consent** (connectors) — what the person ticked.

For connectors this is evaluated on **every request**, so changing a role, deactivating an account or tightening
the store policy cuts a live connection at once, without waiting for a token to expire.

## Personal data

Off by default. With `Stores > Configuration > Beehexa > MCP Server > Privacy > Expose Customer Personal Data = Yes`,
callers that are *also* allowed to see it (a token created with `--allow-pii`, or a connection granted
`customers:pii`) get customer name, e-mail, phone, billing and shipping addresses, and order / document comments.
Keep in mind that this data is then sent to the AI provider the client uses. Every audit row records whether
personal data was returned.

## Audit log and rate limits

**Audit log** (`HexaSync > MCP Audit Log`): one row per request — time, token or connection (admin user and app),
IP, user agent, method, tool, arguments (truncated to 2 KB), result (ok / tool error / protocol error / rate limited /
unauthorized), HTTP status, error message, duration, personal data returned. `ping` and protocol notifications
are not recorded; failed logins and rate-limited requests at most once per minute per IP / token, and at most 60
failed-login rows per minute in total. Kept 90 days by default; a nightly cron deletes older rows. Logging never
fails a request.

**Rate limits**: per token / connection (default 60 requests per minute; a token can have its own), and per IP for
wrong tokens (default 20 per minute) plus the OAuth endpoints. Over the limit: HTTP 429 with `Retry-After` (JSON-RPC
error `-32029` on the MCP endpoint). A valid token is never blocked by someone else's failures. Counters live in the
Magento cache in fixed one-minute windows and may overshoot slightly under heavy concurrency. Behind a proxy or
CDN, configure Magento to see the real client IP, or every client shares one IP for the failed-login limit.

## Going live: proxies, CDNs, caches, monitoring

Everything below is about the infrastructure in front of Magento. Run **Check connector setup** (`HexaSync > MCP
Server`) after each change: it fetches `/beehexa-mcp/health` and the discovery documents through the public URL and
names the setting to fix.

**1. TLS termination (load balancer, Cloudflare, nginx in front of Varnish).** Magento only knows a request was
https if the proxy tells it. Set `Stores > Configuration > General > Web > Base URLs (Secure) > Offloader header`
to the header your proxy sends (usually `X-Forwarded-Proto`) and make sure the proxy sets it. Otherwise the OAuth
issuer and all discovery URLs come out as `http://…`, and connectors refuse them. The health endpoint shows the
issuer the store is building:

```bash
curl -s https://shop.example/beehexa-mcp/health
# {"status":"ok","time":"…","endpoint":"/beehexa-mcp","connectors":true,"issuer":"https://shop.example"}
```

**2. Client IP.** Failed-login limits, per-token address allowlists, the audit log and the flood alert use the IP
Magento sees. Behind a proxy that is the proxy's address unless the web server restores the real one. For nginx:

```nginx
# nginx behind Cloudflare: trust CF-Connecting-IP from Cloudflare's ranges only
set_real_ip_from 173.245.48.0/20;   # …all of https://www.cloudflare.com/ips/
real_ip_header CF-Connecting-IP;
# behind your own load balancer: set_real_ip_from <lb-ip>; real_ip_header X-Forwarded-For; real_ip_recursive on;
```

**3. Varnish / full-page cache.** The MCP endpoint is `POST` and never cached, but the discovery documents are
`GET`. Pass the whole prefix so nothing is served from or stored in the cache:

```vcl
sub vcl_recv {
    if (req.url ~ "^/beehexa-mcp" || req.url ~ "^/\.well-known/(oauth-|openid-)") {
        return (pass);
    }
}
```

**4. `/.well-known/` handled by the web server.** Some nginx configs serve `/.well-known/` from disk (ACME
challenges). Keep that for `acme-challenge` only and let the rest reach Magento:

```nginx
location ^~ /.well-known/acme-challenge/ { root /var/www/letsencrypt; }
# everything else under /.well-known/ falls through to the Magento front controller
```

**5. WAF, bot protection, geo-blocking.** The AI app's servers fetch `/.well-known/oauth-*` and call
`/beehexa-mcp` from their own network, with a non-browser user agent. Cloudflare *Bot Fight Mode*, managed
challenges and country blocks will stop them. Add a rule that **skips** bot protection and challenges for
`/beehexa-mcp*` and `/.well-known/oauth-*`. Both apps publish their egress IP ranges if you prefer an allowlist.

**6. Uptime monitoring.** Point your monitor at `GET /beehexa-mcp/health` (no token; `200` with `"status":"ok"`).
It answers `404` when the endpoint is disabled, exactly like the endpoint itself.

**7. Notifications.** `Stores > Configuration > … > MCP Server > Notifications`: new connections and floods of
failed logins go to the admin notification inbox, the person who connected gets an e-mail, and optional security
contact addresses get both (at most one flood e-mail per address and hour). Magento's e-mail sending must work
(`Stores > Configuration > Advanced > System > Mail Sending Settings`).

**8. Several domains.** The OAuth issuer is the scheme and host of the request, so a store with one domain per
website is several "servers" to the AI apps: a connection made through `shop.example` works only through
`shop.example`. Staff add the domain of the website they work with; `Check connector setup` tests the default
store view's domain.

**9. Tokens for servers.** Give static tokens an expiry (the default is 90 days) and, when the client has a fixed
address, an allowed-address list. Prefer connectors for people: a connection ends by itself when the admin's
password changes, the account is deactivated or deleted, or the connection lifetime passes.

## Configuration reference

`Stores > Configuration > Beehexa > MCP Server` (default scope only).

| Path | Default | Meaning |
|---|---|---|
| `beehexa_mcp/general/enabled` | `0` | Endpoint on/off (off → 404 for everyone, connectors included) |
| `beehexa_mcp/privacy/expose_pii` | `0` | Allow customer personal data for callers that may see it |
| `beehexa_mcp/tools/disabled` | — | Tools switched off for every caller (comma-separated) |
| `beehexa_mcp/tokens/default_expiry_days` | `90` | Expiry of a new token when none is chosen; `0` = never |
| `beehexa_mcp/limits/requests_per_minute` | `60` | Default per-token limit; `0` = none |
| `beehexa_mcp/limits/failed_auth_per_minute` | `20` | Wrong tokens per IP before 429; `0` = none |
| `beehexa_mcp/limits/max_seconds` | `30` | Time limit per MCP request; `0` = PHP's `max_execution_time` |
| `beehexa_mcp/audit/enabled` | `1` | Record requests |
| `beehexa_mcp/audit/retention_days` | `90` | Days to keep audit rows; `0` = forever |
| `beehexa_mcp/notifications/admin_inbox` | `1` | New connections and failed-login floods in the admin notification inbox |
| `beehexa_mcp/notifications/email_on_connect` | `1` | E-mail the admin who connected an AI app |
| `beehexa_mcp/notifications/security_email` | — | Addresses that get every security notification (comma-separated) |
| `beehexa_mcp/oauth/enabled` | `0` | Connectors (OAuth) on/off |
| `beehexa_mcp/oauth/apps` | `claude,chatgpt,claude_code` | Apps allowed to connect |
| `beehexa_mcp/oauth/allow_other_apps` | `0` | Let unknown OAuth clients ask for access |
| `beehexa_mcp/oauth/max_scopes` | all read scopes | The most a connection may be granted |
| `beehexa_mcp/oauth/refresh_token_days` | `30` | Connection lifetime without logging in again |

Database tables: `beehexa_mcp_token` (admin-issued tokens and OAuth access tokens), `beehexa_mcp_audit_log`,
`beehexa_mcp_oauth_client`, `beehexa_mcp_oauth_request`, `beehexa_mcp_oauth_grant`, `beehexa_mcp_oauth_refresh`.
Cron: `beehexa_mcp_audit_cleanup` (03:17) and `beehexa_mcp_oauth_client_cleanup` (03:23) in the default group.

## Admin pages, ACL and CLI

| Page | ACL resource (under HexaSync) | Purpose |
|---|---|---|
| `HexaSync > MCP Server` | `Beehexa_McpServer::config` | Endpoint status and URLs, connector status + setup check, tokens (create / revoke), diagnostics table for support requests |
| `HexaSync > MCP Connections` | `Beehexa_McpServer::connections` | Every OAuth connection, with Revoke |
| `HexaSync > MCP Audit Log` | `Beehexa_McpServer::audit_log` | Request log grid |
| consent page (reached from the app) | `Beehexa_McpServer::connect` | Lets the role connect AI apps |
| `Stores > Configuration > … > MCP Server` | `Beehexa_McpServer::config` | Settings above |

The module declares the `Beehexa_Base::hexasync` ACL resource itself, so a restricted role can be granted only the
MCP pages and still sees the HexaSync menu.

CLI: `beehexa:mcp:token:create|list|revoke` (see [Access tokens](#access-tokens)).

## Security notes

- **Read-only by construction**: there is no write tool, and the module does not reuse the HexaSync integration
  token (which can write).
- **Secrets are hashed**: access tokens, refresh tokens and authorization codes are stored as SHA-256 hashes;
  tokens are 256-bit random and shown once.
- **Endpoint hardening**: bodies capped at 256 KiB; `GET`/`DELETE` → 405; responses `no-store` and never
  full-page cached; no PHP session is started; only the hosts of the store views' base URLs are accepted
  (DNS-rebinding protection; behind a proxy, a store host in `X-Forwarded-Host` is accepted); no CORS grant on the
  MCP endpoint (server-to-server); the scheme of OAuth URLs follows Magento's SSL offloader setting, not a client
  header.
- **OAuth hardening**: PKCE S256 required; exact redirect-URI matching (loopback may vary the port, for Claude
  Code); only allowed apps; codes single-use for 60 s and a mismatch after a code is spent burns the connection;
  refresh-token reuse revokes the connection; `iss` on every authorization response; the consent page is tied to
  the browser that started the request and warns otherwise; client-id metadata documents are only fetched when
  they could be accepted, over https to public addresses pinned for the fetch, without redirects, with size and
  time limits.
- **Known, by design**: the redirect from `/beehexa-mcp/oauth/authorize` to the consent page reveals the admin
  path to anyone who can register a client. It cannot be hidden (the person's browser has to get there); do not
  treat the admin path as a secret — Magento does not either. `authorize` is rate limited per IP.
- **Behind a CDN/WAF**: see [Going live](#going-live-proxies-cdns-caches-monitoring).
- **Account changes end connections**: a changed admin password, a deactivated or deleted account revokes every
  connection of that admin at once (observer on the admin user model), not only on the next request.

## Troubleshooting

| Symptom | Likely cause / what to do |
|---|---|
| `/beehexa-mcp` answers 404 | Endpoint disabled (`General > Enable MCP Endpoint`), or the request came for a host that is not a store base URL. |
| 401 with a valid token | Token revoked or expired (`token:list`), used from an address outside its allowlist, or — for a connection — the admin account was deactivated, deleted or its password changed, lost the *Connect AI apps* permission, or the connection was revoked (`MCP Connections`). |
| **Check connector setup**: "builds http:// OAuth URLs" | The proxy terminates TLS and Magento does not know: set the SSL offloader header ([Going live](#going-live-proxies-cdns-caches-monitoring), step 1). |
| Every client shares one IP in the audit log / gets 429 together | Magento sees the proxy's address: restore the client IP in the web server ([Going live](#going-live-proxies-cdns-caches-monitoring), step 2). |
| No e-mail after connecting | Magento mail sending disabled or not configured; the inbox entry (bell icon) is written regardless. |
| 429 | Over the per-minute limit; wait `Retry-After` seconds, or raise the limit / give the token its own. |
| claude.ai: "Couldn't reach the MCP server" | Discovery documents not served — run **Check connector setup**; the web server handles `/.well-known/` itself; the store is not reachable from Anthropic's servers; a WAF blocks them. |
| App says the connection failed right after login | The admin login is on a different domain than the store and the browser blocked the cookie/redirect chain; or the consent request expired (10 minutes) — start again from the app. |
| Consent page: "Your admin role does not allow sharing any of the requested data" | Give the role the view permissions in the [scopes table](#scopes), or lower expectations in the app. |
| A tool is missing from the list | Disabled under *Tools > Disabled Tools*, not in the token's tool list, or (connectors) the scope wasn't granted / the role lost the permission. |
| `find_product` finds nothing but the product exists | The caller is limited to other websites. |
| Stock looks wrong | Indexers set to "on schedule" without cron, or MSI reservations pending; `get_inventory` re-checks with Magento's own salable-qty service, `list_low_stock` ranks from the index first. |

Server-side details of failures are in `var/log/system.log` / `exception.log` (prefix `Beehexa_McpServer`), never
in responses.

## Upgrading

- From a build with a single access token: the token keeps working and appears as **Default (migrated)**,
  unrestricted and allowed to see personal data (the store switch still decides). Tokens set with
  `config:set --lock-env` are migrated too; remove the leftover `beehexa_mcp/auth/token_hash` from `env.php`
  afterwards.
- New ACL resources (`connect`, `connections`) are *denied* to existing restricted roles until you grant them —
  Magento inherits "allow" from the parent only for roles that were never re-saved; re-save such roles after
  upgrading if they should not get the new pages.
- Run `setup:upgrade` (new tables and columns) and, in production mode, `setup:di:compile`.

## Development

Layout:

```text
Controller/Index/Index.php             POST /beehexa-mcp: enable → auth (token or OAuth) → rate limit → body checks → MCP → audit
Controller/Oauth/*                     register, authorize, token, revoke (frontend, no form key)
Controller/Router/WellKnown.php        /.well-known/oauth-* → Controller/Wellknown/*
Controller/Adminhtml/*                 MCP Server page, tokens, consent page, connections, audit log, setup check
Observer/Adminhtml/ResumeConsent.php   brings the person back to the consent page after Magento's login / 2FA detour
Model/Mcp/ServerFactory.php            mcp/sdk server + transport; registers only the tools the caller may use
Model/Tool/*                           the tools (ToolInterface), ToolPool (tools injected via etc/di.xml)
Model/Tool/SalesDocument/*             get_*/list_* for invoices, shipments, credit memos: two classes × DocumentKind
Model/Output/*                         allowlist mappers (orders, sales documents)
Model/Auth/*                           token table, Bearer validation, request context, token options
Model/OAuth/*                          scopes, issuer/metadata, clients (DCR, CIMD), requests, grants, refresh tokens,
                                       AdminScopes (ACL evaluation), TokenIssuer, RequestAuthorizer (per request)
Model/Scope/ScopeGuard.php             websites / store views the caller may read
Model/Privacy/PiiPolicy.php            store switch AND caller permission
Model/Http/RateLimiter.php             per-minute counters in the Magento cache
Model/Audit/AuditLogger.php            audit rows; Cron/* housekeeping
dev/fixtures/                          known orders (+ invoice, tracked shipment, credit memo), stock levels, a second
                                       website, a restricted admin role, a SQL helper — dev stores only
dev/smoke/                             end-to-end checks (bash / Python) against a running store
Setup/Uninstall.php                    module:uninstall drops tables and settings
i18n/en_US.csv                         phrases (i18n:collect-phrases); copy it for other locales
Test/Unit/                             PHPUnit
.github/workflows/ci.yml               lint + Magento Coding Standard on PHP 8.2–8.4; unit tests, PHPStan and
                                       di:compile on Magento 2.4.6–2.4.8 (needs repo.magento.com keys as secrets)
```

Adding a tool: implement `Model/Tool/ToolInterface` with a public `execute(...)` whose parameter names match the
input schema; throw `Mcp\Server\Exception\ToolCallException` for errors the agent should see; use `ScopeGuard` for
anything store- or website-bound and `PiiPolicy` before emitting personal data; register the class in `etc/di.xml`
under `ToolPool`'s `tools` argument; map it to a scope in `Model/OAuth/Scope.php`.

Tests (from the Magento root of a dev store with sample data; the order fixture refuses to run unless
`system/smtp/disable = 1`, the stock fixture changes 13 sample SKUs, the websites fixture adds a website):

```bash
vendor/bin/phpunit -c dev/tests/unit/phpunit.xml.dist vendor/beehexa/module-mcp-server/Test/Unit
vendor/bin/phpcs --standard=vendor/beehexa/module-mcp-server/phpcs.xml.dist -n   # Magento Coding Standard, errors
vendor/bin/phpstan analyse -c vendor/beehexa/module-mcp-server/phpstan.neon.dist
php vendor/beehexa/module-mcp-server/dev/fixtures/orders.php
php vendor/beehexa/module-mcp-server/dev/fixtures/stock.php
php vendor/beehexa/module-mcp-server/dev/fixtures/websites.php

# from the module repo, against the running store (Docker compose dir for bin/magento calls):
MCP_TOKEN=<token> dev/smoke/all.sh http://localhost:8090 <compose-dir>          # everything
python3 -I dev/smoke/oauth.py http://localhost:8090 <compose-dir>               # connectors only (enables them for the run)
```

Releasing: bump `version` in `composer.json` and the CHANGELOG heading to the same number, commit, then tag that
commit with the same number (`git tag -a 0.2.0 -m ... && git push origin 0.2.0`). Packagist skips a tag whose
`composer.json` version does not match it.

`dev/` is excluded from release archives (`.gitattributes`) and its PHP scripts refuse to run outside the CLI.
When developing with a Composer *path* repository, keep the module inside the Magento root (e.g. `dev-modules/`):
Magento refuses to read templates that a symlink resolves to outside the root. After adding controllers, flush all
caches (the action list is cached).

## About Beehexa

[Beehexa](https://www.beehexa.com/) builds HexaSync, an integration platform that keeps
e-commerce stores in sync with ERP, CRM, POS and accounting systems.

**[Company profile](https://www.beehexa.com/resources/slides/company-profile/)** · [Website](https://www.beehexa.com/) · support@beehexa.com

## License

Proprietary — © Beehexa. All rights reserved.
