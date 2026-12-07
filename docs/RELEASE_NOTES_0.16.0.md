# Release notes — v0.16.0

The round-2 release after v0.15.0. It adds MCP read tools and resources,
richer content and media writes, SEO and redirect writes, an Abilities API
bridge, updater rollout controls with automatic rollback, and a second pass
of security hardening (#199–#211, #218). One audit-table column is added
(schema v3, upgraded automatically). Read **Before you upgrade** first.

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Before you upgrade

- **Kill switch covers core routes.** The disable switch and read-only mode
  now also stop AI credentials (plugin-minted Application Passwords and AI
  Site Operator users) on WordPress core REST routes and XML-RPC. It is on
  by default; turn it off on the Permissions tab (#204).
- **Rate limits.** Plugin REST and MCP routes return 429 with `Retry-After`
  above 120 requests a minute per credential, or 10 a minute for expensive
  scans and exports (#204).
- **URL guard fails closed.** Fetches that cannot be pinned to the checked IP
  (no cURL, an HTTP proxy) are refused (#204).
- **MCP endpoint.** `GET` and `DELETE` return 405; a foreign browser `Origin`
  gets 403. Use `ai_site_connector_mcp_allowed_origins` to allow more (#205).
- **Audit.** Refused and failed tool calls are logged, and each row records
  the Application Password uuid (#205).
- **Export tab.** It downloads JSON directly and no longer writes files to
  uploads (#211).
- **Connection packs.** They are stored encrypted. Links issued before the
  upgrade return 410; generate them again (#203).
- **Updater.** It offers the highest eligible release. Use
  `AI_SITE_CONNECTOR_UPDATE_PIN` and `AI_SITE_CONNECTOR_UPDATE_MIN_AGE_HOURS`
  to hold a site back. "Update now" checks the site afterwards and rolls
  back on failure (`AI_SITE_CONNECTOR_UPDATE_HEALTH_CHECK` to opt out)
  (#206).
- **Redirects.** Writes need the new `manage_redirects` permission, off by
  default (#208).
- **Reserved switches.** `update_options` and `destructive_operations` show
  as reserved; `destructive_operations` gates `wp_trash_content` (#204,
  #201).

## Security

- Kill switch, read-only mode, rate limits and the pinned-fetch guard as
  above (#204).
- Connection packs and the new-password notice are encrypted at rest
  (#203).
- Export files are no longer written to public uploads (#211).
- Slack and Discord alerts escape audit text (#207).
- DNS-rebinding guard on `/mcp` (#205); backup folders protected and
  release URLs pinned to this repository (#206).

## What's new

- **MCP reads:** compact lists and filters, `wp_resolve_url`, preview links,
  MCP resources, `wp_media_manifest`, `wp_export_page`, `wp_site_manifest`
  (#200).
- **Content writes:** scheduling, post meta, `wp_trash_content`,
  `wp_search_replace_content`, redirect suggestions (#201).
- **Media:** `wp_update_media_metadata`, a bulk alt-text workflow with
  context, and `wp_upload_media_inline` (#202).
- **Integrations:** SEO focus keyword and Twitter fields, AIOSEO 4 writes,
  `wp_create_redirect` / `wp_delete_redirect`, OAuth protected-resource
  metadata, and abilities for WordPress 6.9+ (#208).
- **Observability:** `wp_audit_log`, per-tool usage and latency, Site Health
  tests, cron health (#207, #210).
- **Protocol:** Idempotency-Key on write tools, richer `initialize`
  instructions, REST error detail kept in MCP errors (#205).
- **Updater:** rollout controls, withdrawn releases, health-check rollback,
  optional Ed25519 signing, `docs/RECOVERY.md` (#206).

## Admin

Tabs are grouped and marked for screen readers; times use the site timezone
(#203).

## Developer

Blocking Plugin Check on the WordPress.org build, PHP 8.5 / WordPress 7.x /
MariaDB rows, pinned actions, and a post-publish verification job (#209).
Large-library query-budget tests (#199). Shared param helpers and error-code
aliases (#211).

## Upgrade and rollback

Download `ai-site-connector-v0.16.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256`.

To roll back, reinstall the v0.15.0 ZIP from the Releases page. Settings
and data are kept. v0.15.0 ignores the new audit column and settings.
