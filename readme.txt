=== AI Site Connector ===
Contributors: sharmanhall
Tags: ai, mcp, rest-api, application-passwords, automation
Requires at least: 5.6
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.14.0
License: MIT
License URI: https://opensource.org/licenses/MIT

Connect Claude / Codex / AI coding agents to a self-hosted WordPress site over the REST API using Application Passwords. No WordPress.com required.

== Description ==
AI Site Connector adds a Tools → AI Site Connector admin page that helps you:

* Create a dedicated AI/service user with a least-privilege "AI Site Operator" role
* Generate WordPress Application Passwords for that user
* Copy a "connection pack" that Claude / Codex / scripts can use over HTTP Basic Auth
* Audit credential creation and revocation
* Diagnose REST API / HTTPS / Application Passwords availability

This plugin uses only WordPress core APIs. WordPress.com, Jetpack, and external services are NOT required.

== Installation ==
1. Upload the plugin to /wp-content/plugins/
2. Activate "AI Site Connector"
3. Go to Tools → AI Site Connector

== Frequently Asked Questions ==
= Does this work without Jetpack or WordPress.com? =
Yes. The plugin uses WordPress core Application Passwords only.

= Where is the password stored? =
The plugin stores ONLY metadata (uuid, name, created, last_used). The plaintext is shown once at creation time and never written by this plugin.

= Can I extend the AI Site Operator role? =
Yes — use the apply_filters( 'ai_site_connector_operator_caps', $caps ) filter.

== Changelog ==
= 0.14.0 =
* New: WP-CLI command wp ai-connector access-preview explains whether a credential can run an MCP tool, a REST tool or any REST route, and which check would refuse it. It exits 0 when allowed, 1 when denied and 2 when the result depends on the request. Read-only: nothing is sent, written or run, and no password is printed.

= 0.13.1 =
* Changed: the plugin download is about 73% smaller (1.15 MB to about 313 KB). Brand source images are no longer shipped; nothing at runtime used them.
* Changed: the admin header shows the approved icon as a small, versioned PNG, so upgraded sites never show a cached old image.

= 0.13.0 =
* New: Credentials → Effective access preview explains whether a credential can run an MCP tool, a REST tool or any REST route, and names the check that would refuse it. Read-only: nothing is sent, written or run.
* New: live sign-in check on the Connection Test tab: signs in over HTTP with a temporary Application Password, revokes it, and explains failures.
* New: MCP tool wp_list_content_snapshots; opt-in text_diff in content-update previews; WP-CLI update-content and rollback-content (dry run unless --apply).
* New: the Installed Plugins row offers Update to vX.Y.Z or Check for updates, with an update status line and a changelog link.
* Changed: when Wordfence's "Disable WordPress application passwords" option blocks Application Passwords, the plugin names it and the one setting to change.
* Changed: agents are steered to wp_update_content; wp_update_post is marked legacy but not removed. Release ZIPs are byte-reproducible.

= 0.12.5 =
* Fixed (Multisite): network activation survives self-updates and rollbacks; each site's OpenAPI document names its own endpoint.
* Fixed: the bundled stdio MCP bridge lists every tool the site offers and honours the pack's mcp_endpoint.
* Fixed: Docs tab no longer shows a stale version label.

Older releases: see [CHANGELOG.md](https://github.com/tyhallcsu/ai-site-connector/blob/main/CHANGELOG.md).
