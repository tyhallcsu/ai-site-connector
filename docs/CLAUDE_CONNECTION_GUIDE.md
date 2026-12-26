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

2. **Authenticated identity check** — confirms your credentials actually work:

   ```bash
   curl -u 'ai-agent:xxxx xxxx xxxx xxxx xxxx xxxx' \
     'https://example.com/wp-json/wp/v2/users/me'
   ```

   You should get an HTTP 200 and a JSON object describing the AI user. For 401, check the credential and header forwarding. For 403, check the account role, route scope and site policies.

3. **Capability introspection** — the recommended next call after auth. Tells you exactly what the credential can do, so you can stop guessing or speculatively probing endpoints.

   ```bash
   curl -u 'ai-agent:xxxx ...' \
     'https://example.com/wp-json/ai-site-connector/v1/me/capabilities'
   ```

   Returns the calling user's `user_id`, `login`, `roles`, an `operator_role_active` flag, a `capabilities` map of curated WP capabilities to booleans, `connector_enabled`, `read_only_mode`, `tool_permissions` (which plugin tool permissions this credential may use right now), `route_scoped` (this Application Password is limited to some routes) and `tools` (per catalog tool: `allowed`, `reason` such as `scope_off` or `wp_cap`, and `dry_run_only`; the same verdict `GET /tools` and MCP `tools/list` give). Use it to branch logic before attempting writes. MCP clients get the same answer from the `wp_whoami` tool.

4. **Site summary**:

   ```bash
   curl -u 'ai-agent:xxxx ...' \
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

**Not supported yet.** ChatGPT connectors and claude.ai custom connectors (the
"add a remote MCP server" option in the web apps) connect from the vendor's cloud,
not from your computer. They authenticate with OAuth or with no authentication.
They have no field for a custom `Authorization: Basic …` header, so the connection
pack cannot be pasted into them. This plugin has no OAuth authorization server
today, and an unauthenticated public MCP endpoint is not an option.

What to use instead:

- **Claude**: Claude Desktop or Claude Code, configured as above. Both run on your
  machine and send the Basic-auth header themselves.
- **ChatGPT / Codex**: call the REST API directly with Basic auth (curl, Python or
  Node.js snippets in the connection pack), or put the plugin behind your own MCP
  gateway that handles OAuth. Custom GPT Actions with Basic API-key auth against
  `/wp-json/ai-site-connector/v1/openapi.json` are untested, and the spec has no
  `operationId` values yet.

OAuth support would make the web connectors work. Until it ships, do not expose
the MCP endpoint without authentication to make a web connector accept it.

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
- `GET /pages` — first 200 pages
- `GET /posts` — recent 50 posts

## What you must not do

- **Do not** use the credentials to log in via `/wp-login.php`. Application Passwords are REST-only.
- **Do not** persist the Application Password to a code file, git repo, public gist, or shared doc.
- **Do not** attempt to escalate privileges by calling endpoints outside your role.
- **Do not** create new users, install plugins, or edit theme files unless the user explicitly asks AND the role has the capability.
- **Do not** disable security plugins, modify `.htaccess`, or write to `wp-config.php` over REST. The plugin does not expose endpoints for those operations and core does not either by default.

## Error reference

| Status                | Meaning                                                    | What to do                                                   |
| --------------------- | ---------------------------------------------------------- | ------------------------------------------------------------ |
| `401 unauthorized`    | Credentials are wrong / missing / Application Password revoked | Stop. Ask the user for a new connection pack.                |
| `403 forbidden`       | Auth OK, but role lacks capability                         | Report to the user. Ask whether to escalate the role or skip the task. |
| `404 not found`       | Endpoint missing — likely WP REST disabled or wrong URL    | Hit `/wp-json/` to confirm REST is reachable.                |
| `429 too many`        | Hosting rate limit                                         | Back off, retry with exponential delay.                      |
| `5xx`                 | Site error                                                 | Stop and surface the error verbatim.                         |
| Cloudflare 1020 / 403 | WAF block                                                  | Ask the user to allowlist your traffic or temporarily put CF into Dev Mode. |

## Recommended workflow

1. Health check.
2. `users/me` check.
3. Discover what you need (`site-info`, `plugins`, `pages`, etc.).
4. Make changes through `wp/v2/*` endpoints.
5. Read back what you wrote to confirm.
6. Report a concise summary to the human user.
