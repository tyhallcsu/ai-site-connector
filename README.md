# AI Site Connector

<p align="center">
  <img src="assets/brand/readme-hero.png" alt="AI Site Connector — an illustrated bridge connecting AI tools to your WordPress site" width="900">
</p>

<p align="center">
  <strong>Connect an AI assistant to self-hosted WordPress.</strong><br>
  Give each tool its own login, inspect its permissions, and revoke access when the work is done.
</p>

<p align="center">
  <a href="https://github.com/tyhallcsu/ai-site-connector/releases/latest"><strong>Download the plugin ZIP</strong></a> ·
  <a href="#your-first-successful-connection">First connection</a> ·
  <a href="#choose-your-connection">Client setup</a> ·
  <a href="#troubleshooting">Troubleshooting</a>
</p>

<p align="center">
  <a href="https://github.com/tyhallcsu/ai-site-connector/actions/workflows/ci.yml"><img alt="CI" src="https://github.com/tyhallcsu/ai-site-connector/actions/workflows/ci.yml/badge.svg"></a>
  <a href="https://github.com/tyhallcsu/ai-site-connector/actions/workflows/release-zip.yml"><img alt="Build release ZIP" src="https://github.com/tyhallcsu/ai-site-connector/actions/workflows/release-zip.yml/badge.svg"></a>
  <a href=".github/workflows/ci.yml"><img alt="PHP syntax matrix" src="https://img.shields.io/badge/PHP-7.4%20%7C%208.0%20%7C%208.1%20%7C%208.2%20%7C%208.3%20%7C%208.4%20%7C%208.5-777BB4?logo=php&logoColor=white"></a>
  <a href="ai-site-connector.php"><img alt="WordPress" src="https://img.shields.io/badge/WordPress-5.6%2B-21759B?logo=wordpress&logoColor=white"></a>
  <a href="LICENSE"><img alt="License: MIT" src="https://img.shields.io/badge/License-MIT-yellow.svg"></a>
</p>

AI Site Connector uses WordPress Application Passwords to connect Claude, Codex, Cursor and scripts over REST or MCP. You can inventory a site, review broken links, export content or prepare a draft. WordPress roles, credential scopes and plugin permissions determine what each client can do. No WordPress.com account, Jetpack or hosted relay is required.

## Start here

**First time?** [Install the release ZIP](#installation), then open **Tools → AI Site Connector → Get Started**. For a first task, ask your client to identify the connected account and report its permissions without changing the site.

> [!IMPORTANT]
> A connection pack contains a working password. Configure authentication privately in the client. Keep the pack and its authorization header out of prompts, screenshots, commits and issue reports.

| I want to… | Start with… |
| --- | --- |
| Connect my site without writing code | [Installation](#installation), then the setup wizard |
| Use Claude Desktop or Cursor | [MCP connection instructions](#mcp--claude-desktop--cursor) |
| Use Codex, Claude Code, or a script | [Connection pack and authentication examples](#how-claude--codex-should-authenticate) |
| Understand what the agent can change | [Access controls](#understand-access-before-enabling-writes) and [role capabilities](#recommended-role--capability-setup) |
| Export content or inspect a site | [Endpoint reference](#rest-endpoints-added-by-this-plugin) and [task cookbook](docs/COOKBOOK.md) |
| Disconnect an agent | [Revoke its Application Password](#how-to-revoke-access) |

**Reference** · [REST routes](#rest-endpoints-added-by-this-plugin) · [MCP and WP-CLI equivalents](docs/FEATURES.md) · [Safe edits](#safe-content-updates) · [Full library](#documentation-library)

### Before you begin

| You need | Why |
| --- | --- |
| A self-hosted WordPress site, **5.6+**, running **PHP 7.4+** | The plugin uses WordPress core Application Passwords. The PHP badge describes the syntax-check matrix, not a live-site compatibility guarantee. |
| Administrator access for setup | Installation, user creation, and credential management happen in WordPress admin. Your AI user can have a narrower role. |
| HTTPS and an accessible REST API | Your AI tool must reach the site and send its authentication header. |
| An AI client or automation tool | This plugin connects the site; it does not include an AI subscription or model. |
| A supported Node.js release for local MCP bridges | Only needed on the computer running that bridge, not for ordinary REST requests. |

**Terminology:** a *connection pack* is a set of connection instructions containing a secret; an *Application Password* is a revocable credential for one WordPress user; *MCP* lets compatible AI clients discover and call tools; *REST* lets scripts make HTTP requests directly.

## What this plugin does

1. Adds a **Tools → AI Site Connector** admin page with status cards, a setup wizard, credential management, and an audit log.
2. Registers a custom **AI Site Operator** role with sensible read/edit capabilities (no plugin/file/theme editing, no `manage_options`).
3. Provides a **wizard** to create a dedicated AI/service user (default username `ai-agent`) — or pick an existing user.
4. Generates **Application Passwords** using WordPress core (`WP_Application_Passwords`), shown at creation. WordPress stores a hash; the plugin temporarily caches the plaintext connection pack for admin display and optional one-time download. See [credential handling](#understand-access-before-enabling-writes).
5. Produces a copy-paste **connection pack** containing site URL, REST base, username, and password, plus curl / Python / JavaScript / Claude Code examples.
6. Exposes a narrow, permission-gated **REST surface** under `/wp-json/ai-site-connector/v1/` — diagnostics, exports, an MCP transport, and opt-in cache purge and media sideload tools, plus administrator-only credential rotation.
7. Maintains an **audit log** of plugin events (user creation, password generation, revocation, health access).
8. Ships **WP-CLI commands** under `wp ai-connector …`.

## When NOT to use this plugin

This plugin is best for **routine, scoped, auditable AI maintenance** — content edits, media uploads, comment moderation, role-bounded automation that you want to be able to revoke with one click. It is intentionally not the right tool for everything.

Use SSH / SFTP / WP-CLI directly when you need:

- **File editing** — theme, plugin, or `wp-config.php` changes. This plugin provides no arbitrary file editor.
- **Recovering a broken site** — a fatal WordPress error may also break REST. Use SSH or your hosting recovery tools when the API is unavailable.
- **Bulk database operations** — `wp db query "UPDATE ..."` will outpace 10,000 REST calls. WP-CLI runs in-process; REST has per-call HTTP overhead.
- **Server-level work** — PHP version, opcache, cron, error logs, host config. This plugin does not expose those server controls.
- **Performance-critical batch jobs** — for the same per-call-overhead reason as above.

Pick the right tool per task. If your AI agent genuinely needs the items above, give it scoped SSH access (with all the trust that implies) and keep this plugin for everything else.

## Why WordPress.com is not required

WordPress core has supported [Application Passwords](https://make.wordpress.org/core/2020/11/05/application-passwords-integration-guide/) since 5.6. They are first-class HTTP Basic Auth credentials that authenticate requests to `wp-json/wp/v2/*` and any third-party REST routes. WordPress.com / Jetpack / OAuth flows are unrelated — this plugin uses only what is already in your self-hosted WordPress install.

## How Application Passwords work

- An Application Password is a 24-character credential tied to a specific WordPress user.
- It can be passed via HTTP Basic Auth: `Authorization: Basic base64(username:application_password)`.
- It inherits the user's permissions — that is why this plugin recommends a dedicated low-privilege user.
- It can be revoked at any time, independently of the user's main login password.

---

![Connect your site — an illustrated cable linking to a website](assets/brand/readme-connect.png)

## Installation

**Recommended: install the packaged ZIP.** Open [the latest release](https://github.com/tyhallcsu/ai-site-connector/releases/latest), expand **Assets**, and download the versioned `ai-site-connector-vX.Y.Z.zip` file. In WordPress, choose **Plugins → Add New → Upload Plugin**, upload that ZIP, then **Install Now → Activate**. Use the packaged plugin ZIP rather than GitHub's automatically generated source archive.

If you prefer to copy the plugin files manually:

1. Copy the `ai-site-connector/` folder into `wp-content/plugins/` on your WordPress site.
2. Activate **AI Site Connector** in the Plugins screen.
3. Open **Tools → AI Site Connector**.
4. Confirm the connectivity checks (HTTPS, REST reachable, Application Passwords available).

After placing the plugin files, activate via WP-CLI:

```bash
wp plugin activate ai-site-connector
```

### Your first successful connection

1. Open **Tools → AI Site Connector** and confirm the connectivity checks.
2. In **Setup Wizard**, create a dedicated **AI Site Operator** user. Keep Administrator access for human setup unless the task specifically requires it.
3. In **Credentials**, generate a connection pack and save it in your password manager.
4. Choose the matching client format below and configure your AI tool. Restart the client if its MCP configuration requires it.
5. Start with an identity check and capability inspection. A public health response only proves reachability; it does **not** prove your credential works.
6. Enable only the plugin tools needed for your task. Review the user's WordPress capabilities before allowing edits.

See [Create an AI user](#create-an-ai-user), [Generate a connection pack](#generate-a-connection-pack), and the [connection guide](docs/CLAUDE_CONNECTION_GUIDE.md) for detailed steps.

<details>
<summary>Preview the five-step Get Started checklist</summary>

![Get Started example with the operator role, user and password set up, and connectivity and the first request outstanding](assets/brand/setup-checklist.png)

Rendered from the [admin test fixture](tests/admin-snapshots/html/onboarding.html) with synthetic data. The example shows why creating a password alone does not confirm a working connection.

</details>

### Verify access before the first edit

| Check | What success looks like |
| --- | --- |
| Reach the plugin | A public `GET /health` under the plugin namespace returns JSON with `plugin: "ai-site-connector"` and `enabled: true`. A public response is anonymous. |
| Identify the user | For REST, request the pack’s `test_endpoint` if allowed by its scope. Confirm the expected account. For MCP, call `wp_whoami`. |
| Check the task | Read `GET /me/capabilities` under the plugin namespace or inspect the `wp_whoami` result. Review `read_only_mode`, `route_scoped` and the tool’s `allowed`, `reason` and `dry_run_only` fields. |

For a REST credential that allows this route, run the following in an interactive terminal. Replace the example address and login. curl prompts for the Application Password. Use the REST base from your pack for subdirectory installs or plain permalinks.

```bash
curl --silent --show-error --fail --user ai-agent \
  'https://example.com/wp-json/ai-site-connector/v1/me/capabilities'
```

**Try this prompt after configuring your client**

> Identify the connected site and account. Check whether this connection can read posts and create drafts. Report any restrictions or unavailable checks. Stop before making changes.

If you see an unexpected user, stop and check the selected pack. For a denied action, check [role and scope](#understand-access-before-enabling-writes) before changing permissions. For a connection failure, start with [troubleshooting](#troubleshooting).

### Choose your connection

| Your tool | Connection path |
| --- | --- |
| Claude Code (CLI) | Run the connection pack's `claude mcp add --transport http …` command. No Node.js needed. [Guide](docs/CLAUDE_CONNECTION_GUIDE.md#claude-code-cli) |
| Claude Desktop, Cursor, or an MCP-compatible editor | Copy the corresponding MCP configuration from the connection pack. The `mcp-remote` bridge needs a compatible Node.js runtime and package access on first use. Windows notes are in the [guide](docs/CLAUDE_CONNECTION_GUIDE.md#claude-desktop-and-cursor-json-config). [MCP setup](#mcp--claude-desktop--cursor) |
| ChatGPT connectors, claude.ai custom connectors | Not supported yet: they need OAuth. [Why, and what to use instead](docs/CLAUDE_CONNECTION_GUIDE.md#chatgpt-and-claudeai-web-connectors) |
| Codex, curl, Python, or JavaScript | Use the site URL, dedicated username, and Application Password with HTTP Basic Auth. [Examples](#how-claude--codex-should-authenticate) |
| n8n, Make.com, or Zapier | Use the connection pack's platform-specific Basic Auth instructions with the platform's HTTP request action. |
| Developers maintaining their own MCP bridge | Use the [Node.js stdio adapter in this repository](examples/mcp-server/README.md). |

## Updating

Once installed, the plugin self-updates from its GitHub releases — no manual re-upload required.

* **Dashboard → Updates** and the **Plugins** screen will show a new version automatically when a release is published at <https://github.com/tyhallcsu/ai-site-connector/releases>.
* **Tools → AI Site Connector → Updates card**: click *Check for updates now* to bypass the 6-hour cache, or *Update now* to install in place.
* **WP-CLI**: `wp plugin update ai-site-connector` works the same way as it does for WP.org plugins.
* **Auto-updates**: enable on the Plugins screen ("Enable auto-updates") to let WordPress install new releases unattended.

Optional `wp-config.php` constants:

```php
// Opt into pre-release tags (e.g. v0.2.0-beta.1). Default: stable only.
define( 'AI_SITE_CONNECTOR_UPDATE_PRERELEASE', true );

// Kill switch — no update hooks fire, no GitHub calls. Useful for managed hosts.
define( 'AI_SITE_CONNECTOR_UPDATE_DISABLE', true );
```

The updater queries `api.github.com` at most every 6 hours (anonymous, no token required) and caches failures for 30 minutes to stay under GitHub's rate limit. Every check, install, and failure is recorded in the plugin's audit log.

* Only the built release ZIP is installed, never GitHub's source-code zipball; a release without the ZIP or its `.sha256` is not offered.
* The downloaded ZIP must match the release's published SHA-256 before WordPress unpacks it, on every update path.
* WordPress is told the new release's own `Requires PHP` / `Requires at least` / `Tested up to` (read from its `readme.txt` at the tag), so incompatible sites are not offered the update.
* Requests to GitHub send only `ai-site-connector/<version>` as the User-Agent, never the site URL.

## Create an AI user

1. Open **Tools → AI Site Connector → Setup Wizard**.
2. Pick a username (default `ai-agent`).
3. Pick a role. Recommended: **AI Site Operator** (least privilege). Choose **Editor** if the agent needs to manage other authors' content. Avoid **Administrator** unless you really need it — the plugin warns you when you do.
4. Submit — the plugin creates the user with a strong random login password (you do not need it; the AI will use an Application Password).

Or via WP-CLI:

```bash
wp ai-connector create-user --username=ai-agent --role=ai_site_operator
```

For a second service user, supply a unique `--email` address. The CLI defaults to `ai-agent@<host>` even when you change the username.

## Generate a connection pack

1. Go to **Tools → AI Site Connector → Credentials**.
2. Pick the AI user.
3. Click **Generate Connection Pack**.
4. Pick the tab for the tool you're wiring up — each one gives you a ready-to-paste snippet:
   * **Claude Desktop (MCP)** — `claude_desktop_config.json` block driving `npx -y mcp-remote` against this site's HTTP MCP endpoint, with the Basic Auth header in `env` (`AUTH_HEADER`). No path placeholder, no `npm install`.
   * **Claude Code (CLI)** — one `claude mcp add --transport http` command; Claude Code talks to the HTTP endpoint directly.
   * **Cursor / VS Code (MCP)** — same shape for `.cursor/mcp.json` (or any IDE that speaks MCP).
   * **n8n / Make.com / Zapier** — plain-text Basic Auth credential instructions for the three most common no-code automation platforms.
   * **curl / Python (requests) / Node.js (fetch)** — quick sanity-check snippets.
   * **connection-pack.json** — the generic structured pack for anything else.
   * **Agent instructions (plain text)** — drop into a system prompt or onboarding doc.
5. Save the password in your password manager. You cannot view it again.

Or via WP-CLI:

```bash
wp ai-connector generate-password --username=ai-agent --format=json
```

`--scopes` takes comma-separated `METHOD:/route` entries, or `preset:mcp_all_tools` for the **MCP (all tools)** preset (the MCP endpoint plus every route its tools call; never `DELETE`, users or settings). An unknown preset is refused and no password is created:

```bash
wp ai-connector generate-password --username=ai-agent --scopes=preset:mcp_all_tools --format=json
```

## Health check / self-test (for CI, Ansible, cron)

```bash
# Quick checks — role caps, audit table, App Passwords available, /v1/health payload shape:
wp ai-connector self-test

# End-to-end: also mints a temporary Application Password for ai-agent,
# uses it against /wp-json/wp/v2/users/me, and revokes it.
wp ai-connector self-test --username=ai-agent

# Machine-readable output, exits non-zero on any failure:
wp ai-connector self-test --username=ai-agent --format=json
```

The self-test never prints the temporary password and revokes it on every exit path (including a fatal error mid-test). Successful runs are recorded in the audit log as `self_test_run`.

## How Claude / Codex should authenticate

Agents send standard HTTP Basic Auth on every REST request. The connection pack tells the agent everything it needs:

```json
{
  "site_name": "Example",
  "site_url": "https://example.com",
  "rest_api_base": "https://example.com/wp-json/",
  "auth_method": "basic_auth_application_password",
  "username": "ai-agent",
  "application_password": "DISPLAY_ONCE_ONLY",
  "test_endpoint": "https://example.com/wp-json/wp/v2/users/me",
  "plugin_health_endpoint": "https://example.com/wp-json/ai-site-connector/v1/health",
  "notes": "Use HTTP Basic Auth with username and application password."
}
```

### curl

```bash
curl -u 'ai-agent:xxxx xxxx xxxx xxxx xxxx xxxx' \
  'https://example.com/wp-json/wp/v2/users/me'
```

### Python

```python
import requests
r = requests.get(
    "https://example.com/wp-json/wp/v2/users/me",
    auth=("ai-agent", "xxxx xxxx xxxx xxxx xxxx xxxx"),
    timeout=15,
)
print(r.status_code, r.json())
```

### JavaScript

```js
const auth = "Basic " + btoa("ai-agent:xxxx xxxx xxxx xxxx xxxx xxxx");
const r = await fetch("https://example.com/wp-json/wp/v2/users/me", {
  headers: { Authorization: auth },
});
console.log(r.status, await r.json());
```

### Claude Code instructions

Configure the client privately, then adapt this brief for your Claude Code session:

```
You can authenticate to this WordPress site using HTTP Basic Auth.
- REST base: https://example.com/wp-json/
- Username: ai-agent
Use the configured credential. Never print the password or Authorization header.
Plugin health endpoint: https://example.com/wp-json/ai-site-connector/v1/health
Do not commit this password to git.
```

### Cookbook

[**docs/COOKBOOK.md**](docs/COOKBOOK.md) has copy-paste curl + Python recipes for the 10 most common AI tasks: capability introspection, list/create/update/publish posts, upload media, set featured image, search, edit pages, moderate comments, and plugin health checks. Each recipe lists the required capability and the common failure modes.

### Bootstrap prompt for AI agents

The [agent bootstrap prompt](examples/agent-bootstrap-prompt.md) gives a configured client the first three checks, a capability map and guidance on handling errors. Fill in only the site URL, REST base and username. Keep the credential in the client.

### MCP — Claude Desktop / Cursor

The simplest path: open **Tools → AI Site Connector → Credentials**, generate an Application Password, then copy the **Claude Desktop (MCP)** or **Cursor / VS Code (MCP)** tab into your tool's MCP config. The snippet uses the community [`mcp-remote`](https://www.npmjs.com/package/mcp-remote) package to proxy the plugin's HTTP MCP endpoint — **paste, restart, done**. No path placeholder, no `npm install`. The Authorization value sits in the server's `env` block so Windows clients do not split it. Use Node.js 22 LTS or later on the client machine: current `mcp-remote` depends on `undici` 7.30+, which needs Node.js 20.18.1 or newer, so it does not run on Node 18. `python3 bin/check-node-runtime.py --network` rechecks this against the npm registry. Windows `npx` notes: [connection guide](docs/CLAUDE_CONNECTION_GUIDE.md#claude-desktop-and-cursor-json-config).

Claude Code users can skip Node entirely with the **Claude Code (CLI)** tab: `claude mcp add --transport http <name> <mcp-url> --header "Authorization: Basic …"`.

For debugging or custom workflows this repository includes a Node.js stdio MCP bridge at [**examples/mcp-server/**](examples/mcp-server/) — the same job as `mcp-remote` but with the source in-tree so you can clone, modify, and run it locally. It has its own dependency range (`engines.node` follows the MCP SDK, currently `>=18`), separate from `mcp-remote`; run it on a supported LTS such as Node.js 22. It is not in the plugin ZIP; clone the repository to use it. See [examples/mcp-server/README.md](examples/mcp-server/README.md).

### Discovery — `/.well-known/ai-site-connector.json`

AI tooling can detect the plugin and its sub-surfaces (MCP transport, OpenAPI spec, tools catalog) by fetching `https://<site>/.well-known/ai-site-connector.json`. The full payload schema and field reference are in [**docs/DISCOVERY.md**](docs/DISCOVERY.md). Disable with `define( 'AI_SITE_CONNECTOR_DISCOVERY_DISABLE', true )` in `wp-config.php`.

MCP `401` responses carry a `WWW-Authenticate` challenge. If your site runs an OAuth server, set `AI_SITE_CONNECTOR_OAUTH_AUTHORIZATION_SERVERS` and the plugin publishes RFC 9728 protected-resource metadata so remote MCP connectors can discover it; see [docs/DISCOVERY.md](docs/DISCOVERY.md#mcp-sign-in-challenge-and-oauth-metadata-rfc-9728). The plugin itself is not an OAuth server.

### WordPress Abilities API and the official MCP adapter (WordPress 6.9+)

On WordPress 6.9 and later every catalog tool in `GET /tools` (`surface` `both` or `rest`) is also registered as a core ability named `ai-site-connector/<tool>` (for example `ai-site-connector/content-inventory`, `ai-site-connector/update-content`) in the `ai-site-connector` category, with `show_in_rest` set, so Abilities API clients can use them. An ability runs the tool's own REST route, so permissions, read-only mode, per-password restrictions and dry-run defaults are identical, and every execution is recorded in the audit log (`ability_executed`, `ability_denied` or `ability_error`; argument names only, never values).

Only **read-only** tools set `mcp.public`, so by default the official WordPress MCP adapter publishes read tools only. The adapter serves its own endpoint, where this plugin's MCP Origin check and MCP tool-call audit rows do not apply. To publish write tools (including dry-run-first and destructive ones such as `trash-content`, `delete-redirect` and `search-replace-content`) to the adapter, opt in per tool or for all:

```php
// Every tool, writes included.
add_filter( 'ai_site_connector_ability_mcp_public', '__return_true' );

// Or one tool.
add_filter( 'ai_site_connector_ability_mcp_public', function ( $public, $tool ) {
	return $public || 'update_content' === $tool['name'];
}, 10, 2 );
```

Upgrading from 0.19.0 or earlier: write tools were published to the adapter by default; after upgrading they are not until you add the filter above. Abilities themselves (REST `/wp-abilities/v1`, `wp_get_ability()->execute()`) are unchanged. Turn it off with `add_filter( 'ai_site_connector_register_abilities', '__return_false' )`; adjust or skip one ability with `ai_site_connector_ability_args`. Older WordPress versions register nothing.

---

## REST endpoints (added by this plugin)

All endpoints under `/wp-json/ai-site-connector/v1/`. Permission-gated tools such as cache purge and media sideload require both the underlying WordPress capability and an enabled permission slug under **Tools → AI Site Connector → Permissions**. Credential rotation instead uses the administrator capability check (`manage_options`); it has no separate tool-permission slug. Core WordPress routes have their own permission checks. There is no file editor, no SQL exec, and no plugin installer; for those, use SSH / WP-CLI.

### Read & introspection

| Endpoint                       | Auth                                       | Returns |
| ------------------------------ | ------------------------------------------ | ------- |
| `GET /health`                  | Public (minimal payload; richer if authenticated) | Plugin version, site URL, REST URL, HTTPS, timestamp. Signed-in callers also see their user and Application Password availability. Stack details require `edit_posts`. Authenticated polls write a `health_accessed_authenticated` audit row at most once per user and credential per hour (filter `ai_site_connector_health_audit_interval`; `0` records every poll). |
| `GET /me/capabilities`         | Any authenticated user                     | Calling user's `user_id`, `login`, `roles`, `capabilities` map, `operator_role_active`, `connector_enabled`, `read_only_mode`, `tool_permissions`. MCP: `wp_whoami`. Never reveals another user's permissions. Extend the cap list via the `ai_site_connector_introspection_caps` filter. |
| `GET /site-info`               | Authenticated, `edit_posts`                | Site name, URL, language, theme, multisite flag |
| `GET /plugins`                 | Authenticated, `manage_options`            | List of installed plugins (read-only) |
| `GET /themes`                  | Authenticated, `manage_options`            | List of installed themes (read-only) |
| `GET /pages`                   | Authenticated, `edit_pages`                | Published pages by title (id/title/slug/status/parent/link). `page`, `per_page` (default 200, max 200), `post_type` (any type you can edit); totals in `X-WP-Total`/`X-WP-TotalPages` |
| `GET /posts`                   | Authenticated, `edit_posts`                | Most recent posts, drafts only when you can edit them. `page`, `per_page` (default 50, max 200), `post_type`; totals in `X-WP-Total`/`X-WP-TotalPages` |
| `GET /resolve-url`             | Authenticated, `edit_posts`; `read_content` permission | Resolve a site URL, path, slug, `?p=`/preview link or post ID to its post (`?url=`). Never fetches the URL. MCP: `wp_resolve_url`. |
| `GET /tools`                   | Any authenticated user                     | Tool catalog: name, method, route, permission slug, `surface` (`both` = REST route and MCP tool, `rest`, or `mcp` for the MCP-only core proxies and read tools, which carry the `core_route` they mirror, and `core_routes` for every core route they read, instead of `route`; they are allowed only when the credential may also call `POST /mcp`), per-tool allow state for the calling user (the same verdict as MCP `tools/list`), last successful MCP request timestamp. |
| `GET /taxonomies`              | Authenticated, `edit_posts` + `read_content` | Public/admin-visible taxonomies, term counts, supported post types and assign permissions; optional `post_type`. |
| `GET /terms`                   | Authenticated, `edit_posts` + `read_content`; private taxonomies also require assign/manage permission | Existing terms in a taxonomy; filter by search, slug, include, parent and hide_empty, with bounded limit/offset paging. |
| `GET /integrations/acf/<id>`   | Authenticated, `edit_post` on the post + `read_content`; only while ACF is active | ACF field values of one post; password fields never returned. MCP `wp_acf_fields`. |
| `GET /integrations/woocommerce/products` | Authenticated, `edit_posts` + `read_content`; only while WooCommerce is active | WooCommerce products by ID with prices, stock, terms and attributes. MCP `wp_woocommerce_products`. |
| `GET /network/sites`           | Any authenticated user + `read_content` | Multisite: sites the caller can reach, with `blog_id`, roles, `rest_api_base` and `mcp_url`. MCP `wp_network_sites`. |
| `GET /network/sites/<id>`      | Any authenticated user + `read_content` | One site by `blog_id` and its endpoints; 404 for sites the caller cannot reach. MCP `wp_network_site`. |
| `GET /resolve-url`             | Authenticated, `edit_posts` + `read_content` | Resolve a URL on this site, a path, a slug, a `?p=`/preview link or a post ID to its post without fetching anything; required `url`. Details under [Diagnostics tool surface](#diagnostics-tool-surface). MCP `wp_resolve_url`. |
| `GET /diagnostics/site-report` | Authenticated, `manage_options`            | Capability report: WP/PHP versions, theme, active plugins, page-builder / SEO / cache plugin detection, REST routes, current-user caps, env limits, cron health, uploads writability. |
| `GET /diagnostics/self-test`   | Authenticated, `manage_options`            | Pass/warn/fail MCP-surface checks (see [Diagnostics tool surface](#diagnostics-tool-surface)). |
| `GET /diagnostics/rest-routes` | Authenticated, `manage_options`            | REST route inventory; optional `?namespace=`. |
| `GET /diagnostics/page-builder`| Authenticated, `manage_options`            | Page builder evidence; optional `?post_ids=` (max 100). |
| `GET /diagnostics/redirects`   | Authenticated, `manage_options`            | Redirect export; `?limit=1..1000&offset=` or `&after_id=0` for keyset paging without total counts. |
| `GET /diagnostics/audit-log`   | Authenticated, `manage_options`            | Plugin audit log, newest first; filters `tool`, `action`, `status`, `actor`, `since`, `until`, `search`; `?limit=1..200&offset=`. |
| `POST /redirects`              | Authenticated, `manage_options`; writes also `manage_redirects` | Create an exact-match redirect in Redirection or Rank Math. Dry run by default. |
| `POST /redirects/delete`       | Authenticated, `manage_options`; writes also `manage_redirects` | Delete one Redirection or Rank Math redirect by id. Dry run by default. |

### Exports (read-only snapshots for repo sync)

| Endpoint                          | Auth                              | Returns |
| --------------------------------- | --------------------------------- | ------- |
| `GET /export/media-manifest`      | Authenticated, `edit_posts`       | Attachment manifest with id/url/filename/title/alt/caption/description/attached_to/mime/size/sha256/modified_gmt. |
| `GET /export/recent-changes`      | Authenticated, `edit_posts`       | Posts + pages newer than `since`, with content hash for diffing. |
| `GET /export/page/<id>`           | Authenticated, `edit_posts`       | Single post/page body with featured-image reference. |
| `GET /export/site-manifest`       | Authenticated, `manage_options`   | Counts + recent + detected plugins in one call. |
| `GET /export/content-inventory`   | Authenticated, `edit_posts`       | Paginated posts/pages/CPT inventory with terms and SEO fields; JSON or CSV. See below. |
| `GET /media/audit`                | Authenticated, `upload_files`     | Media SEO/hygiene audit (alt/title/caption/description, unattached, oversized, suspicious filename, missing file). See below. |
| `GET /media/duplicates`           | Authenticated, `upload_files`     | Duplicate media by filename and SHA-256; never deletes. See below. |
| `GET /content/broken-links`       | Authenticated, `edit_posts`       | Offline broken internal link scan (no HTTP requests). See below. |
| `GET /resolve-url`               | Authenticated, `edit_posts` + `read_content` permission | Resolve a URL, path, slug or post ID on this site to its post (never fetched). See below. |
| `GET /export/bundle`              | Authenticated, `manage_options`   | Deterministic GitHub-ready manifest bundle (8 files + index). See below. |

**Admin downloads:** the Export tab streams JSON through an authenticated, nonce-protected request with private/no-store caching. It does not create files or `.htaccess` directives under uploads, so it works without Apache modules or overrides. After upgrading from older versions, delete any retained JSON snapshots in `wp-content/uploads/ai-site-connector/exports/`; those historical files may contain private content and remain public until removed.

Media manifests default to `include_sha256=false`. Opt in with `include_sha256=true` when digests are needed. Follow `next_offset` until it is `null`; `total` counts matching attachment rows, including those omitted by access checks. Hashing has a 20-second budget: `time_budget_exhausted=true` returns the offset of the first unfinished file, without a partial digest. A single blocked filesystem read cannot be interrupted; a timed-out file starts hashing again on retry.

### Write and credential administration

| Endpoint                              | Auth                                                            | Effect |
| ------------------------------------- | --------------------------------------------------------------- | ------ |
| `POST /content/update`                | Authenticated, `edit_posts`; dry runs need `read_content`, real writes need `write_content` (+ `update_seo` for SEO) | **Dry-run by default.** Safe update of one post's title, excerpt, content, slug, status, featured image, terms, SEO fields; returns a before/after diff and a `snapshot_id`. See [Safe content updates](#safe-content-updates). |
| `POST /content/rollback`              | As above                                                        | Dry-run by default. Rolls back a `snapshot_id`; refuses on conflicts with later edits. |
| `POST /content/trash`                 | Authenticated; trashing needs `write_content` + `destructive_operations` permissions, restoring needs `write_content` | **Dry-run by default.** Move one post to the trash or restore it; never deletes permanently. See [Safe content updates](#safe-content-updates). |
| `POST /content/search-replace`        | Authenticated; dry runs need `read_content`, real runs `write_content` and the dry run's `plan_token` | **Dry run mandatory.** Search and replace in post titles, excerpts and content (max 50 posts per call); each post gets its own snapshot. |
| `GET /content/snapshots/<id>`         | Authenticated, `edit_post` on the post                          | Snapshot summaries (no stored values). |
| `POST /content/batch-update`          | Authenticated, `edit_posts`, `read_content` (every run validates each item as a dry run); real runs need the dry run's `plan_token` + `write_content` (+ `update_seo` for SEO) | **Dry run mandatory.** Up to 50 `update_content` items in one call; all or report. MCP `wp_batch_update_content`. See [Safe content updates](#safe-content-updates). |
| `GET /content/blocks/<id>`            | Authenticated, `edit_post` on the post + `read_content`         | Block outline by path (`2`, `2.0`), with names, text previews and `modified_gmt`. MCP `wp_list_blocks`. |
| `POST /content/block-edit`            | Authenticated, `edit_posts`; dry runs need `read_content`, real writes `write_content` | **Dry-run by default.** Replace, insert or remove one block by path; written through `update_content` with a snapshot. MCP `wp_edit_block`. |
| `POST /cache/purge`                   | Authenticated, `manage_options` + `purge_cache` permission       | Clears runtime object cache (persistent entries are preserved unless `object_global: true` explicitly allows a shared-backend flush), WP Rocket, LiteSpeed, W3TC, Elementor, Cloudflare (when configured), SiteGround, WP Super Cache, Breeze, Nginx Helper, Kinsta and WP Engine page caches. Returns `{success, purged[], skipped[], warnings[]}`. |
| `POST /media/sideload`                | Authenticated, `upload_files` + `upload_media` permission        | Upload from a URL (no multipart). Validates mime via `wp_handle_sideload`, blocks internal/loopback/link-local hosts (v0.9.0+). Sets title/alt/caption/description, optional featured image and Yoast/Rank Math social-image meta. |
| `POST /media/upload`                  | As above                                                        | Upload a file sent inline as base64 (`data`, optional `data:` URI prefix; `filename` with extension) — for images an AI client generated that have no public URL. Decoded with `sodium_base642bin()`; same size limit (`ai_site_connector_sideload_max_bytes`), mime check, metadata and parent-post options as `/media/sideload`. MCP `wp_upload_media_inline`. |
| `POST /media/metadata`                | Authenticated, `upload_files`; real writes need `upload_media` and `edit_post` on each attachment | **Dry-run by default.** Update `alt_text`, `title`, `caption`, `description` of existing attachments: `items: [{attachment_id, ...}]` (up to 100) or one `attachment_id` plus fields. Returns a before/after diff per item; invalid items are reported and skipped. MCP `wp_update_media_metadata` · `wp ai-connector update-media`. |
| `POST /credentials/rotate-password`   | Authenticated, `manage_options` + `edit_user` on the target; refused for Application Password auth and in read-only mode | Mints a new Application Password preserving scopes/IP/expiry, revokes the old one, atomic — rolls back on failure. Refuses an expired password (`password_expired`, 409): generate a new one instead. |

### MCP, discovery, and connection-pack download

| Endpoint                                  | Auth                                              | Returns |
| ----------------------------------------- | ------------------------------------------------- | ------- |
| `POST /mcp`                               | Authenticated; per-tool permission gates apply (incl. `write_content` for `wp_create_post` / `wp_update_post`) | JSON-RPC 2.0 MCP transport (`initialize`, `tools/list`, `tools/call`, `resources/*`, `prompts/list`, `prompts/get`, `completion/complete`, `ping`). Disable with `define( 'AI_SITE_CONNECTOR_MCP_DISABLE', true )`. See [`examples/mcp-server/`](examples/mcp-server/) for the stdio adapter in this repository. |
| `GET /mcp`                                | Authenticated                                     | `405 Method Not Allowed` with `Allow: POST`; the transport offers no SSE stream. |
| `DELETE /mcp`                             | Authenticated                                     | `405 Method Not Allowed` with `Allow: POST`; there are no sessions to end. |
| `GET /openapi.json`                       | Public                                            | OpenAPI 3 spec for every route, generated live from the REST registry: GET arguments are query parameters, POST arguments a JSON `requestBody`; every operation has an `operationId` (the tools-catalog name, e.g. `update_content`), a summary, a 200 schema for catalog tools and shared 400/401/403/404/429/503 responses. 1-hour cache, busted on plugin version change. |
| `GET /connection-pack/<token>`            | Public (shows no secret)                          | HTML landing page with a Download button. Never consumes the token, so chat link previews (Slack, Teams, iMessage) can't use it up. |
| `POST /connection-pack/<token>`           | One-time signed token (the token IS the secret)   | Single-use connection-pack JSON download (5-minute TTL, returns 410 after the first download). |

[REST error codes](docs/ERROR_CODES.md): legacy `code` values stay compatible; `data.canonical_code` provides the stable `ai_site_connector_` vocabulary, also published as OpenAPI `x-error-code-aliases`.

Large site, shared hosting or Cloudflare in front? [docs/HOSTING_LIMITS.md](docs/HOSTING_LIMITS.md) lists every per-call bound, budget, filter and timeout and how to tune them.

A separate public discovery file is served at `/.well-known/ai-site-connector.json` — see [docs/DISCOVERY.md](docs/DISCOVERY.md). The OpenAPI spec is the source of truth for shapes.

### Diagnostics tool surface

Read-only diagnostics, gated by `manage_options` + the `view_diagnostics` tool permission (default-on). Each is available as a REST route, an MCP tool, and a WP-CLI command backed by the same service.

| REST endpoint | MCP tool | WP-CLI | Returns |
| --- | --- | --- | --- |
| `/diagnostics/site-report` | `wp_site_report` | `wp ai-connector site-report` | Broad capability snapshot (WP/PHP, plugins, builders, SEO/cache detection, REST status, caps, ini limits, cron). |
| `/diagnostics/self-test` | `wp_self_test` | `wp ai-connector mcp-self-test` | Pass/warn/fail checks: plugin loaded, REST reachable, MCP route registered, caller capabilities, uploads/export/temp dirs writable, SEO/page-builder detection, audit log, SEO dry-run invariant. `{overall, checks:[…], summary:{pass,warn,fail}}`. Records one audit-log row per REST/MCP call. |
| `/diagnostics/rest-routes` | `wp_rest_routes` | `wp ai-connector routes` | Route inventory: `namespace`, `route`, `methods[]`, `args` (type/required/enum/description), `has_permission_callback`, `public` (open or ungated endpoint). Optional `?namespace=wp/v2`. Never serialises callables or arg defaults. |
| `/diagnostics/page-builder` | `wp_page_builder` | `wp ai-connector page-builder` | Site-level evidence (Elementor, Beaver Builder, Divi, Avada/Fusion, WPBakery, Oxygen, Bricks, block editor) plus per-post evidence for up to 100 `?post_ids=1,2,3`. |
| `/diagnostics/redirects` | `wp_redirects` | `wp ai-connector redirects` | Exports redirects from Rank Math, Redirection, AIOSEO, or Yoast Premium — one row per stored redirect (`id, source, target, status_code, match_type, enabled, plugin, additional_sources[]`). `?limit=1..1000&offset=` preserves total counts. For large tables, start with `after_id=0`, then pass `next_after_id` until null; this avoids COUNT/OFFSET queries and returns `total`/`next_offset` as null. Do not combine `after_id` with a nonzero `offset`. Yoast IDs are positions in its option value, so avoid changing that list during export. An empty plugin table never hides another plugin's data; falls back to `plugin_detected:"none"`. |
| `/redirects` (POST) | `wp_create_redirect` | `wp ai-connector redirect-create` | Create an exact-match redirect in Redirection or Rank Math: `source` (path on this site), `target` (path or http(s) URL), `status_code` 301 (default)/302/307/308, optional `plugin`. **Dry run by default**; `dry_run=false` (CLI `--apply`) needs the `manage_redirects` permission (off by default). Refuses `/`, `wp-admin`, `wp-login.php`, REST paths, protocol-relative targets, loops and sources that already redirect (409). Uses the plugin's own API when loaded. `wp_update_content` returns a `redirect_suggestion` when a published post's slug changes. |
| `/redirects/delete` (POST) | `wp_delete_redirect` | `wp ai-connector redirect-delete` | Delete one Redirection or Rank Math redirect by `id` (from the export). Dry run by default; deleting needs `manage_redirects`. |
| `/diagnostics/audit-log` | `wp_audit_log` | `wp ai-connector audit-log` | The plugin audit log, newest first, so an agent can answer "what did the AI change yesterday?". Filters `tool`, `action`, `status`, `actor` (user id, login or email), `since`/`until` (UTC date, ISO 8601, or `30m`/`24h`/`7d`), `search`; `limit` 1–200 (default 50), `offset`; `total`/`next_offset`. Rows carry `actor_login`, target, message and decoded `meta`, never IPs or user agents. |

Write and export tools on MCP (same route, gates and audit rows as REST): `wp_purge_cache` (`POST /cache/purge`, `purge_cache` permission; WP-CLI `wp ai-connector cache-purge` with optional `--only` or `--skip` layer lists), `wp_upload_media` (`POST /media/sideload`, `upload_media` permission + `upload_files`; WP-CLI `wp ai-connector media-sideload <url>`), `wp_upload_media_inline` (`POST /media/upload`, same gates), `wp_update_media_metadata` (`POST /media/metadata`, dry run by default; writes need `upload_media`), `wp_recent_changes` (`GET /export/recent-changes`, `export_manifest`; WP-CLI `wp ai-connector recent-changes`), `wp_export_page` (`GET /export/page/<id>`, `export_manifest`), `wp_media_manifest` (`GET /export/media-manifest`, `export_manifest`), `wp_site_manifest` (`GET /export/site-manifest`, `export_manifest`, admin only), and `wp_whoami` (`GET /me/capabilities`, any signed-in user).

URL lookup (`read_content` permission, `edit_posts`): `GET /resolve-url?url=…` · MCP `wp_resolve_url` · `wp ai-connector resolve-url <url>` turns a URL on this site, a path such as `/about/team/`, a slug, a `?p=`/preview link or a post ID into `{found, id, post_type, status, slug, title, link, can_edit, rest_route, matched_by}`, plus `edit_link` and (while unpublished) `preview_link` when the caller can edit it. The URL is never fetched; other hosts return `found:false, reason:"external_url"`; posts the caller may not read are reported as not found; a slug shared by several posts adds `ambiguous:true` and `candidates`.

Review links: `wp_create_post`, `wp_update_post` and applied `wp_update_content` results include `edit_link` and, while the post is unpublished, `preview_link`, so an agent can hand a human its draft to review.

Term lookups for content updates (`read_content` permission, `edit_posts`): `GET /taxonomies` · MCP `wp_list_taxonomies` · `wp ai-connector taxonomies` lists public and admin-visible taxonomies with `term_count` and `can_assign`; `GET /terms?taxonomy=category` · MCP `wp_list_terms` · `wp ai-connector terms <taxonomy>` lists or finds terms (`search`, `slug`, `include`, `parent`, `hide_empty`, `limit` 1–500, `offset`) so agents pass existing ids/slugs to `wp_update_content` instead of guessing. Terms of a non-public taxonomy are listed only to users who may assign or manage them.

MCP tool errors (denied, invalid input) are returned as `isError: true` results with `{status, code, message}`.

MCP protocol behaviour of `POST /mcp`:

- **Instructions:** the `initialize` result's `instructions` name the site, say when read-only mode is on or the credential lacks `write_content`, and describe the safe edit flow (read with `wp_get_post`, preview with `wp_update_content`, apply with `dry_run=false`, undo with `wp_rollback_content`).
- **Versions:** `initialize` echoes the client's `protocolVersion` when it is `2025-11-25`, `2025-06-18`, `2025-03-26` or `2024-11-05`, and offers `2025-11-25` otherwise. Later requests may send `MCP-Protocol-Version`; an unsupported value gets HTTP 400.
- **Batches:** a JSON array of up to 20 JSON-RPC messages is accepted when `MCP-Protocol-Version` is `2025-03-26` or `2024-11-05` (or absent). The reply is an array with one response per request (notifications get none; a batch of only notifications gets 202). `initialize` may not be batched. Each message is checked, rate-limited and audited as if sent alone. From `2025-06-18` on, batching is not part of MCP and a batch gets one `-32600` Invalid Request.
- **Notifications** (no `id`, e.g. `notifications/initialized`) and client responses get `202 Accepted` with no body.
- **HTTP methods and Origin:** `GET` (an SSE stream) and `DELETE` (ending a session) get `405 Method Not Allowed` with `Allow: POST`. A request with an `Origin` header other than this site's own gets `403` (`asc_mcp_origin_forbidden`), against DNS rebinding; clients that send no `Origin` (desktop and server clients) are unaffected. Allow a browser-based client with `add_filter( 'ai_site_connector_mcp_allowed_origins', fn() => array( 'https://client.example.com' ) );`.
- **Errors:** unparsable JSON is `-32700`, valid JSON that is not a message object or batch (e.g. `5` or `null`) and a malformed message `-32600`, an unknown method `-32601`, an unknown tool or a missing tool name `-32602`. Arguments are validated against the tool's `inputSchema` before anything runs; invalid ones return an `isError` result with code `asc_invalid_arguments`. An unexpected PHP error or exception inside a tool is `-32603` with only an `error_id`: the exception text never reaches the client or the audit message that webhooks forward, and is kept in that `mcp_tool_failed` audit row's local `meta`. The same holds for every other method (`mcp_resource_failed`, `mcp_prompt_failed`, `mcp_completion_failed`, else `mcp_request_failed`). A tool call reaching a disabled connector is a `-32603` JSON-RPC error (`data.code` `ai_site_connector_disabled`) with HTTP 200, like every other JSON-RPC reply.
- **Availability:** `tools/list` flags every tool for the calling credential in `_meta` (`ai-site-connector/allowed`, `ai-site-connector/reason`, `ai-site-connector/dry_run_only`) and prefixes the description of a tool that will be refused with `UNAVAILABLE to this credential (<reason>)` (or `DRY RUNS ONLY` for update/rollback without `write_content`), using the same route capability and tool-permission checks as `tools/call`. Per-password route scopes and IP allowlists are not reflected. To omit unusable tools instead: `add_filter( 'ai_site_connector_mcp_list_unavailable_tools', '__return_false' );` (`tools/call` still recognises them).
- **Results:** every tool lists a `title`, an `outputSchema` and `annotations` (`readOnlyHint`, `destructiveHint`, `idempotentHint`, `openWorldHint: false`). Results carry `structuredContent` next to the JSON text block; list results are wrapped as `{items}`.
- **Paging:** `wp_list_posts` and `wp_list_pages` take `page` or `offset` and report `total`, `total_pages`, `has_more` and `next_page`/`next_offset` (from `X-WP-Total`) in `structuredContent` and in a second text block. The first text block is still the bare item array.
- **Compact lists and filters:** `compact: true` returns only `id`, `title` (plain string), `status`, `link` and `modified` per item; `fields: ["id","slug",…]` picks top-level fields instead. Filters run server-side: `categories` and `tags` (term ID arrays; post types with those taxonomies only), `author`, `after`/`before` (ISO 8601 publish date; a bare `YYYY-MM-DD` means midnight), `slug`, `orderby` (`date`, `modified`, `title`, `id`, `slug`, `author`, `parent`, `menu_order`, `relevance`) and `order`.
- **Resources:** `initialize` declares `resources`. `resources/list` offers `wp://site/manifest` (admin only) and `wp://media/manifest`; `resources/templates/list` offers `wp://post/{id}`. `resources/read` returns the same JSON as `GET /export/site-manifest`, `/export/media-manifest` and `/export/page/<id>`, with the same `export_manifest` and capability checks; only resources the caller can read are listed. An unknown URI or missing post is error `-32002`. A refused read (HTTP 401/403, e.g. no edit rights, `export_manifest` off or out of route scope) is `-32001`, a rate-limited or unavailable one (429/503) is `-32003` (retry later), any other 4xx is `-32602` and only a server failure is `-32603`; the error `data` always carries the REST `{status, code, message}`.
- **Retries:** `wp_create_post`, `wp_upload_media` and `wp_upload_media_inline` (and `POST /media/sideload` and `POST /media/upload`, as an `idempotency_key` parameter or `Idempotency-Key` header) take an idempotency key of up to 255 printable characters, e.g. a UUID. Repeating a successful call with the same key and arguments within 24 hours returns the object the first call created, re-read with the caller's current permissions (REST adds `Idempotent-Replayed: true`), instead of writing again; only its id, status and type are stored, so a caller who has since lost access gets `403 asc_idempotency_replay_forbidden` and a deleted object `404 asc_idempotency_replay_missing`; the same key with other arguments is refused with `422 asc_idempotency_key_reused`, and a retry while the first call is still running gets `409 asc_idempotency_in_progress`. Keys are scoped to the user and Application Password; failed calls are not stored.
- **Prompts:** `prompts/list` offers `seo_audit` (target, focus_keyword), `fix_broken_links` (post_type) and `safe_content_edit` (target, change); `prompts/get` returns one user message that walks the agent through read, dry run, approval, apply and rollback with the right tools. Unknown prompts and missing required arguments are `-32602`.
- **Completions:** `initialize` declares `completions`. `completion/complete` suggests values for prompt arguments (`target` → post ids, `fix_broken_links` `post_type` → public post types) and for the `id` of `wp://post/{id}`. Digits complete as an id prefix, other text searches post titles, an empty value lists recent posts; at most 100 values with `total` and `hasMore`. Only posts the caller can see are suggested: published ones it can read, any other status only when it can edit the post; prompt targets need `read_content` (the `wp_get_post` tool), `wp://post/{id}` suggests only posts `resources/read` would return (edit rights and `export_manifest`), and a route-scoped Application Password is only offered ids whose route is in scope. `total` is omitted when the candidate scan was cut short. Unknown refs, prompts, templates or arguments are `-32602`.
- **List changes:** `initialize` declares `tools.listChanged: true` and `resources.listChanged: true`. When tool permissions, read-only mode, the kill switch or the caller's capabilities change after a credential ran `tools/list`, or a plugin upgrade changes the tools, or a plugin registers a post status or REST post type, its next request that accepts `text/event-stream` is answered as an SSE stream: `notifications/tools/list_changed`, then the JSON-RPC response. A credential that ran `resources/list` or `resources/templates/list` gets `notifications/resources/list_changed` the same way. This happens once per change; other replies stay plain JSON.
- **Unknown arguments:** `tools/call` refuses an argument the tool's `inputSchema` does not declare (every schema sets `additionalProperties: false`, in the tools catalog itself, so `GET /tools` `input_schema`, `tools/list` and the WordPress abilities show the same schema) with `isError` and `asc_invalid_arguments`, e.g. `excerpt is not a known argument`, instead of ignoring it. Integer arguments accept digit strings (`"302"`), also where the schema lists allowed values.
- **Site structure tools (read-only):** `wp_list_menus` (classic menus, locations, item trees, block-theme Navigation posts; needs `edit_theme_options`), `wp_list_revisions` (which fields each revision changed; pages older revisions with the `cursor` argument, taken from `next_cursor`), `wp_get_blocks` (the `parse_blocks()` tree with `core/block` refs: the nested view of `wp_list_blocks`, with the same paths and row fields, so any path it returns can go straight to `wp_edit_block`), `wp_list_comments` (moderation queue; needs `moderate_comments`), `wp_list_users` (authors; roles and the role filter need `list_users`) and `wp_list_block_parts` (synced patterns, template parts, templates and registered patterns). They need `read_content`, return no email addresses or IPs, and check the password's route scopes against the core route each mirrors (`GET /wp/v2/menus`, `/wp/v2/comments`, `/wp/v2/users`, `/wp/v2/block-patterns/patterns`, the post type routes).
- **Creating posts:** `wp_create_post` accepts `status` `draft` (default), `pending`, `private`, `publish` or `future` (with `date`), plus `excerpt`, `categories`, `tags` and `featured_media`; an unknown status, `future` without a date, or terms on a post type without that taxonomy is refused with `asc_invalid_arguments` before anything is written.
- **Raw content:** `wp_get_post` uses the `edit` context when the caller can edit the post, so `content.raw` keeps block markup and shortcodes for `wp_update_content`. Pass `fields` (e.g. `["id","content"]`) and/or `compact=true` (each `{raw, rendered}` object becomes one string) to cut tokens on long pages. Tool result text blocks are compact JSON; `structuredContent` carries the same payload.
- **Scoped passwords:** each tool call re-enters REST in-process, and the inner request passes the password's route scopes again. A password scoped only to `POST /ai-site-connector/v1/mcp` can open the endpoint but every tool is refused with `rest_forbidden_scope`. For an MCP-only password, tick **MCP (all tools)** under REST scopes on the Credentials tab: it stores the endpoint plus the method and route of every tool and resource (`GET`/`POST` on each REST-enabled post type for the `/wp/v2` proxies, plus `GET` on the `/wp/v2/menus`, `/wp/v2/comments`, `/wp/v2/users` and `/wp/v2/block-patterns/patterns` collections for the site structure tools; never `DELETE`, a single user, `users/me` or settings). Tool permissions, read-only mode and the user's role still apply. Existing passwords keep their stored scopes; nothing is widened.

### Content inventory

`GET /export/content-inventory` · MCP `wp_content_inventory` · `wp ai-connector content-inventory` (gated by the `export_manifest` permission).

- One row per post/page/CPT item: `id, post_type, title, slug, status, author_id, created_gmt, modified_gmt, permalink, excerpt, featured_image{id,url}, parent_id, menu_order, terms{taxonomy:[{id,slug,name}]}, seo{title,description,canonical,noindex}`.
- Filters: `post_type` and `status` (comma-separated; default all admin-visible types except attachments, status `any`), `modified_after` / `modified_before` (UTC, exclusive), `limit` 1–500 (default 100), `offset`, `include_terms`, `include_seo`.
- Ordered by ID; `total` and `next_offset` for paging, or keyset paging with `after_id` (pass the previous page's `next_after_id`): constant cost at any depth and no rows skipped or repeated when content changes between pages. With `after_id`, `total` counts the rows after it. `/media/audit`, `/content/broken-links` and `/export/media-manifest` (and their MCP/CLI twins) accept `after_id` too; `--all` in WP-CLI walks by ID.
- `format=csv` returns `{format:"csv", csv:"…"}` with the same pagination fields; cells starting with `= + - @` are prefixed with `'` to block spreadsheet formula injection.
- Only items the caller can `edit_post` are listed; the rest are counted in `omitted_forbidden`.

### Custom fields, products and multisite networks

- **ACF fields.** `GET /integrations/acf/<id>` · MCP `wp_acf_fields` (`read_content` permission, edit access to the post). Advanced Custom Fields values of one post: `name, label, type, key, value`, ACF-formatted by default (`format=false` for stored values). Password fields and user emails are never returned. Listed only while ACF is active.
- **WooCommerce products.** `GET /integrations/woocommerce/products` · MCP `wp_woocommerce_products` (`read_content`). Products ordered by ID with SKU, prices, stock, categories, tags, attributes, images and variation IDs; filters `search`, `sku`, `category`, `include`, `status` (unpublished statuses need `edit_products`); `limit` 1–100 and `page`. Listed only while WooCommerce is active.
- **Network sites.** `GET /network/sites` · MCP `wp_network_sites` and `GET /network/sites/<blog_id>` · MCP `wp_network_site` (`read_content`). On multisite, the sites the caller can reach (all for super admins, otherwise the sites they belong to) with their `blog_id`, roles, whether the connector is active there, and that site's `rest_api_base` and `mcp_url`. Application Passwords and their scopes are network-wide, so the same credential works on each site's own URL, and that site applies its own permissions. Other blog ids answer 404. On a single site the list holds just this site.

### Media audit and duplicate media

Both gated by `upload_files` + the `export_manifest` permission; both list only media the caller can access (attached media follows its parent post; unattached media needs `upload_files`). Neither modifies or deletes anything.

- **Audit** — `GET /media/audit` · MCP `wp_media_audit` · `wp ai-connector media-audit`. Per attachment: `attachment_id, url, filename, mime_type, file_size, width, height, uploaded_gmt, attached_post_id, has_alt/title/caption/description, storage, issues[]`. Issue codes: `missing_alt` (images only), `missing_title`, `title_is_filename` (also against the pre-`-scaled`/`-N` name), `missing_caption`, `missing_description`, `unattached`, `oversized_dimensions` (default: WordPress big-image threshold, 2560 px — also when scaling is disabled), `oversized_file` (default 1 MB), `suspicious_filename` (camera/screenshot defaults, bare hashes, `image (1)` copies), `missing_file`. `mime=image|all`, `only_issues` (default true), `issue` (only items with that code), `limit` 1–500, `offset`, `summary` counts, `next_offset`.
  - `storage` is `local`, `offloaded` or `missing`. Media stored off the server on purpose — WP Offload Media, Media Cloud, an uploads directory on a stream wrapper (S3 Uploads), or a file URL on another host than the uploads URL (CDN) — is `offloaded` and never flagged `missing_file`; `offloaded` counts them. Hosts that fetch files on demand (e.g. WP Engine LargeFS) can declare it with the `ai_site_connector_media_is_offloaded` filter (`bool $offloaded, int $attachment_id`).
  - **Bulk alt text:** `issue=missing_alt&include_context=true` adds `alt_context` to each item — `image_url` (large size) / `full_url` / `thumbnail_url`, the attachment's title/caption/description, the parent post (`id, post_type, title, permalink`, only when the caller can read it) and up to 300 characters of page text before and after the image. Give those to a vision model, then write the results with `POST /media/metadata` (`wp_update_media_metadata`) — dry run first, then `dry_run: false`.
- **Duplicates** — `GET /media/duplicates` · MCP `wp_media_duplicates` · `wp ai-connector media-duplicates`. Library-wide and resumable: each call stats at most `max_scan` attachments (≤ 20 000 for administrators, ≤ 5 000 for other roles) or hashes within 20 seconds and at most 500 MB (100 MB for other roles), keeps progress server-side under a `scan_id` owned by the caller (expires after a day), and returns `complete: false` with the `scan_id` to continue. Only when `complete: true` are `by_filename` (`exact`, or `suffix_variant` — WordPress `-1`/`-scaled` re-uploads of an existing original) and `by_hash` (SHA-256 of every file whose size collides with another file anywhere in the library) reported, so duplicates are paired across the whole library. Files over `max_file_bytes` (≤ 50 MB) are listed in `skipped_large`; missing/unreadable files in `unreadable`. Files are read only when they resolve inside the uploads directory. Starting a new scan replaces the caller's previous unfinished one; final results are re-checked against current permissions and drop attachments deleted mid-scan (reported as `deleted`). While incomplete, responses report `unhashed_count` rather than the full queue. `time_budget_exhausted` identifies calls stopped by the hash deadline; continue with the same `scan_id`. `after_id` is no longer supported. The WP-CLI command and the export bundle drive the scan to completion (the bundle within 20 calls / 20 s; otherwise it writes a fixed `complete: false` stub with no groups and `scan_incomplete` in the index, so the manifest stays deterministic).

### Broken internal links

`GET /content/broken-links` · MCP `wp_broken_links` · `wp ai-connector broken-links` (gated by `export_manifest`; lists only posts the caller can edit, and callers who cannot edit others' posts only see — and count — their own).

- **Offline by design:** links are resolved against the database (`url_to_postid`, `?p=` IDs, terms, post-type/author/date archives, permalink front, `/page/N`, feeds) and the uploads directory. No HTTP request is ever made, so the scan cannot load the live site or act as an SSRF probe. External links, `mailto:`/`tel:` etc. are counted and ignored.
- Relative hrefs are resolved against the linking post's permalink, as a browser would.
- Row: `source_post_id, source_post_type, url, link_text, status, reason, target_post_id`. Statuses `ok | broken | invalid | skipped`; reasons include `post_missing`, `post_trashed`, `post_not_published`, `not_found`, `term_not_found`, `missing_upload`, `malformed_url`, `system_path`, `extract_failed`.
- `limit` posts per call (1–200, default 50), `offset`, `next_offset`; `max_links` (≤ 5 000) bounds work per call — a single oversized post is checked up to the cap and listed in `partial_posts`. `only_broken` (default true).

### Export bundle and GitHub-ready manifests

`GET /export/bundle` · MCP `wp_export_bundle` · `wp ai-connector export --dir=<path>` (admin; requires both `export_manifest` and `view_diagnostics`).

One call builds eight manifests from the services above — `site-inventory.json`, `media-seo-audit.json`, `duplicate-media.json`, `broken-links.json`, `redirects.json`, `plugin-builder-detection.json`, `rest-routes.json`, `mcp-self-test.json` — plus `manifest-index.json` (per-file `ok`, `truncated`, `items`, `sha256`).

- **Deterministic:** no timestamps or paging cursors inside manifests, keys sorted recursively, lists in stable ID/route order, identical encoding (pretty JSON, trailing newline). Two exports of an unchanged site are byte-identical — also across different admin users and between REST and WP-CLI: `mcp-self-test.json` keeps only checks that do not depend on the caller or PHP process user (name + status). The response envelope carries the only `generated_at`.
- **Coverage is explicit:** each entry in `manifest-index.json` has `complete`, `scope` and `limitations` (e.g. `truncated`, `partial_posts`, `unverifiable_links_skipped`, `hash_budget_exhausted`, `unhashed_files`, `skipped_large_files`, `unreadable_files`, `scan_incomplete`, `context_checks_omitted`). A successful export is not proof of a complete audit — treat any `complete: false` file as partial, and an empty findings list in it as "none found in what was checked". The duplicate scan is library-wide when it completes; an export that cannot finish it within its bounds reports `scan_incomplete` and no groups. The CLI warns for every incomplete file.
- **Commit-safe content:** `site-inventory.json` is **not a full-site inventory**: it lists published content only, with excerpts (and excerpt-derived SEO descriptions) blanked for password-protected posts.
- **Bounded:** `max_items` (1–5 000, default 1 000) caps the rows *scanned* per paginated section (posts, attachments), not just findings; truncation is flagged per file. The duplicate scan uses its own 5 000-attachment window.
- **Isolated:** a failing section is reported in the index (`ok:false`, `error`) and the rest of the bundle is still built.
- **Resumable over REST/MCP:** `time_budget` (seconds, 0–600; REST/MCP default 45, `0` = none) stops starting new sections once spent, so a call ends well inside 60–100 s host and proxy timeouts. The response then has `complete: false` and the unstarted files in `pending`; call again with `sections=<pending joined by commas>` until `complete: true`. At least one section runs per call, and each file is byte-identical to a single-call build. WP-CLI has no budget.
- **No secrets:** no credentials, admin email, server paths or option values; the bundle makes no HTTP requests (the capability report's loopback probe is deliberately not used).
- **No commits from WordPress:** the CLI writes files to a local directory you choose (staged, then moved into place; manifests not produced by the run are removed so the directory always matches `manifest-index.json`; non-zero exit if any section failed). Committing and pushing happen in your own checkout with your own credentials.

```bash
wp ai-connector export --user=admin --dir=./site-manifests && git -C ./site-manifests status
```

### SEO plugin abstraction (`AI_Site_Connector_SEO`)

Used by `/content/update` (the `seo` field), the content inventory and the diagnostics.

| Plugin | Read | Write (guarded) |
| --- | --- | --- |
| Rank Math, Yoast, SEOPress | title, description, canonical, og_title/description/image, twitter_title/description/image, focus_keyword, noindex | every field (noindex through the plugin's own robots encoding) |
| AIOSEO 4 | from the `aioseo_posts` table (legacy `_aioseop_*` meta as fallback) | title, description, canonical, og_title/description, twitter_title/description, focus_keyword — written to the `aioseo_posts` table (row created when missing); images and noindex are reported as `skipped: unsupported_field` |
| none | native title / excerpt / permalink | none |

- `update_seo_meta($post_id, $data, $dry_run = true)` **defaults to dry-run** and returns a before/after diff. A real write requires `$dry_run = false`, the `update_seo` tool permission (default-OFF), and `edit_post` on the target post. `noindex` takes `true`/`false` (or `1`/`0`, `yes`/`no`) and is written in each plugin's own robots format: Rank Math toggles `noindex`/`index` inside its robots array and keeps the other directives, Yoast stores `1`/`2` (explicit index), SEOPress stores `yes` or removes the flag. It is read-only on AIOSEO, whose per-post robots only apply when the post's robots defaults are turned off; invalid URLs and unknown fields are skipped, never written.
- Writing a Twitter field on Rank Math or AIOSEO also turns off "use the Open Graph data for Twitter" for that post (listed as `twitter_use_og` in the diff); otherwise the plugin keeps rendering the OG values.
- Detection can be overridden with the `ai_site_connector_seo_plugin` filter when several SEO plugins are active.

---

![Stay in control — an illustrated shield, key, and permission controls](assets/brand/readme-control.png)

## Safe content updates

`POST /content/update` · MCP `wp_update_content` · WP-CLI `wp ai-connector update-content` — and `POST /content/rollback` · MCP `wp_rollback_content` · WP-CLI `wp ai-connector rollback-content`. The CLI commands are dry runs unless you pass `--apply`, and need `--user=<login>` (e.g. `wp ai-connector update-content 42 --user=editor --title="New" --apply`). To find a snapshot_id later: `GET /content/snapshots/<id>` · MCP `wp_list_content_snapshots` · WP-CLI `wp ai-connector list-snapshots 42 --user=editor`. Interrupted updates and failed rollbacks keep a recovery snapshot that never expires; if they pile up toward the 100-snapshot site limit, Site Health warns at 80%, and an administrator can list and discard them with `wp ai-connector stuck-snapshots --user=admin` (`--discard=<snapshot_id>` or `--discard-all`).

**Effective access preview.** Tools → AI Site Connector → Credentials explains, check by check, whether a credential can run an MCP tool, a REST tool or any REST route, and which check would refuse it. The same check runs on the command line, for example `wp ai-connector access-preview ai-agent --operation=mcp:wp_update_content --post=42 --user=admin`. Add `--uuid=<uuid>` to evaluate one Application Password and `--format=json` for scripts. The command needs an administrator `--user`. It exits 0 when the operation is allowed, 1 when it is denied, and 2 when the result depends on the request. Nothing is sent or written, and no password is shown.

Agents should use `wp_update_content` for edits. The older `wp_update_post` still works but writes immediately with no preview, snapshot or rollback; its tool description and the generated agent instructions say so.

- **Off by default and dry-run by default.** Without `dry_run: false` nothing is written; real writes also need the `write_content` tool permission (default OFF), and SEO fields `update_seo`. Read-only mode and `wp ai-connector disable` block writes.
- **Fields:** `title`, `excerpt`, `content`, `slug`, `status` (`draft`, `pending`, `publish`, `private`, `future`), `date_gmt` (UTC publishing date), `featured_image` (attachment ID, `0` removes), `terms` (`{taxonomy: [term ID (int) or slug (string)]}`, existing terms only, replaces the set), `seo` (fields the active SEO plugin supports), `meta` (`{key: value}`, `null` deletes). Optional `expected_modified_gmt` refuses the update if the post changed since you read it.
- **Scheduling:** `status: future` with `date_gmt` at least 2 minutes ahead schedules the post; a future `date_gmt` on a published post is refused (WordPress would silently unpublish it); publishing a scheduled post without `date_gmt` publishes it now. Rollback restores the schedule, unless its time has passed.
- **Post meta:** only keys registered with `register_post_meta()` / `register_meta()` with `show_in_rest`, `single` and a scalar type (`string`, `integer`, `number`, `boolean`), and only when `edit_post_meta` (the key's `auth_callback`) allows the caller. The `ai_site_connector_writable_meta_keys` filter can narrow the list. Meta is snapshotted and rolled back like the other fields.
- **Slug changes on published posts** return a `redirect_suggestion` (old and new path, status 301) so you can add a redirect before old links break.
- **Validation under the caller's current permissions:** `edit_post`, publish capability (also for scheduling), `assign_terms`, `edit_post_meta`, readable image attachment, unique slug, public REST-enabled post types in a core status. Delete and term creation are not supported; trash and restore have their own tool (below).
- **What you see is what is stored:** the diff shows values after WordPress' own save filters for your account; if saving would silently alter a field you did not change (e.g. markup your role cannot store), the update is refused.
- **Snapshot and verified writes:** a rollback snapshot is stored first; meta, terms and thumbnail are written, then all post columns in one save with status last; every step is read back. On a detected failure the written fields are restored and the response lists `restored` / `restore_failed`. This is not a database transaction — hooks fired by the save (e.g. other plugins' publish actions) cannot be undone.
- **Snapshot retention:** up to 10 completed snapshots per post and 100 snapshots site-wide. Completed snapshots expire after 30 days or may be evicted sooner to admit a new update. Pending and incomplete-recovery snapshots are preserved; if they fill the site quota, new updates return `asc_snapshot_quota` without changing content until capacity is freed. Cleanup runs before real updates and on the daily retention event.
- **Rollback** restores only the fields the update touched and refuses (`reason: conflict`) if any of them — including the slug/date WordPress set on publish — changed afterwards. Interrupted updates can be recovered field by field after 5 minutes.
- Full guarantees, limits and the review record: `docs/development/M7_REVIEW.md` (development branch; not shipped in the ZIP).

**Trash and restore.** `POST /content/trash` · MCP `wp_trash_content` · WP-CLI `wp ai-connector trash-content 42 --user=editor [--restore] [--apply]`. Dry run by default. Trashing needs both the `write_content` and `destructive_operations` permissions (both off by default); restoring needs `write_content` and brings the post back with its previous status and slug. It never deletes permanently: it is refused when the site has the trash disabled (`EMPTY_TRASH_DAYS` 0), and for the front page, posts page and privacy policy page.

**Search and replace.** `POST /content/search-replace` · MCP `wp_search_replace_content` · WP-CLI `wp ai-connector search-replace <search> <replace> --user=admin`. Searches post titles, excerpts and content only (never post meta, options or serialized data), case-sensitive by default, at most 50 posts per call (page with `after_id`). The dry run is mandatory and needs the `read_content` permission: it returns each post's title and diff and a `plan_token`, and a real run (`dry_run: false`, `--apply`) needs that token plus the `write_content` permission. If any matching post changed since the dry run, the real run is refused (`409 asc_plan_changed`). The token is bound to the same user, Application Password and site, and expires an hour after the dry run (`410 asc_plan_expired`; change with the `ai_site_connector_search_replace_plan_ttl` filter). Each post is changed through `update_content`, so it gets its own snapshot and can be rolled back on its own.

**Batch updates.** `POST /content/batch-update` · MCP `wp_batch_update_content`. Up to 50 `update_content` changes in one call, one item per post: `items: [{post_id, changes, expected_modified_gmt?}]`. The dry run is the default and is mandatory: it validates every item and returns each diff (so every batch call needs `read_content`), and a `plan_token` only when every item is valid. A real run (`dry_run: false`) needs that token plus the `write_content` permission (`update_seo` when an item changes SEO fields), and is refused if any post changed since the dry run (`asc_plan_changed`). The token is bound to the same user, Application Password and site, and expires an hour after the dry run (`410 asc_plan_expired`; change with the `ai_site_connector_batch_plan_ttl` filter). All or report: one invalid item blocks the batch (`reason: invalid_items`, each item says why), and if a write fails partway the items already applied in the call are rolled back (`reason: failed_rolled_back`). Each applied post gets its own snapshot.

**Block-level edits.** `GET /content/blocks/<id>` · MCP `wp_list_blocks` lists a post's blocks by path (`2` is the third top-level block, `2.0` its first inner block) with name, a short text preview and `modified_gmt`; it is the canonical reader for block edits, and `wp_get_blocks` returns the same paths nested as a tree. `POST /content/block-edit` · MCP `wp_edit_block` replaces, inserts before/after, or removes one block: `post_id`, `path`, `action` (`replace`, `insert_before`, `insert_after`, `remove`) and `block` (serialized block markup, up to 20 blocks). Optional guards: `expected_block` (the target's block name) and `expected_modified_gmt`. The edited content goes through `update_content`, so it is a dry run by default (a dry run needs `read_content`, as it echoes the target block and the content diff), needs `write_content` to apply and gets a rollback snapshot. Both need edit access to the post; posts without block markup are refused.

**Snapshot lock.** Updates and rollbacks take a site-wide snapshot lock and wait up to 5 seconds for it. On databases without `GET_LOCK` (the SQLite integration used by WordPress Playground) an option row is used as the lock instead.

## Understand access before enabling writes

| Control | What it actually does |
| --- | --- |
| **WordPress user role** | Sets the user's underlying capabilities. The default AI Site Operator can edit its own content; it cannot manage plugins, site options, or other authors' content. |
| **Plugin tool permissions** | Add an allow/deny check to the tools that consult the plugin's permission guard. Non-read tools default to off. |
| **Read-only mode** | Denies non-read tools through that guard. For AI credentials (plugin-minted passwords and AI Site Operator users) it also refuses non-read core REST routes and XML-RPC sign-in while “apply everywhere” is on (default). Other credentials can still write through core routes. |
| **Application Password** | Authenticates as its associated user. Revoke it to stop that credential's access; uninstalling this plugin alone does not revoke it. |
| **Connection pack** | Contains a real secret. The admin flash uses a 60-second transient; the generated download link uses a five-minute site transient, deleted on consumption. Transients may reside in the database or object cache. Do not interpret “shown once” as “never stored in plaintext.” |

Use a dedicated account and confirm its capabilities before requesting changes. Plugin tool toggles do not replace WordPress role design. See the [security model](docs/SECURITY_MODEL.md) and [vulnerability reporting policy](SECURITY.md).

## Security best practices

- **Use HTTPS.** This plugin refuses to mint Application Passwords over plain HTTP unless you explicitly set `define('AI_SITE_CONNECTOR_ALLOW_HTTP', true)` (for local dev only). `WP_DEBUG` does not relax this check.
- **Use the AI Site Operator role**, not Administrator.
- Treat connection packs like passwords: store in 1Password / Bitwarden / Vault, **never** in git.
- Rotate Application Passwords on a schedule. The plugin makes revoke easy.
- Watch the audit log under **Tools → AI Site Connector → Audit Log**.
- If a firewall blocks a request, inspect its event log and adjust only the rule, route, and source needed for the connection. Keep authentication enforced.

## Recommended role / capability setup

The default capabilities of `ai_site_operator` are intentionally conservative. By default the role grants:

- `read`, `edit_posts`, `edit_pages`
- `edit_published_posts`, `edit_published_pages`
- `upload_files`
- `moderate_comments`

By default the role does **not** grant:

- `list_users`, `edit_others_posts`, `edit_others_pages`
- Any `delete_*` capability
- Any plugin / theme / file / user / option management capability

Extend with the filter — for example, to let the AI revise content authored by humans, list users, or publish on its own:

```php
add_filter( 'ai_site_connector_operator_caps', function ( $caps ) {
    $caps['edit_others_posts']   = true;
    $caps['edit_others_pages']   = true;
    $caps['list_users']          = true;   // permits user listing; /site-info requires edit_posts
    $caps['publish_posts']       = true;
    return $caps;
} );
```

Each capability you add expands the agent's authority. Keep the diff minimal.

## Administrator role gate

If you select **Administrator** in the wizard, the plugin requires you to type the phrase

```
I UNDERSTAND THIS GRANTS FULL SITE ACCESS
```

into a confirmation field before it will create the user. The same phrase is enforced server-side, so manipulating the form via DevTools does not bypass it. A refused attempt is recorded in the audit log as `ai_user_admin_refused`.

## Building a release ZIP

Official plugin ZIPs are published from [GitHub Releases](https://github.com/tyhallcsu/ai-site-connector/releases). The repository also ships a `workflow_dispatch` workflow at `.github/workflows/release-zip.yml` for rebuilding a checked release artifact from CI.

To build locally:

```bash
bin/build-release-zip.sh
tests/package-smoke.sh
```

For a WordPress.org submission, `bin/build-release-zip.sh --wporg` builds `build/wporg/ai-site-connector-wporg-vX.Y.Z.zip`: the same package without the GitHub self-updater and the backup/rollback manager (directory guideline 8). `tests/package-smoke.sh` checks both ZIPs.

## How to revoke access

- Open **Tools → AI Site Connector → Credentials**, click **Revoke** on the row.
- Or `wp ai-connector revoke-password --username=ai-agent --uuid=<uuid>`.
- To cut off every AI client at once without touching credentials: `wp ai-connector disable --user=admin`. Every route in this plugin's REST namespace except `/health` — including the MCP endpoint — returns `503` until `wp ai-connector enable --user=admin`. `/health` reports `"enabled": false`, `wp ai-connector status` shows the state, and both changes are audit-logged. AI credentials (passwords minted by this plugin and those of AI Site Operator users) are also refused on core `/wp/v2` routes and XML-RPC while the Permissions tab setting “apply everywhere” is on (default). Other Application Passwords keep working for core routes, so revoke them as well if the goal is to remove access entirely.
- Or open the user's profile in `/wp-admin/users.php` and revoke from the **Application Passwords** section. Both UIs operate on the same WP core data.

## Troubleshooting

**REST API disabled** — A security plugin or host rule may restrict REST access. Check the specific denial and permit authenticated requests to the required routes; ensure the `Authorization` header reaches WordPress.

**HTTPS missing** — Configure SSL on the host (Let's Encrypt, Cloudflare Origin Cert, etc.) before going to production.

**Application Passwords unavailable** — The feature may be turned off via the `wp_is_application_passwords_available` filter. Re-enable it, or check that you are on WP 5.6+.

**Basic Auth blocked** — Some hosts strip the `Authorization` header. On Apache with rewrite support, your host may recommend the following `.htaccess` configuration. nginx needs its own server configuration; `.htaccess` does not apply there:

```
RewriteEngine On
RewriteCond %{HTTP:Authorization} ^(.*)
RewriteRule .* - [E=HTTP_AUTHORIZATION:%1]
```

**401 unauthorized** — Verify the username, that the Application Password is correct, and that the user has not been deleted/disabled.

**403 forbidden** — Check the user role, the endpoint’s required capability, and any applicable plugin permission slug or read-only setting. A firewall may also return 403; inspect the response and logs before changing permissions.

**Cloudflare / WAF blocking** — Use the firewall event log to identify the actual matching rule. Add a narrowly scoped exception only if required; do not disable protection across `/wp-json/*`. Consult your host when authenticated requests do not reach WordPress.

---

## Documentation library

| Resource | What you will find |
| --- | --- |
| [Connection guide](docs/CLAUDE_CONNECTION_GUIDE.md) | Authentication, identity checks, capabilities, and operating boundaries |
| [Task cookbook](docs/COOKBOOK.md) | curl and Python examples for everyday content work |
| [Agent bootstrap prompt](examples/agent-bootstrap-prompt.md) | A first-session brief for a configured client |
| [Feature reference](docs/FEATURES.md) | REST, MCP and WP-CLI parity matrix, tool permissions and tool descriptions, generated from the code |
| [Webhooks](docs/WEBHOOKS.md) | Select audit events and handle deliveries and retries |
| [Discovery](docs/DISCOVERY.md) | Machine-readable site discovery and schema |
| [Security model](docs/SECURITY_MODEL.md) · [Security policy](SECURITY.md) | Trust boundaries and private vulnerability reporting |
| [Changelog](CHANGELOG.md) · [Releases](https://github.com/tyhallcsu/ai-site-connector/releases) | Version history and installable ZIPs |
| [Testing checklist](TESTING_CHECKLIST.md) · [Runtime testing](docs/RUNTIME_TESTING_REQUIRED.md) | Manual verification and live WordPress testing requirements |
| [Release checklist](docs/RELEASE_CHECKLIST.md) | Maintainer packaging, release checks and withdrawing a broken release |
| [Hosting limits](docs/HOSTING_LIMITS.md) | Timeouts, scan budgets and filters for large sites |
| [Error codes](docs/ERROR_CODES.md) | Stable error aliases clients can branch on |
| [Contributing](CONTRIBUTING.md) | Conventions, test layers and local checks |
| [Recovery](docs/RECOVERY.md) | Putting a previous version back over SFTP or WP-CLI when the plugin cannot load |
| [Issues](https://github.com/tyhallcsu/ai-site-connector/issues) | Bugs and feature requests; never include a real connection pack |

## Contributing and test layout

| Path | What it holds |
| --- | --- |
| `includes/` | Plugin classes; behaviour shared by REST, MCP and WP-CLI lives in service classes |
| `tests/phpunit/` | Unit tests with WP_Mock (`composer test`) |
| `tests/integration/`, `tests/multisite/` | Tests against a real WordPress install (run in CI) |
| `tests/*.sh` | Runtime, package, upgrade and security smoke checks |
| `bin/` | Release builds and generators, e.g. `php bin/generate-features-doc.php` |

Read [CONTRIBUTING.md](CONTRIBUTING.md) for which layer to use and the checks to run before a pull request.

## Brand assets

The illustrated README uses `readme-hero.png`, `readme-connect.png`, and `readme-control.png`. These are conceptual artwork, not product screenshots. The plugin uses a matching mint-and-cyan connection icon across admin and updater surfaces. [Artwork provenance](docs/README_ARTWORK.md).

- `assets/ai-site-connector-mark-128.png` — compact icon/mark at 128px; **shipped at runtime** (the Tools → AI Site Connector admin page header). `assets/brand/` holds the sources and is not shipped in the plugin ZIP.
- `assets/brand/ai-site-connector-mark.svg` — compact icon/mark source.
- `assets/brand/ai-site-connector-logo.svg` — horizontal logo with wordmark; for README, repo, social previews.
- `assets/brand/ai-site-connector-readme-banner.svg` — README banner with the tagline "Secure REST API access for AI coding agents".
- `assets/brand/ai-site-connector-logo-256.png` / `-logo-512.png` / `-banner.png` — optional PNG exports for surfaces that don't render SVG (excluded from the plugin install ZIP to keep the distribution lean).

The icon is original generated raster artwork, embedded in self-contained SVG assets and exported as PNGs. The assets contain no copied third-party logos or stock imagery. Released under the same [MIT License](LICENSE) as the rest of the plugin — fork, modify, ship.

See [docs/BRAND_ASSETS.md](docs/BRAND_ASSETS.md) for file notes and PNG export commands.

---

## Removal / rollback

Standard WordPress plugin removal:

```bash
wp plugin deactivate ai-site-connector
wp plugin delete ai-site-connector
```

By default deletion **preserves** the audit log table, the AI Site Operator role, the dedicated AI user, and any Application Passwords. That's intentional — content the AI created may still be authored by that user, and credentials should be managed independently of plugin lifecycle.

If you want a clean wipe of the data this plugin owns when it is deleted, opt in via either:

1. **Tools → AI Site Connector → Audit → Plugin removal** — tick "On uninstall, drop the audit log table…" and save.
2. **wp-config.php constant** — useful for managed installs where you don't want admins clicking through:
   ```php
   define( 'AI_SITE_CONNECTOR_WIPE_ON_UNINSTALL', true );
   ```
   The constant LOCKS the option ON; the admin checkbox becomes read-only.

   On multisite, each site's checkbox authorizes wiping only that site's data. The configuration constant authorizes wiping every site in the installation. Sites without either opt-in keep their data.

When opted in, `wp plugin delete ai-site-connector` will:

- DROP the `{prefix}ai_site_connector_log` table.
- Remove the `ai_site_operator` role.
- Delete the `ai_site_connector_db_version`, `ai_site_connector_log_retention_days`, and `ai_site_connector_wipe_on_uninstall` options.
- Unschedule the daily prune cron.

- Remove the pre-update plugin backups in `wp-content/upgrade-backups/ai-site-connector`.

It will **NOT** delete:

- The dedicated AI user — they may own posts, media, or comments. Remove with `wp user delete ai-agent --reassign=1` if you want them gone.
- Application Passwords — managed by WordPress core. Revoke individually with `wp user application-password delete <user> <uuid>` or by deleting the user.

If an update breaks the site and the plugin's own **Rollback** button is unavailable (fatal error, recovery mode), see [docs/RECOVERY.md](docs/RECOVERY.md) for restoring a backup over SFTP or reinstalling a previous release with WP-CLI.

---

## License

MIT © 2026 sharmanhall — see [LICENSE](LICENSE).

This plugin ships with no warranty. Audit before use on production sites.
