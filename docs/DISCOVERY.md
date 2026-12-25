# Discovery — `/.well-known/ai-site-connector.json`

AI Site Connector serves a tiny public JSON file at a stable path so AI tooling and integrations can detect the plugin and the URLs of its sub-surfaces (MCP transport, OpenAPI spec, tools catalog) without trial-and-error probing. The pattern is modeled on the OAuth 2.0 [`.well-known`](https://datatracker.ietf.org/doc/html/rfc8414) convention.

## URL

```
https://<your-wp-site>/.well-known/ai-site-connector.json
```

Served by [`includes/class-discovery.php`](../includes/class-discovery.php) via a top-priority rewrite rule. The response is cacheable for 5 minutes (`Cache-Control: public, max-age=300`) and CORS-open (`Access-Control-Allow-Origin: *`).

## Payload (spec version 1)

```json
{
  "spec_version": "1",
  "plugin": "ai-site-connector",
  "version": "0.9.0",
  "homepage": "https://github.com/tyhallcsu/ai-site-connector",
  "rest_namespace": "ai-site-connector/v1",
  "rest_base": "https://example.com/wp-json/ai-site-connector/v1",
  "openapi_url": "https://example.com/wp-json/ai-site-connector/v1/openapi.json",
  "tools_catalog_url": "https://example.com/wp-json/ai-site-connector/v1/tools",
  "capabilities_url": "https://example.com/wp-json/ai-site-connector/v1/me/capabilities",
  "mcp": {
    "enabled": true,
    "http": "https://example.com/wp-json/ai-site-connector/v1/mcp",
    "protocol_version": "2025-11-25",
    "protocol_versions": ["2025-11-25", "2025-06-18", "2025-03-26", "2024-11-05"]
  },
  "auth_methods": ["basic_auth_application_password"],
  "status": "active"
}
```

### Field reference

| Field | Type | Meaning |
| --- | --- | --- |
| `spec_version` | string | Discovery file schema version. Bumped when fields are renamed, removed, or change shape. Additive changes (new optional fields) do not bump. Current: `"1"`. |
| `plugin` | string | Stable plugin slug — `"ai-site-connector"`. A tool can use this to confirm it found the right plugin (e.g. distinguish from a future unrelated `.well-known` file). |
| `version` | string | Installed plugin version. SemVer. |
| `homepage` | string (URL) | Project homepage on GitHub. |
| `rest_namespace` | string | The REST namespace under `wp-json/`. Stable across versions; the plugin's contract is "all routes live under this namespace." |
| `rest_base` | string (URL) | Fully-resolved base URL for the namespace. `rest_namespace` joined to the WP site's `rest_url()`. Tools should prefer this over hand-building the URL. |
| `rest_route_style` | string, optional | Present only on plain-permalink sites, value `"query"`: `rest_base` is `home/index.php?rest_route=/ai-site-connector/v1`, so append a path and then join query parameters with `&` (for example `...?rest_route=/ai-site-connector/v1/media/audit&limit=5`). The plugin also accepts a second `?` inside `rest_route` for its own routes. The OpenAPI document carries the same hint as `servers[0].x-rest-route-style`. Additive field; no `spec_version` bump. |
| `openapi_url` | string (URL) | OpenAPI 3 spec for every route in the namespace. Generated live from the REST registry — new routes appear automatically. 1-hour cache. Public. |
| `tools_catalog_url` | string (URL) | `GET /tools` — every REST and MCP tool with per-tool allow state for the calling user; MCP-only tools (core `/wp/v2` proxies and in-process read tools) have `surface: "mcp"` and the `core_route` they mirror. Requires authentication; the URL is public, the payload is not. |
| `capabilities_url` | string (URL) | `GET /me/capabilities`: the caller's own roles, capabilities and usable tool permissions. Requires authentication. Additive field. |
| `mcp.enabled` | boolean | `false` when `AI_SITE_CONNECTOR_MCP_DISABLE` turns the MCP endpoint off; then `mcp.http` and `mcp.protocol_version` are `null`, `mcp.protocol_versions` is empty, and `GET /tools` reports every tool with `surface: "rest"` and no `mcp_tool`. Additive field; no `spec_version` bump. |
| `mcp.http` | string (URL) \| null | HTTP MCP transport endpoint (JSON-RPC 2.0 over POST); `null` when `mcp.enabled` is `false`. |
| `mcp.protocol_version` | string \| null | Newest MCP protocol version the server speaks; `null` when `mcp.enabled` is `false`. Additive field. |
| `mcp.protocol_versions` | string[] | Every MCP protocol version accepted, newest first; empty when `mcp.enabled` is `false`. Additive field. |
| `auth_methods` | string[] | Supported auth schemes. Always includes `"basic_auth_application_password"`; `"oauth2_bearer"` is added when an OAuth authorization server is configured (see below). |
| `oauth_protected_resource` | string (URL) \| null | RFC 9728 protected resource metadata URL for the MCP endpoint, or `null` when OAuth is not configured. Additive field; no `spec_version` bump. |
| `status` | string | One of `"active"` (normal), `"degraded"` (a sub-surface is disabled — e.g. MCP killed via `AI_SITE_CONNECTOR_MCP_DISABLE`), reserved for future use. The current implementation always emits `"active"`. |

## MCP sign-in challenge and OAuth metadata (RFC 9728)

A `401` from the MCP endpoint carries a `WWW-Authenticate` header so MCP clients learn how to sign in:

```
WWW-Authenticate: Basic realm="example.com", charset="UTF-8"
```

The plugin is **not** an OAuth authorization server. If the site runs one (an OAuth server plugin or an external identity provider that authenticates `Authorization: Bearer` requests through WordPress's `determine_current_user`), advertise its issuer URL so remote MCP connectors can discover it:

```php
// wp-config.php: comma-separated issuer URLs (https; http only for localhost).
define( 'AI_SITE_CONNECTOR_OAUTH_AUTHORIZATION_SERVERS', 'https://auth.example.com' );
// or: add_filter( 'ai_site_connector_oauth_authorization_servers', fn () => array( 'https://auth.example.com' ) );
```

With an issuer configured:

- `GET /.well-known/oauth-protected-resource/wp-json/ai-site-connector/v1/mcp` (and the root form `/.well-known/oauth-protected-resource`) returns the RFC 9728 document: `resource` (the MCP URL), `authorization_servers`, `bearer_methods_supported: ["header"]`, `resource_name`, `resource_documentation`.
- MCP `401` responses add a Bearer challenge first: `WWW-Authenticate: Bearer resource_metadata="https://example.com/.well-known/oauth-protected-resource/wp-json/ai-site-connector/v1/mcp", Basic realm="example.com", charset="UTF-8"`.
- `auth_methods` lists `oauth2_bearer` and `oauth_protected_resource` holds the metadata URL.
- **Subdirectory installs.** RFC 9728 puts the well-known segment right after the host, so when WordPress lives at `https://example.com/blog` the metadata URL is `https://example.com/.well-known/oauth-protected-resource/blog/wp-json/ai-site-connector/v1/mcp`. That host-root path is outside the WordPress directory, so the web server must hand it to WordPress for the document to be served, for example with Apache in the host root's `.htaccess`: `RewriteRule ^\.well-known/oauth-protected-resource/blog/ /blog/index.php [L]`, or with nginx: `location ^~ /.well-known/oauth-protected-resource/blog/ { try_files $uri /blog/index.php?$args; }`. The plugin recognises the request path either way, and still answers the older `/blog/.well-known/oauth-protected-resource/...` form. If you cannot add the rewrite, advertise the in-WordPress location instead: `add_filter( 'ai_site_connector_oauth_protected_resource_metadata_url', fn () => home_url( '/.well-known/oauth-protected-resource' ) );`. Clients that follow the `WWW-Authenticate` header then find it, but clients that derive the URL from the MCP URL do not.
- A signed-in request that carries a Bearer access token (an `Authorization: Bearer` header, or an `access_token` query or form-body parameter as RFC 6750 allows) and no Application Password or cookie session counts as an AI client, like an AI credential's Application Password: the kill switch, read-only mode and rate limits also apply to it on WordPress core routes (`/wp/v2/*`, `/batch/v1`), and it cannot create, change or delete Application Passwords or set a login password, email or roles through `/wp/v2/users`. If an OAuth or JWT plugin signs AI clients in with Bearer tokens without an issuer configured here, opt in with `add_filter( 'ai_site_connector_is_bearer_ai_request', '__return_true' )`. The filter also runs, defaulting to false, for a signed-in REST request that carries no recognised token (an authentication plugin that reads its own header or cookie); its third argument says whether a token was sent, so `__return_true` opts in every REST client that is not an Application Password or a wp-admin cookie session.

Without an issuer, the metadata path is not served (WordPress answers as usual) and only the Basic challenge is sent. `AI_SITE_CONNECTOR_DISCOVERY_DISABLE` also turns the metadata document and the Bearer challenge off.

## Disabling the discovery file

Some operators don't want the plugin's presence to be auto-detectable. Define the kill switch in `wp-config.php`:

```php
define( 'AI_SITE_CONNECTOR_DISCOVERY_DISABLE', true );
```

The rewrite rule is then not registered and `/.well-known/ai-site-connector.json` returns a 404 (handled by WordPress's normal template hierarchy).

## How to consume it

### From a shell

```bash
curl -fsSL https://example.com/.well-known/ai-site-connector.json | jq .
```

If the response is HTTP 404, the plugin is not installed (or discovery is disabled). If it is HTTP 200 but missing `rest_namespace`, the discovery file is corrupt — file a bug.

### From the bundled stdio MCP server

The [stdio MCP bridge](../examples/mcp-server/) does not consume the discovery file directly — it expects an explicit site URL via `WORDPRESS_SITE_URL` (or a connection-pack JSON file). Higher-level launchers that pick a site URL from user input can call the discovery URL first to confirm the plugin is installed.

### From a tool integration

A typical bootstrap looks like:

1. User pastes a WordPress site URL.
2. Integration fetches `{site}/.well-known/ai-site-connector.json`.
3. If present, integration uses `mcp.http` as the MCP endpoint and `tools_catalog_url` as the tool inventory.
4. Integration asks user for an Application Password (via the plugin's Tools → AI Site Connector page).
5. Integration calls `mcp.http` with `Authorization: Basic base64(user:app-password)`.

## Compatibility

| Plugin version | `spec_version` | Notes |
| --- | --- | --- |
| 0.8.0+ | `"1"` | Initial discovery file (closes #18). |

Backwards-incompatible changes to existing fields require a major plugin release AND a `spec_version` bump. Additive fields are not breaking and do not require a bump.

## See also

- [OpenAPI spec](../includes/class-openapi.php) — the source of truth for route shapes.
- [`GET /tools`](../includes/class-rest-controller.php) — the runtime tool catalog the discovery file points at.
- [`examples/mcp-server/`](../examples/mcp-server/) — the stdio MCP server in this repository (not in the plugin ZIP).
