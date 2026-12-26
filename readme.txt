=== AI Site Connector ===
Contributors: sharmanhall
Tags: ai, mcp, rest-api, application-passwords, automation
Requires at least: 5.6
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.53.0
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
= 0.53.0 =
* Changed: batch content update items (REST, MCP, WP-CLI) refuse unknown fields such as a mistyped expected_modified_gmt instead of silently dropping them. Connection Test names the plugin or the plain HTTP cause that is really blocking Application Passwords.
* Fixed: AI edits of classic posts holding many different inline scripts no longer slow down quadratically. A per-user App Passwords refusal marks the Credentials User field. Full list in CHANGELOG.md.

= 0.52.0 =
* Fixed: an AI title-only or alt-text-only media edit no longer strips a human admin's iframes and scripts from the attachment's unchanged caption and description; the keep-unchanged-fields rule now covers attachments too. Full list in CHANGELOG.md.

= 0.51.0 =
* Security: on network sites without the connector, the must-use site guard removes unfiltered_html and unfiltered_upload from AI credentials, super admins included, so kses filters what they save; fields they leave unchanged keep their markup.
* Fixed: AI edits of classic posts with a large inline script no longer time out. The Application Passwords notice names the blocking plugin and the real plain HTTP fix. Full list in CHANGELOG.md.

= 0.50.0 =
* Security: AI clients lose unfiltered_html and unfiltered_upload, even on an Administrator, so kses filters scripts and event handlers they save; markup they leave unchanged is kept. The must-use site guard refuses AI plugin management where the connector is not running.
* Fixed: WP-CLI create-user refuses a too-long email or display name. Get Started names the plain HTTP fix. Full list in CHANGELOG.md.

= 0.49.0 =
* Fixed: wp_list_users and WP-CLI list-users break display name ties by user ID, so offset pages never repeat or skip users who share a name.
* Fixed: the Setup Wizard Email and Display name fields stop at 100 and 250 characters; a too-long value is refused on its own field. The Permissions tab shows translated category names; notice headings no longer skip levels. Full list in CHANGELOG.md.

Older releases: see [CHANGELOG.md](https://github.com/tyhallcsu/ai-site-connector/blob/main/CHANGELOG.md).

== Upgrade Notice ==
= 0.53.0 =
Batch content update items with an unknown field, such as a mistyped expected_modified_gmt, are now refused instead of the field being dropped silently. Connection Test names the real Application Passwords blocker. See CHANGELOG.md.
= 0.52.0 =
AI title-only or alt-text media edits no longer strip a human admin's iframes and scripts from the unchanged caption and description of an attachment. No routes, tools or settings change. See CHANGELOG.md.
= 0.51.0 =
On network sites without the connector, the site guard also takes unfiltered_html from AI credentials. AI edits of classic posts with large scripts no longer time out. The App Passwords notice names the real blocker and the real plain HTTP fix. See CHANGELOG.md.
= 0.50.0 =
AI clients lose unfiltered_html, even on an Administrator, so kses strips scripts and event handlers they save; unchanged markup is kept. Filter ai_site_connector_allow_ai_unfiltered_html restores it. WP-CLI create-user refuses too-long emails. See CHANGELOG.md.
= 0.49.0 =
The Setup Wizard Email and Display name fields stop at 100 and 250 characters, and a too-long value is refused on its field. The Permissions tab shows translated category names. wp_list_users pages stay stable when users share a name. See CHANGELOG.md.
= 0.48.0 =
The Setup Wizard Username field now has a 60-character limit, as in core, and a too-long username refusal is shown on the field with the limit in its help text. No routes, tools, settings or permissions change. See CHANGELOG.md.
= 0.47.0 =
AI clients can no longer install plugins or activate, deactivate or delete any plugin through core /wp/v2/plugins (403); the ai_site_connector_allow_ai_plugin_management filter opts other plugins back in. Manage plugins from wp-admin or WP-CLI. See CHANGELOG.md.
= 0.46.0 =
AI clients can no longer deactivate, update or delete AI Site Connector through core /wp/v2/plugins (403). WP-CLI list-users and list-revisions show user names, slugs and author URLs again; the 0.45.0 hiding is for AI clients only. See CHANGELOG.md.
= 0.45.0 =
AI clients no longer get the slug, link or login-equal name of users with no published posts (users routes, XML-RPC, wp_list_users, revisions, templates, audit log); slug lookups match public authors only. WP-CLI update-media needs upload_files. See CHANGELOG.md.
= 0.44.0 =
WP-CLI read and diagnostic commands now obey the Permissions toggles and kill switch; routes, page-builder, redirects, audit-log and mcp-self-test must run as an administrator (--user=admin). AI clients get no other user's avatar or Gravatar hash. See CHANGELOG.md.
= 0.43.0 =
AI clients of the audit-log tool (wp_audit_log) may filter actor only by user id or their own login or email, and see other users' logins and emails masked in rows. XML-RPC wp.getUsers sorts by display name for AI clients. Rows gain actor_name. See CHANGELOG.md.
= 0.42.0 =
AI clients no longer get other users' email, login or Gravatar hash from core /wp/v2/users or XML-RPC, and their user searches skip email and login. MCP wp_list_block_parts refuses a page above 122 and sets scan_limit_reached when its 12200-post cap cuts a listing short. See CHANGELOG.md.
= 0.41.0 =
AI clients no longer get commenters' Gravatar avatar URLs (an email hash) from core /wp/v2/comments. MCP wp_list_comments refuses an offset or page above 12200, and a listing cut short at 12200 scanned comments sets scan_limit_reached with has_more false. See CHANGELOG.md.
= 0.40.0 =
XML-RPC comments no longer give AI clients commenter emails or IPs. MCP catalog tools send a JSON integer for a string argument as a string; MCP tools now refuse a JSON float for a string argument (quote it). On multisite, Rotate says when a new password works on this site only. See CHANGELOG.md.
= 0.39.0 =
AI clients no longer get commenters' emails, IPs or user agents from core /wp/v2/comments; its author_email filter returns 403 for them and searches skip email and IP. MCP list methods treat a null cursor as page one. Other Application Passwords are unchanged. See CHANGELOG.md.
= 0.38.0 =
wp_get_post/wp_list_posts fields accept dotted names (content.raw); an invalid name now returns asc_invalid_arguments instead of being ignored, and an empty projection is {}. On multisite, site admins without network user rights can create only AI Site Operator AI users. See CHANGELOG.md.
= 0.37.0 =
OAuth access_token query/body clients now get the AI guards. App Passwords whose limits fail to save are revoked. Site-limited passwords see only their sites in network_sites. The ZIP drops examples/, scripts/, the POT, CHANGELOG.md and SECURITY.md (still on GitHub). See CHANGELOG.md.
= 0.36.0 =
Setup Wizard AI users need promote_users and an assignable role. rollback_content needs read_content for dry runs and write_content for real runs, checked first. A failed multisite site lock revokes the new password. WP-CLI CSV exports warn when cut off. See CHANGELOG.md.
= 0.35.0 =
Multisite site admins' App Passwords for the AI operator are locked to their site. With read_content off, tools/list hides batch and write-off editing tools; trash and media dry runs need it. OpenAPI array params are comma-separated (SPEC_REVISION 8). See CHANGELOG.md.
= 0.34.0 =
Batch calls and content dry runs now need read_content. Search-replace plan_tokens expire after an hour. Bearer AI clients cannot rotate passwords. Subdirectory OAuth sites must route /.well-known/oauth-protected-resource at the host root. Audit CSV gains an auth column. See CHANGELOG.md.
= 0.33.0 =
OAuth Bearer AI clients now get the kill switch, read-only mode, rate limits and credential guards. The sign-in check fails on a redirect. Recent changes pages with cursor/has_more. Scripts that post the Rotate form must send ai_site_connector_confirmed=1. See CHANGELOG.md.
= 0.32.0 =
Mistyped scope methods are refused and CIDRs with a bad prefix no longer match everything. Revoke, Reset, Prune and Rollback now ask for confirmation even without JavaScript; scripts that post these forms must send ai_site_connector_confirmed=1. See CHANGELOG.md.
= 0.31.0 =
WP-CLI --format=csv output is now fully quoted and cells starting with = + - @ get a leading apostrophe; update scripts that parse it. Rotating an expired Application Password is refused (password_expired). With AI_SITE_CONNECTOR_MCP_DISABLE, discovery and GET /tools no longer advertise MCP.
= 0.30.0 =
Export one post and acf_fields refuse post types outside the content allowlist. Multisite site admins without create_users can no longer create users in the Setup Wizard. Setting a featured image from an upload needs the update content switch. recent-changes rejects an unparseable since with 400.
= 0.29.0 =
Where the connector is not running, AI and restricted Application Passwords can no longer manage Application Passwords or set a login password, email or roles. MCP resources/read refusals are no longer -32603. User pickers list AI users and connector-password holders, with a search for anyone else.
= 0.28.0 =
Expired, scoped and IP-limited Application Passwords are now restricted outside the connector too, through a must-use guard installed on single sites as well. MCP tools/call and the abilities refuse undeclared arguments. WP-CLI --flag=false now means off for every boolean flag.
= 0.27.0 =
AI and restricted Application Passwords can no longer set a login password, email or roles through core's /wp/v2/users routes. WP-CLI --apply=false now runs dry. MCP wp_update_post status future needs a date at least 2 minutes ahead.
= 0.26.0 =
AI and restricted Application Passwords can no longer manage Application Passwords through core's /wp/v2 routes; /health hides version details from users who cannot edit posts. The API Explorer refuses invalid JSON bodies; MCP answers valid non-message JSON with -32600.
= 0.25.0 =
MCP initialize now declares the completions capability. The Permissions tab gains a Reset to defaults action, and the Wizard's Administrator confirmation row is visible without JavaScript. Digest audit rows are now stored in English.
= 0.24.0 =
wp_list_posts and wp_list_pages now refuse per_page above 100 and unknown status values with asc_invalid_arguments instead of silently clamping them. GET /tools lists more entries (MCP-only tools with surface "mcp"); the Audit tab puts the log above its settings.
= 0.23.0 =
Webhook secrets saved from now on must be at least 32 characters; existing shorter secrets keep signing but show a warning (use Generate secret). MCP clients that send null, float or object JSON-RPC ids now get -32600 Invalid Request.
= 0.22.0 =
Webhook receivers and sideload URLs on ports other than 80, 443, 8080 and 8443 are now refused; allow extra ports with the ai_site_connector_allowed_ports filter before updating.
= 0.21.0 =
Batch update plan tokens made before upgrading must be re-issued with a new dry run. wp_list_comments now lists only regular comments by default (type=all for pings), and its search ignores emails and IPs.
= 0.20.0 =
Write tools are no longer published to the official WordPress MCP adapter by default; add the ai_site_connector_ability_mcp_public filter to restore them. MCP text blocks are now compact JSON (structuredContent is unchanged).
= 0.19.0 =
AI credentials are now rate-limited on WordPress core REST routes too, and the audit log table gains a request_id column (schema 4). On multisite, passwords can be limited to listed sites.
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
