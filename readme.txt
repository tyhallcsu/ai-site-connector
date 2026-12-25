=== AI Site Connector ===
Contributors: sharmanhall
Tags: ai, mcp, rest-api, application-passwords, automation
Requires at least: 5.6
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.38.0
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
= 0.38.0 =
* Changed: wp_get_post and wp_list_posts fields accept dotted sub-fields such as content.raw (also for media); an invalid field name is refused with asc_invalid_arguments instead of being dropped (which returned the full object); an empty projection is {}.
* Changed: on multisite, the Setup Wizard offers site administrators without network user rights only the AI Site Operator role; the Generate and live sign-in pickers list only users whose Application Passwords you may manage.
* Fixed: the wizard no longer creates AI users the Credentials tab cannot manage; the live sign-in check says when you may not manage the chosen user; the withdrawn-release notice points only at controls the Updates card shows. Full list in CHANGELOG.md.

= 0.37.0 =
* Security: OAuth clients sending access_token as a query or form-body parameter are held to the kill switch, read-only mode, rate limits and credential guards; site-limited App Passwords see only their sites in network_sites; the Credentials tab and access preview show only users you may manage.
* Changed: a new or rotated App Password whose scopes, IP or site allowlist or expiry did not save is revoked; the wizard preselects the least-privileged role; the release ZIP no longer ships the POT, examples/, scripts/, CHANGELOG.md or SECURITY.md.
* Fixed: wp_list_posts offset paging no longer repeats or loops when rows are hidden; the 401 sign-in hint ends its sentence after the guide URL. Full list in CHANGELOG.md.

= 0.36.0 =
* Security: creating an AI user in the Setup Wizard needs promote_users and a role you may assign (get_editable_roles()); rollback_content checks read_content (dry run) or write_content (real run) before comparing the snapshot; Generate and Rotate revoke a password whose multisite site lock did not save.
* Changed: rollback_content is listed unavailable when read_content and write_content are both off; MCP instructions promise dry runs only with read_content on; wp://post/{id} refuses a trailing newline.
* Changed: WP-CLI redirects, media-audit, content-inventory and broken-links CSV exports warn on stderr when cut off; refreshing stale MCP preset passwords lists each password and route change and asks for confirmation.
* Fixed: the live sign-in check keeps the tested user and search; the Updates card names Check for updates now only when shown; per-user password tables and disabled buttons have accessible descriptions. Full list in CHANGELOG.md.

= 0.35.0 =
* Security: on multisite, Application Passwords a site admin generates or rotates for the AI operator user are locked to that site (other sites are refused with invalid_site_allowlist); trash_content and update_media_metadata dry runs need the read_content permission.
* Changed: with read_content off, tools/list, GET /tools, wp_whoami and the Abilities API hide batch_update_content, and hide the other content-editing tools when their write permission is off too; real runs check write_content before conflict or no_op answers.
* Changed: OpenAPI array query parameters are comma-separated (explode=false, SPEC_REVISION 8); wp_list_posts and wp_list_pages let offset win over page; WP-CLI recent-changes CSV warns on stderr when cut off.
* Fixed: the Diagnostics cache purge card follows the Purge cache switch, read-only mode and the kill switch, no longer warns on persistent object cache sites, and names the Cloudflare wp-config.php constants. Full list in CHANGELOG.md.

= 0.34.0 =
* Security: OAuth Bearer AI clients can no longer rotate Application Passwords through POST /credentials/rotate-password; their publishes and schedules write content_published audit rows and their audit rows are marked auth=oauth2_bearer; recent-changes cursors are signed or sealed per user.
* Changed: dry runs of update_content, edit_block, batch_update_content and search_replace_content need the read_content permission, and every batch call now needs it; search-replace plan_tokens expire after an hour and are bound to the Application Password and site.
* Changed: on subdirectory installs the OAuth protected resource metadata URL starts at the host root (RFC 9728); the Audit CSV export has a trailing auth column.
* Fixed: Try it names the filled route and says why a request was refused; Connection Test lists the REST base and the MCP endpoint; uninstall removes recent-changes cursor tokens. Full list in CHANGELOG.md.

Older releases: see [CHANGELOG.md](https://github.com/tyhallcsu/ai-site-connector/blob/main/CHANGELOG.md).

== Upgrade Notice ==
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
