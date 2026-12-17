#!/usr/bin/env python3
"""OAuth connector checks on the dev stack (phase A). Enables Connectors for the run and restores it.

Usage: python3 -I dev/smoke/oauth.py [base_url] [compose_dir]
"""
import json
import subprocess
import sys
import urllib.error
import urllib.request

BASE = sys.argv[1] if len(sys.argv) > 1 else "http://localhost:8090"
COMPOSE_DIR = sys.argv[2] if len(sys.argv) > 2 else "/srv/magento/mcp-dev"
failures = 0


def magento(*args):
    out = subprocess.run(["docker", "compose", "exec", "-T", "php", "php", "bin/magento", *args], cwd=COMPOSE_DIR,
                         capture_output=True, text=True)
    if out.returncode != 0:
        raise RuntimeError(f"bin/magento {args[0]} failed: {out.stdout}{out.stderr}")
    return out.stdout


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


SECTIONS = [discovery_section, register_section]

set_oauth(True)
try:
    for section in SECTIONS:
        print(f"--- {section.__name__}")
        section()
finally:
    set_oauth(False)

sys.exit(1 if failures else 0)
