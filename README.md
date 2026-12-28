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

AI Site Connector connects authorized AI assistants and automation to **self-hosted WordPress** through REST and MCP. It adds a setup wizard, a dedicated AI user role, revocable connection packs, scoped tool access, content previews and recovery, diagnostics, exports and audit history.

For site owners, agencies and developers: inspect a site, prepare content changes and let each client work within the permissions you choose. No WordPress.com account, Jetpack or hosted relay is required. You supply the WordPress site and AI client; the plugin does not include an AI model or subscription.

**Requirements:** WordPress **5.6+**, PHP **7.4+**, HTTPS, an accessible REST API, and administrator access for setup. Node.js is needed only for local Node-based MCP bridges. The PHP badge describes the syntax-check matrix; see CI for runtime coverage.

## Start here

[Install](#installation) → [Connect a client](#choose-your-connection) → [Verify access](#verify-access-before-the-first-edit) → [Try a task](#practical-examples).

| Your goal | Where to go |
| --- | --- |
| Set up the first connection | [Quickstart](#your-first-successful-connection) |
| Understand what the agent can change | [Access controls](#understand-access-before-enabling-writes) |
| Find a route, MCP tool or CLI command | [Generated feature matrix](docs/FEATURES.md) |
| Diagnose a failed request | [Troubleshooting](#troubleshooting) |
| Disconnect or recover | [Revoke access](#how-to-revoke-access) · [Recovery](docs/RECOVERY.md) |
| Explore advanced configuration | [Operator and API reference](docs/OPERATOR_REFERENCE.md) |

## Test a connection on staging

1. Start with a staging site and read-only access. Use [discovery](docs/DISCOVERY.md) to check which tools the site actually exposes.
2. Ask the client to read one known public page. Compare the returned title and URL with WordPress. If it fails, use the [error catalogue](docs/ERROR_CODES.md) before expanding access.
3. [Revoke the test connection](#how-to-revoke-access) and repeat the same authenticated request. Confirm the old credentials no longer work. A public URL may still load normally.

For a support report, include the plugin version, client and error code. Keep connection packs, authorization headers and private content out of the report.

## What this plugin does

WordPress already provides a REST API and Application Password authentication. This plugin adds onboarding, credential restrictions, a permission-aware MCP surface and maintenance services around those foundations. Application Passwords authenticate as a WordPress user; the user's capabilities still matter.

| Outcome | Available operations |
| --- | --- |
| Understand the site | Identity and effective access, site information, diagnostics, available tools |
| Review content | Posts/pages, block outlines, revisions, taxonomies, internal-link scans |
| Prepare supported changes | Content and block edits, batch updates, search/replace, metadata previews |
| Inspect media and SEO | Media inventory, missing metadata, duplicate detection, supported SEO fields |
| Export for review or repository sync | Content inventory, page exports, media manifests, deterministic bundles |
| Operate and recover | Scoped credentials, audit history, selected webhooks, content snapshots, plugin-update backups |

Some operations require administrator capabilities. ACF and WooCommerce readers appear only when those plugins are active. SEO and redirect support depends on the installed integration; see the [operator reference](docs/OPERATOR_REFERENCE.md#seo-plugin-abstraction-ai_site_connector_seo) and [feature matrix](docs/FEATURES.md). Detection of a page builder does not mean every builder field can be edited.

**Read, preview and write are different.** Safe content updates default to a dry run; batch updates and search/replace require a preview plan before applying. Media uploads, cache purge, post creation and legacy post updates write immediately. Preview support and rollback are specific to each operation. Standard WordPress REST writes do not acquire the plugin's content snapshots.

## Installation

![Connect your site — conceptual connection artwork](assets/brand/readme-connect.png)

Open [the latest release](https://github.com/tyhallcsu/ai-site-connector/releases/latest), expand **Assets**, and download **`ai-site-connector-vX.Y.Z.zip`**. The published v0.57.0 release, for example, includes `ai-site-connector-v0.57.0.zip` and its `.sha256` checksum.

In WordPress, choose **Plugins → Add New → Upload Plugin**, upload the packaged ZIP, then **Install Now → Activate**. Open **Tools → AI Site Connector**. Success means the admin page loads and you can inspect connectivity and setup status.

Use the regular packaged ZIP for GitHub distribution. The alternate `ai-site-connector-wporg-vX.Y.Z.zip` omits the GitHub updater and plugin backup/rollback manager for WordPress.org submission. GitHub's automatic **Source code** archives are not the recommended install package. For copying files manually or building a ZIP, see the [operator reference](docs/OPERATOR_REFERENCE.md#building-a-release-zip).

### Your first successful connection

1. Open **Tools → AI Site Connector → Get Started**. Review HTTPS, REST reachability and Application Password availability. Resolve failed checks before configuring the client.
2. Use **Setup Wizard** to create a dedicated **AI Site Operator**, or select an appropriate existing user in Credentials. Use a unique email address you monitor. The default operator can edit its own content but cannot edit other authors' posts or publish by default.
3. Open **Credentials** and generate a connection pack for that user. Choose the tool permissions and REST scopes needed for the task; optional credential expiry and IP/site restrictions further limit access. Non-read tool permissions start off.
4. Save the secret privately and configure the client using its matching format below. Success means the client loads the connection and can reach the site; simply generating a password does not establish this.
5. Run an authenticated identity and access check, then one harmless authorized read. Confirm the expected site and account. Use **Connection Test** for transport troubleshooting and **Credentials → Effective access preview** to explain a proposed operation.
6. Before a later edit, inspect its permissions, preview where supported and obtain the human's approval to apply. Keep the credential's **Revoke** action available.

> [!IMPORTANT]
> A connection pack contains a working password, including any encoded Authorization header. Keep it out of prompts, screenshots, shared documents, commits and issue reports. Configure authentication privately in the client. Store downloaded packs like passwords.

The connection pack is displayed during creation; WordPress stores a password hash. The plugin temporarily caches encrypted packs for display and optional one-time download. See [credential handling](#understand-access-before-enabling-writes). Detailed [user creation](docs/OPERATOR_REFERENCE.md#create-an-ai-user) and [pack generation](docs/OPERATOR_REFERENCE.md#generate-a-connection-pack) instructions include CLI alternatives.

<details>
<summary>Preview the Get Started checklist</summary>

![Get Started checklist with synthetic setup and connection status](assets/brand/setup-checklist.png)

Rendered from the [admin test fixture](tests/admin-snapshots/html/onboarding.html) with synthetic data and locally approximated WordPress styling. This is not a live customer site.

</details>

### Choose your connection

| Client or workflow | Setup and prerequisites |
| --- | --- |
| Claude Code | Use the pack's HTTP MCP command; no Node bridge required. [CLI instructions](docs/CLAUDE_CONNECTION_GUIDE.md#claude-code-cli) |
| Claude Desktop | Use the generated JSON configuration with `mcp-remote`. Requires Node.js 22 LTS or later (current `mcp-remote` needs Node.js 20.18.1+ and does not run on Node 18) and package access on first use. [Desktop setup](docs/CLAUDE_CONNECTION_GUIDE.md#claude-desktop-and-cursor-json-config) |
| Cursor or compatible MCP editor | The pack supplies a Cursor / VS Code configuration; use the client's MCP settings. The documented bridge requires Node.js. Protocol compatibility alone is not a tested integration guarantee. [Configuration](docs/CLAUDE_CONNECTION_GUIDE.md#claude-desktop-and-cursor-json-config) |
| Codex | Use REST with privately configured Basic Auth, or evaluate the client's MCP configuration against this server. No dedicated native Codex connector is bundled. [Connection guide](docs/CLAUDE_CONNECTION_GUIDE.md) |
| curl, Python, JavaScript / Node.js | Send HTTPS Basic Auth. Python examples use `requests`; Node examples use `fetch`. [Authentication examples](docs/OPERATOR_REFERENCE.md#how-claude--codex-should-authenticate) |
| n8n, Make, Zapier | Configure Basic Auth in the platform's HTTP request action using the pack's instructions. These are generic HTTP recipes, not native marketplace integrations. |
| Custom local MCP bridge | Clone the repository and follow the [bundled stdio adapter guide](examples/mcp-server/README.md). Requires Node.js and npm dependencies (its own range, separate from `mcp-remote`; use a supported LTS such as Node.js 22); it is not in the plugin ZIP. |
| Remote web connectors | The plugin does not provide an OAuth authorization server. Basic-auth connection packs are not interchangeable with OAuth setup. See [web connector limitations](docs/CLAUDE_CONNECTION_GUIDE.md#chatgpt-and-claudeai-web-connectors). |

Client interfaces change. The repository documents these configuration paths; it does not establish live compatibility with every client release. The connection guide links current vendor instructions and distinguishes optional external OAuth infrastructure.

### Verify access before the first edit

| Check | What it establishes |
| --- | --- |
| Public `GET /health` | Reachability and connector state. Look for `plugin: "ai-site-connector"` and `enabled: true`; it does not test a credential. |
| Authenticated REST identity | The pack's `test_endpoint` identifies the user, **if that route is in scope**. |
| `GET /me/capabilities` or MCP `wp_whoami` | Identity plus effective access: `route_scoped`, `read_only_mode`, and each tool's `allowed`, `reason`, `dry_run_only`. |
| Admin live sign-in check | Creates a temporary password, tests HTTP sign-in and revokes it. It tests transport for the selected user, not your existing credential's restrictions. |
| Effective access preview | Explains current policy for a user/credential and operation without running it. Conditional or unknown results still need a real request. |
| Successful authorized read | Confirms the configured client can perform that particular operation. It does not authorize future writes. |

Plugin routes below use `/wp-json/ai-site-connector/v1/`. Use the exact REST base from the pack for subdirectory installs or plain permalinks. For a REST credential allowed to inspect capabilities, run this interactively; curl prompts for the Application Password:

```bash
curl --silent --show-error --fail --user ai-agent \
  'https://example.com/wp-json/ai-site-connector/v1/me/capabilities'
```

The **MCP (all tools)** route preset intentionally excludes core `users/me`; use `wp_whoami` for MCP identity. A password scoped only to `POST /mcp` can enter the endpoint but cannot call tools whose underlying routes are excluded. Do not broaden a credential just to make an unrelated check pass.

## Practical examples

After configuring authentication, start with this read-only prompt:

> Identify the connected site and account. Check what this credential may do. Find the page I name, report its ID and title, and stop before making changes. Report unavailable checks or denied operations.

For a supported content edit, ask the client to read the post, use **`wp_update_content` with `dry_run: true`**, and show the resulting diff. The tool accepts `post_id` and `changes`; the target must be editable by the caller. Read previews require `read_content`; applying requires `write_content`, plus `update_seo` when changing SEO fields. Use the returned/current modification time as the concurrency guard when applying an approved change.

Use `wp_list_content_snapshots` for available recovery summaries and `wp_rollback_content` to preview a specific snapshot's recovery before applying it. Snapshots have quotas and retention limits, and rollback can refuse conflicts with later edits. Hooks and external side effects cannot be undone.

For an agency inventory, `wp_content_inventory` or `wp ai-connector content-inventory --user=ai-agent --format=json` returns paginated content metadata under the `export_manifest` permission. Replace `ai-agent` with the authorized WordPress login. Follow the response's paging fields; large-site budgets are documented in [Hosting limits](docs/HOSTING_LIMITS.md). See the [cookbook](docs/COOKBOOK.md), [safe update reference](docs/OPERATOR_REFERENCE.md#safe-content-updates) and [tool schemas](docs/FEATURES.md) before composing a write request.

## Understand access before enabling writes

![Stay in control — conceptual key and access-control artwork](assets/brand/readme-control.png)

Access combines the WordPress user's capabilities, the credential's restrictions and plugin policy. Passing one gate does not bypass the others.

- **Role:** AI Site Operator grants read, own-content editing, media-upload capability and comment moderation; it excludes publishing, other-author edits, deletion and site administration by default. Tool toggles can narrow this further.
- **Credential restrictions:** REST method/route scopes, expiry, IP allowlists and multisite restrictions apply where configured. Expiry is optional; revocation is immediate for that credential. Existing passwords keep their stored scopes when new tools appear.
- **Tool permissions and read-only mode:** non-read permissions default off. Read-only blocks writes through the plugin guard. The default “apply everywhere” setting also restricts recognized AI credentials on core REST and XML-RPC; other credentials can retain core access.
- **Effective access preview:** select the actual credential and operation under Credentials. It reports policy denials without sending a request or exposing a password. Custom runtime rules can still deny a request.
- **Audit:** review plugin activity in the Audit Log; it is not a comprehensive record of every WordPress action. See [webhooks](docs/WEBHOOKS.md) for selected event delivery.
- **Secret handling:** admin display uses a 60-second flash transient; the optional one-time download uses a five-minute site transient deleted on consumption. Both cache the pack in encrypted form and may reside in a database or object cache. Treat the displayed pack, downloaded file and download URL as secrets; expiry is not a secure-erasure guarantee for backups.

Read the [security model](docs/SECURITY_MODEL.md) for exact boundaries and [SECURITY.md](SECURITY.md) for private vulnerability reporting. Grant only capabilities justified by the task; a denied request is a reason to inspect access, not automatically assign Administrator.

## How to revoke access

In **Tools → AI Site Connector → Credentials**, click **Revoke** for the password, or revoke it from the WordPress user's profile. Each client should have a separate credential so one can be disconnected independently.

For a temporary connector-wide stop, an operator can run `wp ai-connector disable --user=admin`; `enable` reverses it. Plugin routes except public health return 503. With “apply everywhere” on, recognized AI credentials are also blocked on core routes/XML-RPC. Other WordPress credentials remain independent: revoke those too if complete access removal is intended.

Deactivation or uninstall **does not revoke Application Passwords**. Deletion preserves the dedicated user, role and audit table by default. Optional uninstall cleanup removes plugin-owned data, not users or their credentials. See [removal and rollback](docs/OPERATOR_REFERENCE.md#removal--rollback).

## Troubleshooting

| Symptom | First diagnostic and next step |
| --- | --- |
| Health fails or returns HTML | Check the exact pack URL, HTTPS, REST availability and host/WAF response. A maintenance page is not a successful JSON connection. |
| Application Passwords unavailable | Check HTTPS and whether WordPress, a host or a security plugin disables them for the selected user. |
| 401 | Check the username, revocation/expiry and whether the host forwards `Authorization`. Use the live sign-in test to distinguish transport trouble. |
| 403 or missing tools | Inspect credential scopes, role, tool permissions, read-only mode and Effective access preview. Read the returned reason. |
| MCP loads but tools fail | Check underlying route scopes, not just `POST /mcp`; verify the chosen client configuration and restart if required. |
| `npx` not found / bridge fails | Use Node.js 22 LTS or later (`mcp-remote` does not run on Node 18) and check the desktop client's executable path. See the guide's Windows notes; `python3 bin/check-node-runtime.py --network` rechecks the requirement against the npm registry. |
| 429 / large scan timeout | Honor retry guidance, reduce batch size and follow paging fields; see [Hosting limits](docs/HOSTING_LIMITS.md). |
| Update fails or WordPress cannot load | Preserve the error and use the [recovery guide](docs/RECOVERY.md) to restore a backup or previous release. |

For host forwarding configuration, response codes and safe firewall diagnostics, use the [full troubleshooting reference](docs/OPERATOR_REFERENCE.md#troubleshooting) and [error codes](docs/ERROR_CODES.md). Make firewall exceptions specific to the required rule, source and route; keep authentication enforced. Report bugs without credentials or customer exports.

## When NOT to use this plugin

Use hosting tools, SSH/SFTP or direct WP-CLI for server configuration, arbitrary database work, theme/plugin file editing, or recovery when WordPress cannot serve requests. This plugin deliberately provides no arbitrary file editor, SQL executor or plugin installer. It is intended for authorized, scoped WordPress maintenance.

## Updating

The regular GitHub build checks for releases and verifies the packaged ZIP against its published SHA-256 before unpacking. WordPress can offer updates through Dashboard/Plugins; the admin Updates card can check immediately. Review [update configuration and limits](docs/OPERATOR_REFERENCE.md#updating) before enabling unattended updates. Plugin-update backups and content snapshots solve different recovery problems; neither is a full-site backup.

## REST endpoints (added by this plugin)

<details>
<summary>Compact route index — expand for HTTP methods and paths</summary>

All paths below follow `/wp-json/ai-site-connector/v1/`. Access requirements, arguments and effects are in the [operator reference](docs/OPERATOR_REFERENCE.md#rest-endpoints-added-by-this-plugin), [feature matrix](docs/FEATURES.md) and live `GET /openapi.json`. The ACF and WooCommerce routes register only while their respective integrations are active. This index retains the repository’s tested route-documentation contract. `GET` and `DELETE /mcp` return 405.

| Operation | Reference |
| --- | --- |
| `GET /health` | [Details](docs/FEATURES.md) |
| `GET /me/capabilities` | [Details](docs/FEATURES.md) |
| `GET /site-info` | [Details](docs/FEATURES.md) |
| `GET /plugins` | [Details](docs/FEATURES.md) |
| `GET /themes` | [Details](docs/FEATURES.md) |
| `GET /diagnostics/site-report` | [Details](docs/FEATURES.md) |
| `POST /cache/purge` | [Details](docs/FEATURES.md) |
| `POST /media/sideload` | [Details](docs/FEATURES.md) |
| `POST /media/upload` | [Details](docs/FEATURES.md) |
| `POST /media/metadata` | [Details](docs/FEATURES.md) |
| `GET /export/media-manifest` | [Details](docs/FEATURES.md) |
| `GET /export/recent-changes` | [Details](docs/FEATURES.md) |
| `GET /export/page/<id>` | [Details](docs/FEATURES.md) |
| `GET /export/site-manifest` | [Details](docs/FEATURES.md) |
| `GET /export/content-inventory` | [Details](docs/FEATURES.md) |
| `GET /media/audit` | [Details](docs/FEATURES.md) |
| `GET /media/duplicates` | [Details](docs/FEATURES.md) |
| `GET /content/broken-links` | [Details](docs/FEATURES.md) |
| `GET /export/bundle` | [Details](docs/FEATURES.md) |
| `GET /taxonomies` | [Details](docs/FEATURES.md) |
| `GET /terms` | [Details](docs/FEATURES.md) |
| `GET /resolve-url` | [Details](docs/FEATURES.md) |
| `POST /content/update` | [Details](docs/FEATURES.md) |
| `GET /content/snapshots/<id>` | [Details](docs/FEATURES.md) |
| `POST /content/rollback` | [Details](docs/FEATURES.md) |
| `POST /content/trash` | [Details](docs/FEATURES.md) |
| `POST /content/search-replace` | [Details](docs/FEATURES.md) |
| `GET /diagnostics/self-test` | [Details](docs/FEATURES.md) |
| `GET /diagnostics/rest-routes` | [Details](docs/FEATURES.md) |
| `GET /diagnostics/page-builder` | [Details](docs/FEATURES.md) |
| `GET /diagnostics/redirects` | [Details](docs/FEATURES.md) |
| `POST /redirects` | [Details](docs/FEATURES.md) |
| `POST /redirects/delete` | [Details](docs/FEATURES.md) |
| `GET /diagnostics/audit-log` | [Details](docs/FEATURES.md) |
| `POST /content/batch-update` | [Details](docs/FEATURES.md) |
| `GET /content/blocks/<id>` | [Details](docs/FEATURES.md) |
| `POST /content/block-edit` | [Details](docs/FEATURES.md) |
| `GET /integrations/acf/<id>` | [Details](docs/FEATURES.md) |
| `GET /integrations/woocommerce/products` | [Details](docs/FEATURES.md) |
| `GET /network/sites` | [Details](docs/FEATURES.md) |
| `GET /network/sites/<id>` | [Details](docs/FEATURES.md) |
| `POST /mcp` | [Details](docs/FEATURES.md) |
| `GET /mcp` | [Details](docs/FEATURES.md) |
| `DELETE /mcp` | [Details](docs/FEATURES.md) |
| `GET /openapi.json` | [Details](docs/FEATURES.md) |
| `GET /tools` | [Details](docs/FEATURES.md) |
| `GET /posts` | [Details](docs/FEATURES.md) |
| `GET /pages` | [Details](docs/FEATURES.md) |
| `POST /credentials/rotate-password` | [Details](docs/FEATURES.md) |
| `GET /connection-pack/<token>` | [Details](docs/FEATURES.md) |
| `POST /connection-pack/<token>` | [Details](docs/FEATURES.md) |

</details>

## Documentation library

| Audience / task | Reference |
| --- | --- |
| Connect and operate | [Connection guide](docs/CLAUDE_CONNECTION_GUIDE.md) · [Operator/API reference](docs/OPERATOR_REFERENCE.md) · [Cookbook](docs/COOKBOOK.md) |
| AI clients and automation | [Agent bootstrap](examples/agent-bootstrap-prompt.md) · [Stdio bridge](examples/mcp-server/README.md) · [Discovery](docs/DISCOVERY.md) · [Webhooks](docs/WEBHOOKS.md) |
| Routes, tools and limits | [Generated feature matrix](docs/FEATURES.md) · [Hosting limits](docs/HOSTING_LIMITS.md) · [Error codes](docs/ERROR_CODES.md) |
| Access and recovery | [Security model](docs/SECURITY_MODEL.md) · [Security policy](SECURITY.md) · [Recovery](docs/RECOVERY.md) |
| Contributors and maintainers | [Contributing](CONTRIBUTING.md) · [Testing checklist](TESTING_CHECKLIST.md) · [Runtime testing](docs/RUNTIME_TESTING_REQUIRED.md) · [Release checklist](docs/RELEASE_CHECKLIST.md) |
| Project history and support | [Changelog](CHANGELOG.md) · [Releases](https://github.com/tyhallcsu/ai-site-connector/releases) · [Issues](https://github.com/tyhallcsu/ai-site-connector/issues) |

## Contributing and test layout

Start with [CONTRIBUTING.md](CONTRIBUTING.md). Install the locked development dependencies with `composer install --no-interaction`; run documentation checks with `composer test -- --filter DocsTest`. Shared services live in `includes/`; WordPress-free tests in `tests/phpunit/`; real WordPress and multisite tests in `tests/integration/` and `tests/multisite/`. CI also exercises admin snapshots, packaging, runtime authentication and compatibility.

`docs/FEATURES.md` is generated from source: check it with `php bin/generate-features-doc.php --check`, rather than editing it manually. See the contributor guide for full local checks and disposable WordPress requirements. Keep implementation changes and regression coverage together in separate feature PRs.

## Brand assets

The hero, connection and control banners are original conceptual illustrations, not interface screenshots or security guarantees. See [artwork provenance](docs/README_ARTWORK.md) and [brand assets](docs/BRAND_ASSETS.md). Existing runtime branding is unchanged.

## License

MIT © 2026 sharmanhall — see [LICENSE](LICENSE). Provided without warranty.
