#!/usr/bin/env python3
"""OAuth connector checks on the dev stack (phase A). Enables Connectors for the run and restores it.

Usage: python3 -I dev/smoke/oauth.py [base_url] [compose_dir]
"""
import base64
import hashlib
import html
from http.cookiejar import CookieJar
import json
import os
import re
import secrets
import subprocess
import sys
import urllib.error
import urllib.parse
import urllib.request

BASE = sys.argv[1] if len(sys.argv) > 1 else "http://localhost:8090"
COMPOSE_DIR = sys.argv[2] if len(sys.argv) > 2 else "/srv/magento/mcp-dev"
failures = 0


MODULE = "dev-modules/magento-mcp-server"


def php(*args):
    out = subprocess.run(["docker", "compose", "exec", "-T", "php", "php", *args], cwd=COMPOSE_DIR,
                         capture_output=True, text=True)
    if out.returncode != 0:
        raise RuntimeError(f"php {args[0]} failed: {out.stdout}{out.stderr}")
    return out.stdout


def magento(*args):
    return php("bin/magento", *args)


def http(method, path, data=None, headers=None):
    """-> (status, body bytes, headers)"""
    req = urllib.request.Request(BASE + path, data=data, method=method, headers=headers or {})
    try:
        with urllib.request.urlopen(req, timeout=60) as resp:
            return resp.status, resp.read(), resp.headers
    except urllib.error.HTTPError as e:
        return e.code, e.read(), e.headers


def check(name, ok, detail=""):
    global failures
    print(("PASS " if ok else "FAIL ") + name + ("" if ok else f": {detail}"))
    failures += 0 if ok else 1


def sql(statement, *binds):
    out = subprocess.run(["docker", "compose", "exec", "-T", "php", "php", "dev-modules/magento-mcp-server/dev/fixtures/sql.php",
                          statement, *map(str, binds)], cwd=COMPOSE_DIR, capture_output=True, text=True)
    return json.loads(out.stdout)


def set_oauth(enabled):
    magento("config:set", "beehexa_mcp/oauth/enabled", "1" if enabled else "0")
    magento("cache:clean", "config")


def discovery_section():
    status, body, headers = http("GET", "/.well-known/oauth-protected-resource")
    prm = json.loads(body) if status == 200 else None
    check("PRM document served", prm is not None and headers.get("Content-Type", "").startswith("application/json"), (status, body[:200]))
    check("PRM: resource is this base + /beehexa-mcp, one authorization server = issuer",
          prm and prm["resource"] == BASE + "/beehexa-mcp" and prm["authorization_servers"] == [BASE], prm)
    check("PRM: scopes include orders:read and offline_access",
          prm and {"orders:read", "offline_access"} <= set(prm["scopes_supported"]), prm)
    status, body2, _ = http("GET", "/.well-known/oauth-protected-resource/beehexa-mcp")
    check("PRM with path suffix identical", status == 200 and json.loads(body2) == prm, body2[:200])

    status, body, headers = http("GET", "/.well-known/oauth-authorization-server")
    asm = json.loads(body) if status == 200 else None
    check("AS metadata served, no-store, CORS *", asm is not None and "no-store" in headers.get("Cache-Control", "")
          and headers.get("Access-Control-Allow-Origin") == "*", (status, dict(headers)))
    check("AS metadata: issuer, endpoints, S256, none, CIMD, iss, registration",
          asm and asm["issuer"] == BASE and asm["authorization_endpoint"] == BASE + "/beehexa-mcp/oauth/authorize"
          and asm["token_endpoint"] == BASE + "/beehexa-mcp/oauth/token" and asm["registration_endpoint"] == BASE + "/beehexa-mcp/oauth/register"
          and asm["code_challenge_methods_supported"] == ["S256"] and asm["token_endpoint_auth_methods_supported"] == ["none"]
          and asm["client_id_metadata_document_supported"] is True and asm["authorization_response_iss_parameter_supported"] is True, asm)
    status, body, _ = http("GET", "/.well-known/openid-configuration")
    check("openid-configuration mirrors AS metadata", status == 200 and json.loads(body) == asm, body[:200])

    status, body, headers = http("POST", "/beehexa-mcp", data=b'{"jsonrpc":"2.0","id":1,"method":"ping"}',
                                 headers={"Content-Type": "application/json", "Accept": "application/json"})
    www = headers.get("WWW-Authenticate", "")
    check("401 challenge points at resource metadata and names scopes",
          status == 401 and f'resource_metadata="{BASE}/.well-known/oauth-protected-resource/beehexa-mcp"' in www and 'scope="' in www, www)

    status, _, _ = http("GET", "/.well-known/acme-challenge/anything")
    check("other .well-known paths untouched (not 200 JSON from us)", status != 200, status)

    set_oauth(False)
    try:
        s1 = http("GET", "/.well-known/oauth-authorization-server")[0]
        s2 = http("GET", "/.well-known/oauth-protected-resource")[0]
        www = http("POST", "/beehexa-mcp", data=b"{}", headers={"Content-Type": "application/json"})[2].get("WWW-Authenticate", "")
        check("connectors off: discovery 404, plain Bearer challenge", s1 == 404 and s2 == 404 and "resource_metadata" not in www, (s1, s2, www))
    finally:
        set_oauth(True)


def register(body, headers=None):
    status, raw, hdrs = http("POST", "/beehexa-mcp/oauth/register", data=json.dumps(body).encode(),
                             headers={"Content-Type": "application/json", **(headers or {})})
    try:
        return status, json.loads(raw)
    except ValueError:
        return status, raw[:200]


def register_section():
    status, r = register({"client_name": "Claude", "redirect_uris": ["https://claude.ai/api/mcp/auth_callback"],
                          "token_endpoint_auth_method": "none", "grant_types": ["authorization_code", "refresh_token"],
                          "response_types": ["code"]})
    check("DCR: Claude registers -> 201 public client", status == 201 and r.get("client_id", "").startswith("bhxc_")
          and r.get("token_endpoint_auth_method") == "none" and r.get("client_name") == "Claude", (status, r))
    status, r = register({"redirect_uris": ["https://chatgpt.com/connector/oauth/cb_42"]})
    check("DCR: ChatGPT callback-id redirect accepted", status == 201, (status, r))
    status, r = register({"redirect_uris": ["https://evil.example/callback"]})
    check("DCR: unknown app refused (invalid_redirect_uri)", status == 400 and r.get("error") == "invalid_redirect_uri", (status, r))
    b = Browser()
    st, body, h = b.go(BASE + "/beehexa-mcp/oauth/authorize?" + urllib.parse.urlencode({"client_id": "https://evil.example/client.json", "response_type": "code"}))
    check("authorize: CIMD client id of an unknown app is refused without fetching", st == 400 and "Unknown client" in body, (st, body[:200]))
    status, r = register({"redirect_uris": ["https://claude.ai/api/mcp/auth_callback"], "token_endpoint_auth_method": "client_secret_post"})
    check("DCR: confidential client refused", status == 400 and r.get("error") == "invalid_client_metadata", (status, r))
    status, r = register("not an object")
    check("DCR: non-object body -> 400", status == 400, (status, r))
    status, _, _ = http("GET", "/beehexa-mcp/oauth/register")
    check("DCR: GET refused (Magento answers 404 for POST-only actions)", status in (404, 405), status)

    magento("config:set", "beehexa_mcp/oauth/apps", "chatgpt")
    magento("cache:clean", "config")
    try:
        status, r = register({"redirect_uris": ["https://claude.ai/api/mcp/auth_callback"]})
        check("DCR: app removed from the allowlist is refused", status == 400 and r.get("error") == "invalid_redirect_uri", (status, r))
    finally:
        magento("config:set", "beehexa_mcp/oauth/apps", "claude,chatgpt,claude_code")
        magento("cache:clean", "config")


CREDS = os.environ.get("MCP_CREDS_DIR", "/srv/magento-data/credentials")


def cred(path, key):
    """'key: value' or 'key=value' lines, like dev/smoke/all.sh reads them."""
    for line in open(path):
        if line.lower().startswith(key):
            return re.split(r"[:=]", line, 1)[1].strip()
    raise RuntimeError(f"{key} not in {path}")


class Browser:
    """A cookie-keeping client that does not follow redirects (we inspect every Location)."""

    def __init__(self):
        self.jar = CookieJar()
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.jar), NoRedirect())

    def go(self, url, data=None):
        req = urllib.request.Request(url, data=data, headers={"User-Agent": "smoke"})
        try:
            with self.opener.open(req, timeout=60) as r:
                return r.status, r.read().decode(errors="replace"), r.headers
        except urllib.error.HTTPError as e:
            return e.code, e.read().decode(errors="replace"), e.headers


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *a, **k):
        return None


def form_key(html):
    m = re.search(r'name="form_key" type="hidden" value="([^"]+)"', html) or re.search(r'FORM_KEY = \'([^\']+)\'', html)
    return m.group(1) if m else ""


def pkce():
    verifier = base64.urlsafe_b64encode(secrets.token_bytes(32)).rstrip(b"=").decode()
    challenge = base64.urlsafe_b64encode(hashlib.sha256(verifier.encode()).digest()).rstrip(b"=").decode()
    return verifier, challenge


def token_request(form):
    status, raw, _ = http("POST", "/beehexa-mcp/oauth/token", data=urllib.parse.urlencode(form).encode(),
                          headers={"Content-Type": "application/x-www-form-urlencoded"})
    try:
        return status, json.loads(raw)
    except ValueError:
        return status, raw[:200]


def mcp(token, method, params=None):
    body = {"jsonrpc": "2.0", "id": 1, "method": method}
    if params is not None:
        body["params"] = params
    status, raw, _ = http("POST", "/beehexa-mcp", data=json.dumps(body).encode(), headers={
        "Content-Type": "application/json", "Accept": "application/json, text/event-stream", "Authorization": "Bearer " + token})
    try:
        return status, json.loads(raw)
    except ValueError:
        return status, None


REDIRECT = "https://claude.ai/api/mcp/auth_callback"


def consent_flow(client_id, scope, user, password, allow=True, untick=()):
    """DCR client → authorize → admin login → consent → (code, state, verifier) or the error redirect."""
    verifier, challenge = pkce()
    state = secrets.token_urlsafe(16)
    q = urllib.parse.urlencode({"response_type": "code", "client_id": client_id, "redirect_uri": REDIRECT, "scope": scope,
                                "state": state, "code_challenge": challenge, "code_challenge_method": "S256",
                                "resource": BASE + "/beehexa-mcp"})
    b = Browser()
    status, body, headers = b.go(BASE + "/beehexa-mcp/oauth/authorize?" + q)
    consent_url = headers.get("Location", "")
    check("authorize -> 302 to the admin consent page", status == 302 and "/beehexa_mcp/oauth/consent/request/" in consent_url, (status, consent_url, body[:200]))
    if not consent_url:
        raise RuntimeError("no consent redirect; cannot continue the flow")
    # A pasted link in another browser (no cookie from authorize) must warn. Done first: Magento's default
    # "no account sharing" logs the earlier admin session out when the same user logs in elsewhere.
    other = Browser()
    st2, body2, h2 = other.go(consent_url)
    st2, body2, h2 = other.go(consent_url, urllib.parse.urlencode({"login[username]": user, "login[password]": password, "form_key": form_key(body2)}).encode())
    hops = 0
    while st2 in (301, 302) and hops < 4:
        st2, body2, h2 = other.go(h2["Location"])
        hops += 1
    check("a pasted consent link in another browser shows the 'not started here' warning", st2 == 200 and "not started in this browser" in body2, (st2, body2[:300]))
    status, body, headers = b.go(consent_url)
    check("consent page while logged out shows the admin login form", status == 200 and 'login[username]' in body, (status, body[:200]))
    status, body, headers = b.go(consent_url, urllib.parse.urlencode({"login[username]": user, "login[password]": password, "form_key": form_key(body)}).encode())
    # Magento sends a fresh login to the startup page; our observer must bring us back to the consent page.
    hops = 0
    while status in (301, 302) and hops < 4:
        status, body, headers = b.go(headers["Location"])
        hops += 1
    check("after login we land on the consent page (via the dashboard detour)", status == 200 and "beehexa-mcp-consent-form" in body, (status, body[:300]))
    check("consent page knows this browser started the request (no warning)", "not started in this browser" not in body, body[:300])
    scopes = [html.unescape(s) for s in re.findall(r'name="scopes\[\]" checked="checked"\s+id="scope-([^"]+)"', body)]
    scopes = [s for s in scopes if s not in untick]
    form = [("form_key", form_key(body)), ("decision", "allow" if allow else "deny"), ("offline", "1")] + [("scopes[]", s) for s in scopes]
    status, body, headers = b.go(consent_url, urllib.parse.urlencode(form).encode())
    loc = headers.get("Location", "")
    check("consent POST -> 302 back to the app's callback", status == 302 and loc.startswith(REDIRECT + "?"), (status, loc, body[:200]))
    params = dict(urllib.parse.parse_qsl(urllib.parse.urlsplit(loc).query))
    check("callback carries iss and the original state", params.get("iss") == BASE and params.get("state") == state, params)
    return params, verifier, scopes


def flow_section():
    user = cred(os.path.join(CREDS, "mcp-dev-admin.txt"), "user")
    password = cred(os.path.join(CREDS, "mcp-dev-admin.txt"), "password")
    status, reg = register({"client_name": "Smoke Claude", "redirect_uris": [REDIRECT], "grant_types": ["authorization_code", "refresh_token"]})
    client_id = reg["client_id"]

    params, verifier, scopes = consent_flow(client_id, "orders:read inventory:read catalog:read offline_access", user, password, untick=("catalog:read",))
    check("callback carries a code", params.get("code", "").startswith("bhxcode_"), params)

    status, t = token_request({"grant_type": "authorization_code", "code": params["code"], "code_verifier": "wrong" * 10,
                               "redirect_uri": REDIRECT, "client_id": client_id})
    check("token: wrong code_verifier -> invalid_grant", status == 400 and t.get("error") == "invalid_grant", (status, t))
    status, t = token_request({"grant_type": "authorization_code", "code": params["code"], "code_verifier": verifier,
                               "redirect_uri": REDIRECT, "client_id": client_id})
    check("token: a code is single use (burnt by the failed attempt)", status == 400, (status, t))

    params, verifier, scopes = consent_flow(client_id, "orders:read inventory:read catalog:read offline_access", user, password, untick=("catalog:read",))
    status, t = token_request({"grant_type": "authorization_code", "code": params["code"], "code_verifier": verifier,
                               "redirect_uri": REDIRECT, "client_id": client_id, "resource": BASE + "/beehexa-mcp"})
    check("token: code + PKCE -> access + refresh token, chosen scopes only",
          status == 200 and t.get("token_type") == "Bearer" and t.get("access_token", "").startswith("bhxmcp_at_")
          and t.get("refresh_token", "").startswith("bhxmcp_rt_") and set(t.get("scope", "").split()) == {"orders:read", "inventory:read", "offline_access"}, (status, t))
    access, refresh = t["access_token"], t["refresh_token"]

    status, r = mcp(access, "tools/list")
    names = sorted(x["name"] for x in r["result"]["tools"]) if status == 200 else None
    check("access token: tools/list = tools of the granted scopes", names == ["get_inventory", "get_order", "list_low_stock", "list_orders"], names)
    status, r = mcp(access, "tools/call", {"name": "get_inventory", "arguments": {"sku": "24-MB01"}})
    check("access token: granted tool works", status == 200 and not r["result"].get("isError"), r)
    row = sql("SELECT admin_username, client_name, tool_name FROM beehexa_mcp_audit_log ORDER BY log_id DESC LIMIT 1")[0]
    check("audit log names the admin user and the app behind the connection",
          row["admin_username"] == user and row["client_name"] == "Smoke Claude" and row["tool_name"] == "get_inventory", row)
    grant = sql("SELECT username, client_name, app, scopes, revoked_at FROM beehexa_mcp_oauth_grant ORDER BY grant_id DESC LIMIT 1")[0]
    check("connection row: user, app, chosen scopes", grant["username"] == user and grant["app"] == "claude"
          and set(json.loads(grant["scopes"])) == {"orders:read", "inventory:read", "offline_access"} and grant["revoked_at"] is None, grant)

    status, t2 = token_request({"grant_type": "refresh_token", "refresh_token": refresh, "client_id": client_id})
    check("refresh: new access + new refresh token", status == 200 and t2.get("access_token") != access and t2.get("refresh_token") not in (None, refresh), (status, t2))
    check("refresh: previous access token no longer works", mcp(access, "ping")[0] == 401)
    check("refresh: new access token works", mcp(t2["access_token"], "ping")[0] == 200)
    status, t3 = token_request({"grant_type": "refresh_token", "refresh_token": refresh, "client_id": client_id})
    check("refresh: reusing the old refresh token -> invalid_grant and the connection is revoked",
          status == 400 and mcp(t2["access_token"], "ping")[0] == 401
          and token_request({"grant_type": "refresh_token", "refresh_token": t2["refresh_token"], "client_id": client_id})[0] == 400, (status, t3))

    params, verifier, _ = consent_flow(client_id, "orders:read inventory:read offline_access", user, password)
    status, t = token_request({"grant_type": "authorization_code", "code": params["code"], "code_verifier": verifier, "redirect_uri": REDIRECT, "client_id": client_id})
    check("new connection works", status == 200 and mcp(t["access_token"], "ping")[0] == 200, (status, t))
    note = sql("SELECT title, severity, is_read FROM adminnotification_inbox WHERE title LIKE 'MCP Server: % connected %' ORDER BY notification_id DESC LIMIT 1")
    check("consent adds an admin notification naming the user and the app",
          bool(note) and user in note[0]["title"] and "Smoke Claude" in note[0]["title"] and int(note[0]["severity"]) == 4, note)
    # Deactivating the account ends the connection for good: reactivating does not bring it back.
    php(f"{MODULE}/dev/fixtures/admin-active.php", user, "0")
    try:
        check("deactivated admin: access token -> 401", mcp(t["access_token"], "ping")[0] == 401)
    finally:
        php(f"{MODULE}/dev/fixtures/admin-active.php", user, "1")
    g = sql("SELECT revoked_at FROM beehexa_mcp_oauth_grant WHERE username = ? ORDER BY grant_id DESC LIMIT 1", user)
    check("…the connection itself is revoked (stays dead after reactivation)",
          bool(g) and g[0]["revoked_at"] is not None and mcp(t["access_token"], "ping")[0] == 401
          and token_request({"grant_type": "refresh_token", "refresh_token": t["refresh_token"], "client_id": client_id})[0] == 400, g)
    params, verifier, _ = consent_flow(client_id, "orders:read inventory:read offline_access", user, password)
    status, t = token_request({"grant_type": "authorization_code", "code": params["code"], "code_verifier": verifier, "redirect_uri": REDIRECT, "client_id": client_id})
    check("reactivated admin can connect again", status == 200 and mcp(t["access_token"], "ping")[0] == 200, (status, t))
    status, r = mcp(t["access_token"], "tools/list")
    meta = {x["name"]: x.get("_meta", {}).get("securitySchemes") for x in r["result"]["tools"]} if status == 200 else {}
    check("tools/list carries _meta.securitySchemes with the tool's scope",
          meta.get("get_order") == [{"type": "oauth2", "scopes": ["orders:read"]}], meta)
    # Store policy is part of every request's permission: drop orders:read and the same token loses those tools now.
    magento("config:set", "beehexa_mcp/oauth/max_scopes", "inventory:read")
    magento("cache:clean", "config")
    try:
        status, r = mcp(t["access_token"], "tools/list")
        names = sorted(x["name"] for x in r["result"]["tools"]) if status == 200 else None
        check("store policy change applies to a live access token at once", names == ["get_inventory", "list_low_stock"], names)
    finally:
        magento("config:set", "beehexa_mcp/oauth/max_scopes", "catalog:read,inventory:read,orders:read,invoices:read,shipments:read,creditmemos:read,customers:pii")
        magento("cache:clean", "config")
    status, r = mcp(t["access_token"], "tools/list")
    check("…and comes back when the policy is restored", status == 200 and len(r["result"]["tools"]) == 4, status)
    status, _, _ = http("POST", "/beehexa-mcp/oauth/revoke", data=urllib.parse.urlencode({"token": t["refresh_token"]}).encode(),
                        headers={"Content-Type": "application/x-www-form-urlencoded"})
    check("revoke endpoint -> 200 and the access token dies", status == 200 and mcp(t["access_token"], "ping")[0] == 401)

    params, _, _ = consent_flow(client_id, "orders:read", user, password, allow=False)
    check("deny -> error=access_denied", params.get("error") == "access_denied", params)

    # Errors before the client is trusted never redirect; afterwards they go to the client with iss.
    b = Browser()
    status, body, h = b.go(BASE + "/beehexa-mcp/oauth/authorize?" + urllib.parse.urlencode({"client_id": client_id, "redirect_uri": "https://evil.example/cb", "response_type": "code"}))
    check("authorize: unregistered redirect_uri -> 400 page, no redirect", status == 400 and "Location" not in h, (status, body[:200]))
    status, body, h = b.go(BASE + "/beehexa-mcp/oauth/authorize?" + urllib.parse.urlencode({"client_id": client_id, "redirect_uri": REDIRECT, "response_type": "code", "state": "s1"}))
    q = dict(urllib.parse.parse_qsl(urllib.parse.urlsplit(h.get("Location", "")).query))
    check("authorize: missing PKCE -> redirected error with iss + state", status == 302 and q.get("error") == "invalid_request" and q.get("iss") == BASE and q.get("state") == "s1", (status, q))
    _, challenge = pkce()
    status, body, h = b.go(BASE + "/beehexa-mcp/oauth/authorize?" + urllib.parse.urlencode({"client_id": client_id, "redirect_uri": REDIRECT, "response_type": "code",
                                                                                           "code_challenge": challenge, "code_challenge_method": "S256", "scope": "orders:write"}))
    q = dict(urllib.parse.parse_qsl(urllib.parse.urlsplit(h.get("Location", "")).query))
    check("authorize: unknown scope -> invalid_scope", q.get("error") == "invalid_scope", q)


SECTIONS = [discovery_section, register_section, flow_section]

if __name__ == "__main__":
    set_oauth(True)
    try:
        for section in SECTIONS:
            print(f"--- {section.__name__}")
            section()
    finally:
        set_oauth(False)

    sys.exit(1 if failures else 0)
