=== AI Site Connector ===
Contributors: sharmanhall
Tags: ai, mcp, rest-api, application-passwords, automation
Requires at least: 5.6
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.75.0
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
= 0.75.0 =
* Security: AI clients and restricted Application Passwords can no longer write options or install plugins and themes through WooCommerce's own REST routes; redirect sources are checked after percent-decoding.
* Changed: impossible dates such as 2026-02-31 get an error in the MCP post tools and the audit log; wp_create_post refuses unknown term IDs and unusable featured images.
* Fixed: the scheduled audit digest no longer skips events when WP-Cron runs late, and a failed digest is logged; term totals with hide_empty are right; searches keep special characters. Full list in CHANGELOG.md.

= 0.74.0 =
* Security: AI clients no longer see reviewer emails or avatar hashes in WooCommerce product reviews, and cannot filter or search reviews by email.
* Changed: recent changes, content inventory and generate-password --expires need a full date (YYYY-MM-DD) and refuse a bare year or relative values such as +30 days; the MCP post tools refuse dates such as 2030 or tomorrow.
* Fixed: Update now and Rollback cannot run at the same time, and a failed release lookup is reported; a rollback clears OPcache; searching for a user keeps the Generate form. Full list in CHANGELOG.md.

= 0.73.0 =
* Security: a REST route sent with a trailing line break now counts against the stricter rate limits like the route itself.
* Changed: a malformed taxonomy post_type filter gets an error instead of a wider list; wp_list_block_parts search matches synced patterns by title or slug, not content.
* Fixed: Update now keeps a working update whose activation printed output; an automatic rollback that leaves the plugin inactive is reported as failed; the expiry reminder email explains how to keep access. Full list in CHANGELOG.md.

= 0.72.0 =
* Changed: a filter holding only commas or spaces gets an error in search and replace and the export bundle instead of selecting everything; WP-CLI audit-log refuses a --limit outside 1-200.
* Fixed: generating or rotating a second password no longer hides the first one before it was shown; a rollback that leaves the plugin inactive says so; listing top-level terms of a flat taxonomy such as tags respects limit and offset.
* Fixed: WP-CLI CSV exports of the audit log and terms warn when more rows remain. Full list in CHANGELOG.md.

= 0.71.0 =
* Security: AI clients can no longer store custom CSS (global styles, single blocks, block widgets); CSS an admin stored is kept. Media sideload and webhook URLs whose host or port could be read differently when connecting are refused: write international domains in their xn-- form.
* Changed: invalid post type, status, ID, slug and role list filters get an error instead of a wider list; WP-CLI refuses empty limit flags and numbers that are not whole.
* Fixed: submitting Rotate twice no longer hides the new password; the audit log filters by actor 0. Full list in CHANGELOG.md.

Older releases: see [CHANGELOG.md](https://github.com/tyhallcsu/ai-site-connector/blob/main/CHANGELOG.md).

== Upgrade Notice ==
= 0.75.0 =
AI clients and restricted passwords can no longer write options or install plugins or themes through WooCommerce routes. Impossible dates, unknown term IDs and redirect sources with encoded slashes get an error. No routes, tools or settings are added or removed. See CHANGELOG.md.
= 0.74.0 =
Dates need a full YYYY-MM-DD: a bare year or a relative value such as +30 days gets an error. AI clients no longer see or filter by reviewer emails in WooCommerce reviews. Enter in the Generate form searches users. No routes, tools or settings are added or removed. See CHANGELOG.md.
= 0.73.0 =
A taxonomy post_type filter that is not one valid key gets a 400. wp_list_block_parts search matches synced patterns by title or slug, not content. Rotating a password keeps its expiry: generate a new one to extend access. No routes, tools or settings are added or removed. See CHANGELOG.md.
= 0.72.0 =
Filters holding only commas or spaces get a 400 in search and replace and the export bundle. WP-CLI audit-log refuses a --limit outside 1-200. Listing tags with parent=0 returns one page, not every term. No routes, tools or settings are added or removed. See CHANGELOG.md.
= 0.71.0 =
AI clients can no longer add custom CSS. A webhook saved with a Unicode domain stops until saved again in its xn-- form. Invalid list filters get a 400, and WP-CLI refuses empty limit flags and numeric flags that are not whole numbers. See CHANGELOG.md.
