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

This plugin uses WordPress core APIs. WordPress.com and Jetpack are not required, and no outside service is needed to use it; the optional ones are listed under External services.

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
