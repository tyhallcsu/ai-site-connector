=== AI Site Connector ===
Contributors: sharmanhall
Tags: ai, mcp, rest-api, application-passwords, automation
Requires at least: 5.6
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.62.0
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
= 0.62.0 =
* Security: AI clients, OAuth Bearer AI clients and restricted Application Passwords can no longer delete another user through /wp/v2/users, directly or in /batch/v1, with the connector or the must-use site guard.
* Fixed: the audit Retention card says when pruning is disabled by a filter and disables Prune now, and saving a retention a filter overrides warns. Media audit exports count offloaded files on every page. Full list in CHANGELOG.md.

= 0.61.0 =
* Security: restricted Application Passwords (expiring, scoped, IP- or site-pinned) can no longer install, activate, deactivate or delete plugins through /wp/v2/plugins, and the redirect tools refuse /login, /admin and /dashboard as sources.
* Fixed: the audit digest subject date uses the site timezone, and the omitted-events notice is singular for one event. Full list in CHANGELOG.md.

= 0.60.0 =
* Fixed: the audit digest email shows each event's summary, so refused AI credential requests and permission changes no longer arrive with an empty description, shows times in the site timezone and names it, and can be fully translated.
* Fixed: WP-CLI create-user without --email on localhost or a long host name now names the default address and the --email option when it is refused. Full list in CHANGELOG.md.

= 0.59.0 =
* Fixed: broken-link scans read an href that follows a quoted attribute holding a greater-than sign, and skip anchors inside HTML comments. WP-CLI create-user gives each login its own default email (ai-agent+LOGIN@host) instead of failing on a second login.
* Fixed: desktop MCP setup names Node.js 22 LTS, Get Started asks for a signed-in check, and the Updates card says why an admin cannot update plugins. Full list in CHANGELOG.md.

= 0.58.0 =
* Security: AI clients and restricted Application Passwords can no longer open user registration, change image sizes or set an option outside the settings allowlist through XML-RPC wp.setOptions, with the connector or the must-use site guard (v8).
* Fixed: the Audit Log Action filter is a list of recorded action names instead of a text box that needed the exact name, and a Since date later than Until is flagged on both date fields. Full list in CHANGELOG.md.

Older releases: see [CHANGELOG.md](https://github.com/tyhallcsu/ai-site-connector/blob/main/CHANGELOG.md).

== Upgrade Notice ==
= 0.62.0 =
AI clients and restricted Application Passwords can no longer delete other users through /wp/v2/users. The audit Retention card says when a filter disables pruning or pins retention. Block outlines cut at the depth limit are flagged truncated. No routes, tools or settings change. See CHANGELOG.md.
= 0.61.0 =
Restricted Application Passwords (expiring, scoped, IP- or site-pinned) can no longer change plugins. Redirect tools refuse /login, /login.php, /wp-login, /admin and /dashboard as sources. The digest subject date uses the site timezone. No routes, tools or settings change. See CHANGELOG.md.
= 0.60.0 =
Audit digest emails now show times in the site timezone, named in the header, instead of unlabelled UTC, and show each event's summary. WP-CLI create-user names --email when its default address is refused. No routes, tools or settings change. See CHANGELOG.md.
= 0.59.0 =
WP-CLI create-user now defaults each login other than ai-agent to ai-agent+LOGIN@host; pass --email to choose. Link scans read hrefs past a quoted greater-than sign and skip HTML comments. Desktop MCP setup needs Node.js 22 LTS or later. No routes, tools or settings change. See CHANGELOG.md.
= 0.58.0 =
AI clients and restricted Application Passwords can no longer open user registration, change image sizes or set unlisted options through XML-RPC wp.setOptions. The Audit Log Action filter is now a list. No routes, tools or settings change. See CHANGELOG.md.
