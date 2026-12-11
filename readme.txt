=== AI Site Connector ===
Contributors: sharmanhall
Tags: ai, mcp, rest-api, application-passwords, automation
Requires at least: 5.6
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.18.0
License: MIT
License URI: https://opensource.org/licenses/MIT

Connect Claude, Codex and other AI agents to a self-hosted WordPress site over REST and MCP, with scoped Application Passwords and an audit log.

== Description ==
AI Site Connector lets an AI agent (Claude, Codex, Cursor, n8n or your own scripts) work on a self-hosted WordPress site through WordPress core Application Passwords. WordPress.com and Jetpack are not required.

Everything lives under Tools → AI Site Connector.

**Credentials you control**

* Create a dedicated AI user with the least-privilege "AI Site Operator" role.
* Generate, rotate and revoke Application Passwords. Each one can have REST route scopes, an IP allowlist and an expiry date.
* Copy a connection pack with ready-made setups for Claude Desktop, Cursor, VS Code, n8n, curl, Python and Node.js.
* Effective access preview: shows whether a credential can run a given tool or route, and which check would refuse it.

**Tools for agents (REST, MCP and WP-CLI)**

Most tools are available three ways: as a REST route under /wp-json/ai-site-connector/v1/, as a tool on the built-in MCP endpoint, and as a `wp ai-connector` command.

* Read-only diagnostics: site capability report, self-test, REST route inventory, page builder detection and redirect export.
* Content inventory (JSON or CSV), media SEO audit, duplicate media detection, and an offline broken internal link scanner.
* A deterministic export bundle of manifests for keeping a site snapshot in git.
* SEO fields: read from Rank Math, Yoast, SEOPress and AIOSEO; updated (with permission) in Rank Math, Yoast and SEOPress.

**Changes, off by default**

Every tool that can change the site is off until an administrator turns it on.

* Safe content updates: dry run by default. Real writes need the write_content permission. Each update is checked, snapshotted first and can be rolled back.
* Media sideload, cache purge (WordPress object cache, WP Rocket, LiteSpeed, W3 Total Cache, Elementor and Cloudflare), and SEO field updates are each behind their own permission.
* Read-only mode, and a site-wide switch (`wp ai-connector disable`) that turns off all AI access through this plugin.

**Audit and monitoring**

* Audit log of credential, tool and update events, with filters and CSV export.
* Optional daily or weekly email digest, and an optional webhook to Slack, Discord, Datadog or any JSON endpoint.
* Per-credential usage counts and a Connection Test tab.

The plugin cannot edit theme, plugin or wp-config.php files, and the AI Site Operator role cannot manage plugins or site options.

== Installation ==
1. Upload the plugin ZIP under Plugins → Add New → Upload Plugin, or copy the folder to /wp-content/plugins/.
2. Activate "AI Site Connector".
3. Go to Tools → AI Site Connector and follow the Get Started steps: create the AI user, generate an Application Password and copy the connection pack into your AI tool.
4. Use HTTPS. Application Passwords are refused over plain HTTP unless you allow it for local development.

== Frequently Asked Questions ==
= Does this work without Jetpack or WordPress.com? =
Yes. It uses WordPress core Application Passwords (WordPress 5.6 and later).

= What can the AI agent change? =
Only what the agent's WordPress user can do, and only through tools you have turned on. Tools that change the site are off by default. Content updates are a dry run unless the request asks for a real write and the write_content permission is on. The plugin never edits theme, plugin or configuration files.

= Which AI tools work with it? =
Any MCP client (Claude Desktop, Claude Code, Cursor, VS Code) through the built-in MCP endpoint, and anything that can make HTTP requests (Codex, n8n, Make, Zapier, curl, Python, Node.js) through the REST API. The connection pack contains setup snippets for each.

= Where is the password stored? =
WordPress stores only a hash. The plugin keeps metadata (name, scopes, IP allowlist, expiry, usage counts). The plaintext connection pack is held briefly so the administrator can copy it once, and an optional one-time download link expires after five minutes.

= How do I stop the agent? =
Revoke its Application Password on the Credentials tab, turn on read-only mode, or run `wp ai-connector disable` to switch off all AI access through this plugin. Deactivating the plugin does not revoke Application Passwords.

= Can I extend the AI Site Operator role? =
Yes. Use the `ai_site_connector_operator_caps` filter.

= Does the plugin contact outside services? =
Only the ones listed under External services below, and only in the situations described there.

== External services ==
The plugin works without any outside service. It contacts the services below only in the cases described.

**GitHub (plugin updates)**

The release ZIP published on GitHub includes a self-updater; the WordPress.org build does not. The updater asks GitHub for the latest release once a day, when an administrator opens the plugin page or clicks "Check for updates", and when WordPress checks for plugin updates. Results are cached for 6 hours.

* api.github.com: the latest release of this plugin.
* raw.githubusercontent.com: the new release's readme.txt, for its PHP and WordPress requirements. The plugin icon and banner in the update details are also loaded from here, by the administrator's browser.
* github.com: the release ZIP and its SHA-256 checksum, downloaded only when an administrator installs the update.

Each request sends only the plugin name and version as its User-Agent; the site URL is not sent. GitHub also sees your server's IP address. Turn the updater off with `define( 'AI_SITE_CONNECTOR_UPDATE_DISABLE', true );` in wp-config.php.
GitHub terms: https://docs.github.com/en/site-policy/github-terms/github-terms-of-service
GitHub privacy statement: https://docs.github.com/en/site-policy/privacy-policies/github-general-privacy-statement

**Cloudflare (optional cache purge)**

Used only when an administrator has saved a Cloudflare API token and zone ID, and the cache purge tool (off by default) is run. The plugin sends a "purge everything" request for that zone to api.cloudflare.com, authenticated with the token.
Cloudflare terms: https://www.cloudflare.com/website-terms/
Cloudflare privacy policy: https://www.cloudflare.com/privacypolicy/

**Audit-log webhook (optional)**

Used only when an administrator enters a webhook URL. For each selected audit event the plugin sends the site URL and name, the plugin version, and the event's action, tool, status, acting user ID, message and summary to that URL. It is common to point it at one of these services:

* Slack: terms https://slack.com/terms-of-service, privacy https://slack.com/trust/privacy/privacy-policy
* Discord: terms https://discord.com/terms, privacy https://discord.com/privacy
* Datadog: terms https://www.datadoghq.com/legal/terms/, privacy https://www.datadoghq.com/legal/privacy/

**Media sideload (optional)**

When an authorised agent uses the media sideload tool (off by default), the plugin downloads the image URL the agent supplies. Internal, loopback and cloud-metadata addresses are refused.

The plugin also sends HTTP requests to your own site (the REST reachability check and the Connection Test sign-in check). Nothing in those requests goes to a third party.

== Screenshots ==

1. Overview: HTTPS, REST API and Application Password status for the site.
2. Credentials: create, scope and revoke Application Passwords for AI users.
3. Permissions: turn tool permissions on or off and switch on read-only mode.
4. Audit Log: filter and export what AI clients did.
5. Connection Test: check the connection and see which tools are allowed.

== Changelog ==
= 0.18.0 =
* Security: wp_create_post, wp_update_post and the "MCP (all tools)" preset write only public content types; templates, global styles, navigation, fonts, reusable blocks and attachments are refused.
* Security: the audit-log read tool returns only allow-listed meta, and batch update, search-replace, media audit, sideload and inventory export count against the expensive rate limit.
* New: a Credentials tab action and wp ai-connector refresh-mcp-preset update passwords saved with an older "MCP (all tools)" preset; hand-edited passwords are never widened.
* Changed: MCP tools/list, wp_whoami and GET /tools apply Application Password route scopes and report the same allowed, reason and dry_run_only verdicts.
* Changed: the diagnostic report redaction filter covers REST, MCP, WP-CLI and the admin preview; the Connection prompt names the AI user; every asc_ error code has a canonical alias.
* Changed: tested up to WordPress 7.2; smaller release ZIP. Full list in CHANGELOG.md.

= 0.17.0 =
* New: MCP read tools for menus, revisions, blocks, comments, users, patterns and templates, ACF fields, WooCommerce products and multisite sites; MCP prompts; batch content updates and single-block edits with dry run and rollback.
* New: WP-CLI cache-purge, media-sideload, recent-changes, site-report and stuck-snapshots commands; optional content-change webhook events; noindex writes for Rank Math, Yoast and SEOPress.
* Security: webhooks add a timestamped, nonced V2 signature; per-form admin nonces (webhook forms excepted); raw client IPs are no longer stored in the audit log by default; stronger outbound URL guard and IP allowlist matching.
* Changed: agent cache purges are limited to one per 30 seconds (429 with Retry-After); export bundles stop starting new sections after 45 seconds and list the rest as pending.
* Changed: admin page works under a strict CSP, notices can be dismissed, and form and fieldset accessibility is improved.
* Fixed: updater rate-limit handling, cron and uninstall cleanup, and audit digest totals and sender. Full list in CHANGELOG.md.

= 0.16.1 =
* New: an "MCP (all tools)" REST scope preset on the Credentials tab, so a password limited to MCP use can call every MCP tool and resource.
* Security: existing Application Passwords are not widened, and an unknown preset is refused instead of saving an unrestricted password. The 0.16.0 changelog wrongly said scoped MCP-only passwords already worked; this release is the fix.
* Developer: build and CI dependency updates.

= 0.16.0 =
* Security: the disable switch and read-only mode now also stop AI credentials on WordPress core REST routes and XML-RPC; per-credential rate limits return 429; the URL guard refuses fetches it cannot pin to the checked IP.
* Security: connection packs and the admin notice that carries a new password are stored encrypted, not as plaintext in the database.
* Security: the Export tab no longer writes guessable files to the public uploads folder; Slack and Discord alerts escape audit text.
* New: MCP read tools get compact lists, filters, wp_resolve_url, draft preview links and MCP resources; content writes gain scheduling, trash and restore, post meta and site-wide search-replace; media metadata, inline base64 upload and a bulk alt-text workflow; SEO and redirect writes; wp_audit_log; WordPress Site Health tests; Abilities API support.
* New: updater rollout controls (version pin, soak window, withdrawn releases), a post-update health check that rolls back automatically, and optional Ed25519 release signing.
* Fixed: MCP errors keep field detail; webhook secrets and queued alerts are no longer mangled or dropped; the media audit no longer flags offloaded media as missing; Export to disk writes the whole media library; multisite network activation sets up every site.
* Changed: Update URI header added, admin tabs grouped, times use the site timezone. Full list in CHANGELOG.md.

= 0.15.0 =
* Security: the updater installs only the release ZIP and only when it matches the release's published .sha256 checksum. Update checks no longer send the site URL to GitHub.
* Security: media sideload re-checks every redirect and pins the approved IP (SSRF, DNS rebinding); the audit webhook no longer follows redirects and its secret is write-only.
* Security: Read content, route scopes, expiry and IP allowlists are enforced on more paths, including XML-RPC. Managing another user's Application Passwords needs edit_user.
* Security: one-time connection-pack links need a button click (POST), so chat link previews cannot use them up.
* New: MCP tools wp_whoami, wp_purge_cache, wp_upload_media, wp_recent_changes, wp_site_report, wp_list_taxonomies and wp_list_terms; keyset paging; a Claude Code (CLI) connection-pack tab; translation support.
* Fixed: MCP protocol compliance (notifications, protocolVersion negotiation, argument validation, error codes); API Explorer path parameters; expiry in the site timezone.
* Changed: more cache plugins and hosts supported, faster page loads, and batched audit webhook delivery. Full list in CHANGELOG.md.

Older releases: see [CHANGELOG.md](https://github.com/tyhallcsu/ai-site-connector/blob/main/CHANGELOG.md).

== Upgrade Notice ==
= 0.18.0 =
MCP write tools and the "MCP (all tools)" preset no longer write templates, global styles, navigation, fonts, reusable blocks or attachments. Use the new Credentials tab action (or wp ai-connector refresh-mcp-preset) to update older preset passwords.
= 0.17.0 =
Raw client IPs are no longer logged by default, and agent cache purges are limited to one per 30 seconds. To use the new MCP tools, create a new "MCP (all tools)" password.
= 0.16.1 =
Adds the "MCP (all tools)" scope preset. Existing passwords are not changed: if an MCP-only password is refused on tool calls, generate a new one with this preset.
= 0.16.0 =
The disable switch and read-only mode now also apply to AI credentials on WordPress core REST routes and XML-RPC (a Permissions tab setting, on by default). The Export tab downloads directly instead of writing files to uploads.
= 0.15.0 =
Security release. The updater now requires a published .sha256 checksum for each release ZIP and refuses an update without one. Read content now blocks the read routes when off, and one-time connection-pack links download on POST only.
