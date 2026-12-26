# Claude / Codex Connection Guide

This guide is for **AI agents** (Claude Code, Claude Desktop, Codex, Cursor, custom scripts) connecting to a WordPress site that has the AI Site Connector plugin installed.

## What you receive

The connection pack is JSON containing a password. Store it privately and configure authentication in the client. Keep the pack out of prompts and source control.

```json
{
  "site_name": "Example",
  "site_url": "https://example.com",
  "rest_api_base": "https://example.com/wp-json/",
  "auth_method": "basic_auth_application_password",
  "username": "ai-agent",
  "application_password": "xxxx xxxx xxxx xxxx xxxx xxxx",
  "test_endpoint": "https://example.com/wp-json/wp/v2/users/me",
  "plugin_health_endpoint": "https://example.com/wp-json/ai-site-connector/v1/health",
  "notes": "Use HTTP Basic Auth with username and application password."
}
```

Treat this exactly like a password. Never echo it back to the user. Never paste it into a public artifact, public PR, or public issue.

## Authenticating

WordPress accepts the credential as **HTTP Basic Auth**:

```
Authorization: Basic base64(username + ":" + application_password)
```

WordPress accepts the password with or without the spaces — both `xxxx xxxx xxxx ...` and the spaceless form are valid.

## Verifying access (do this first)

1. **Plugin health check** — the simplest reachability test:

   ```bash
   curl 'https://example.com/wp-json/ai-site-connector/v1/health'
   ```

   You should get JSON back. Check that `enabled` is true. The public response omits `app_passwords`.

2. **Authenticated identity check** — confirms your credentials actually work when this route is permitted by their scope. The MCP all-tools preset excludes core `users/me`; MCP clients should call `wp_whoami`. Do not widen a credential only to run this example:

   ```bash
   curl --user ai-agent \
     'https://example.com/wp-json/wp/v2/users/me'
   ```

   You should get an HTTP 200 and a JSON object describing the AI user. For 401, check the credential and header forwarding. For 403, check the account role, route scope and site policies.

curl prompts for the Application Password in an interactive terminal. Use the pack’s exact REST base.

3. **Capability introspection** — the recommended next call after auth, if the route is in scope. Tells you exactly what the credential can do, so you can stop guessing or speculatively probing endpoints.

   ```bash
   curl --user ai-agent \
     'https://example.com/wp-json/ai-site-connector/v1/me/capabilities'
   ```

   Returns the calling user's `user_id`, `login`, `roles`, an `operator_role_active` flag, a `capabilities` map of curated WP capabilities to booleans, `connector_enabled`, `read_only_mode`, `tool_permissions` (which plugin tool permissions this credential may use right now), `route_scoped` (this Application Password is limited to some routes) and `tools` (per catalog tool: `allowed`, `reason` such as `scope_off` or `wp_cap`, and `dry_run_only`; the same verdict `GET /tools` and MCP `tools/list` give). Use it to branch logic before attempting writes. MCP clients get the same answer from the `wp_whoami` tool.

4. **Site summary**:

   ```bash
   curl --user ai-agent \
     'https://example.com/wp-json/ai-site-connector/v1/site-info'
   ```

## Connecting an MCP client

The plugin serves MCP over HTTP at `/wp-json/ai-site-connector/v1/mcp` (the
connection pack's `mcp_endpoint`). **Tools → AI Site Connector → Credentials →
Generate Connection Pack** prints a ready-made snippet for each client below.

### Claude Code (CLI)

Claude Code speaks HTTP MCP natively, so it needs no Node.js, `npx` or `mcp-remote`:

```bash
claude mcp add --transport http --scope user "example.com" \
  "https://example.com/wp-json/ai-site-connector/v1/mcp" \
  --header "Authorization: Basic BASE64_OF_USERNAME_COLON_APP_PASSWORD"
```

- `--scope user` makes the server available in every project. `--scope project`
  writes it to `.mcp.json` in the repository instead. That file then holds the
  password, so keep it out of git.
- Check the connection with `claude mcp list`, or `/mcp` inside Claude Code.
- The command line lands in your shell history. Clear that entry on shared machines.

### Claude Desktop and Cursor (JSON config)

These clients start a local stdio process, so the snippet runs
[`mcp-remote`](https://www.npmjs.com/package/mcp-remote) (use a supported Node.js LTS compatible with the resolved dependencies) to proxy
the HTTP endpoint. The Authorization value lives in `env`, and `mcp-remote`
substitutes `${AUTH_HEADER}` into the header argument:

```json
{
  "mcpServers": {
    "example.com": {
      "command": "npx",
      "args": [
        "-y",
        "mcp-remote",
        "https://example.com/wp-json/ai-site-connector/v1/mcp",
        "--header",
        "Authorization:${AUTH_HEADER}"
      ],
      "env": {
        "AUTH_HEADER": "Basic BASE64_OF_USERNAME_COLON_APP_PASSWORD"
      }
    }
  }
}
```

**Windows pitfalls**

- Claude Desktop and Cursor on Windows split an argument that contains a space.
  An inline `"Authorization:Basic xxx"` argument therefore breaks. Keep the
  `${AUTH_HEADER}` form above, with no space in the argument.
- If the server log shows `spawn npx ENOENT`, the client could not find `npx.cmd`.
  Run it through `cmd`:

  ```json
  "command": "cmd",
  "args": ["/c", "npx", "-y", "mcp-remote", "https://example.com/wp-json/ai-site-connector/v1/mcp", "--header", "Authorization:${AUTH_HEADER}"]
  ```

- Config path: `%APPDATA%\Claude\claude_desktop_config.json` (Claude Desktop),
  `%USERPROFILE%\.cursor\mcp.json` (Cursor, global).

### ChatGPT and claude.ai web connectors

The plugin does **not** supply an OAuth authorization server, and a Basic-auth connection pack does not configure OAuth sign-in. Use Claude Code, the documented desktop bridge, or REST for the standard setup.

An operator with a separately configured OAuth issuer can advertise it using `AI_SITE_CONNECTOR_OAUTH_AUTHORIZATION_SERVERS`; see [discovery and protected-resource metadata](DISCOVERY.md#mcp-sign-in-challenge-and-oauth-metadata-rfc-9728). This is optional external infrastructure, not a turnkey or live-tested web-connector integration. Never remove endpoint authentication to satisfy a client.

Check the client's current authentication options before choosing this advanced path. Custom GPT Actions are untested; the OpenAPI generator now includes `operationId` values, which alone do not establish client compatibility.

### Client documentation

The repository supplies configuration examples; these links explain current vendor settings. No live client interoperability was exercised in the documentation review.

- [Claude Code HTTP MCP and custom headers](https://code.claude.com/docs/en/mcp).
- [Cursor MCP configuration](https://cursor.com/docs/context/mcp).
- [OpenAI MCP authorization](https://developers.openai.com/apps-sdk/build/auth/).

## What you can do

Read and write through the standard WordPress REST API under `/wp-json/wp/v2/`, scoped to your role's capabilities.

> See [docs/COOKBOOK.md](COOKBOOK.md) for copy-paste curl + Python recipes covering the 10 most common AI tasks.

| You can usually...                     | Capability needed                    |
| -------------------------------------- | ------------------------------------ |
| List/read posts, pages                 | `read`                               |
| Create / edit your own posts and pages | `edit_posts`, `edit_pages`           |
| Edit other users' published content    | `edit_others_posts`, `edit_others_pages` (not granted to AI Site Operator by default) |
| Upload media                           | `upload_files`                       |
| Moderate comments                      | `moderate_comments`                  |
| List users                             | `list_users`                         |
| Install/activate plugins or themes     | NOT granted — request escalation if needed |
| Edit theme/plugin files                | NOT granted — refuse the task        |

Plugin-provided helpers under `/wp-json/ai-site-connector/v1/`:

- `GET /health` — version + reachability
- `GET /me/capabilities` — what the calling credential can do (run this right after auth)
- `GET /site-info` — site basics
- `GET /plugins` — installed plugins (admin only)
- `GET /themes` — installed themes (admin only)
- `GET /pages` — paginated pages, default/max 200 per page
- `GET /posts` — paginated posts, default 50, max 200 per page

Use `page` and `per_page`; inspect `X-WP-Total` and `X-WP-TotalPages`. Tool permissions and credential scopes apply in addition to the listed WordPress capabilities.

## What you must not do

- **Do not** use the credentials to log in via `/wp-login.php`. They are not browser login passwords. WordPress can also accept them over XML-RPC; the plugin applies additional AI restrictions there.
- **Do not** persist the Application Password to a code file, git repo, public gist, or shared doc.
- **Do not** attempt to escalate privileges by calling endpoints outside your role.
- **Do not** create new users, install plugins, or edit theme files unless the user explicitly asks AND the role has the capability.
- **Do not** disable security plugins, modify `.htaccess`, or write to `wp-config.php` over REST. The plugin does not expose endpoints for those operations and core does not either by default.

## Error reference

| Status                | Meaning                                                    | What to do                                                   |
| --------------------- | ---------------------------------------------------------- | ------------------------------------------------------------ |
| `401 unauthorized`    | Credentials are wrong / missing / Application Password revoked | Stop. Ask the user for a new connection pack.                |
| `403 forbidden`       | Auth OK, but role lacks capability                         | Inspect role, route scopes, tool permissions, expiry/IP restrictions and read-only policy. Report the denial before changing access. |
| `404 not found`       | Endpoint missing — likely WP REST disabled or wrong URL    | Hit `/wp-json/` to confirm REST is reachable.                |
| `429 too many`        | Hosting rate limit                                         | Back off, retry with exponential delay.                      |
| `5xx`                 | Site error                                                 | Stop and surface the error verbatim.                         |
| Cloudflare 1020 / 403 | WAF block                                                  | Inspect the matching firewall event; allow only the needed source and route when appropriate. Keep authentication enforced. |

## Recommended workflow

1. Check public health for reachability.
2. Confirm identity using a permitted REST route or MCP `wp_whoami`. Inspect effective access.
3. Read the relevant content using the permitted tools.
4. Preview supported edits with `wp_update_content` / `POST /content/update`; show the diff and obtain approval before applying. Core REST writes and legacy MCP updates write immediately without these snapshots.
5. Read back the result. Use the supported snapshot workflow if recovery is needed; not all side effects can be undone.
6. Report the outcome without secrets.
