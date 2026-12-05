# Release notes — v0.15.0

A security and protocol-compliance release. It fixes the findings from
the v0.14.0 review: 2 P0, 32 P1 and about 65 P2 items, merged in
#180–#193. It also adds MCP tools, REST routes and WP-CLI commands. There
are no database schema changes. Some defaults are stricter, so read
**Before you upgrade** first.

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Before you upgrade

- **The updater needs a checksum.** Self-updates install only the release
  ZIP (`ai-site-connector-vX.Y.Z.zip`), never GitHub's source zipball, and
  only when it matches the release's published `.sha256` asset. A release
  without that file is not installed. The release workflow publishes it
  for every tag.
- **Read content is now enforced.** With it off, `/posts`, `/pages`,
  `/site-info`, `/plugins`, `/themes` and the MCP read tools return 403.
  Before, the setting did nothing.
- **Scoped Application Passwords and XML-RPC.** Expiry, route scopes and
  IP allowlists now apply to XML-RPC sign-ins. A scoped password works
  there only with a bare `/*` scope.
- **IP allowlists are validated.** Invalid entries are refused and named,
  not silently dropped.
- **Connection-pack links need a click.** GET shows a download page; only
  POST releases the pack, so chat link previews cannot use it up. Scripts
  must use `curl -X POST`.
- **Plain HTTP.** `WP_DEBUG` no longer allows minting passwords over HTTP.
  Define `AI_SITE_CONNECTOR_ALLOW_HTTP` instead.
- **REST rotate-password** refuses Application Password auth and
  read-only mode. Use wp-admin or `wp ai-connector rotate-password`.
- **Object cache.** Purges keep a shared persistent object cache unless
  the new global-flush option is on.
- **Duplicate scans** started before the upgrade return 410; start them
  again.
- **Windows clients.** Re-generate Claude Desktop / Cursor packs to get
  the `AUTH_HEADER` form. Old packs keep working on macOS and Linux.

## Security

- **SSRF.** Media sideload re-checks every redirect hop, pins the
  approved IP (no DNS rebinding), caps the download size and needs
  `edit_post` on the target post. The URL guard blocks mapped IPv6,
  NAT64, CGNAT and other reserved ranges (#180).
- **Audit webhook.** No redirects; the shared secret is write-only and is
  never copied to the database when the constant is set (#181).
- **Access.** Drafts are listed only to editors, wildcard scopes match on
  a path boundary, and the IP allowlist uses the right-most untrusted
  `X-Forwarded-For` hop (#182).
- **Application Passwords.** Managing another user's passwords needs
  `edit_user`; pack tokens are single-use under races and are removed on
  uninstall (#184).
- **TLS.** Diagnostic loopbacks verify certificates by default (#187).
- **Updater.** SHA-256 verification, no source zipball, and no site URL
  sent to GitHub (#188).
- **CSV.** Audit exports neutralise spreadsheet formulas (#189).
- **Privacy.** `admin_email` is returned only to administrators (#193).

## What's new

- **MCP tools:** `wp_whoami`, `wp_purge_cache`, `wp_upload_media`,
  `wp_recent_changes`, `wp_site_report`, `wp_list_taxonomies`,
  `wp_list_terms` (#193).
- **REST / WP-CLI:** `GET /taxonomies`, `GET /terms`; `wp ai-connector
  taxonomies`, `terms`, `list-snapshots` (#193).
- **Keyset paging** (`after_id` / `next_after_id`) on inventory, media
  audit, broken links and media manifest (#193); `page`/`offset` with
  totals on `wp_list_posts` and `wp_list_pages` (#186).
- **MCP metadata:** tool titles, annotations, `outputSchema`,
  `structuredContent`, and flags on tools the caller cannot use
  (#186, #193).
- **Cache and hosts:** purge adapters for SiteGround, WP Super Cache,
  Breeze, Nginx Helper, Kinsta and WP Engine; diagnosis for AIOS, Solid
  Security and SiteGround Security (#187).
- **Claude Code (CLI)** connection-pack tab and connection guides for
  Windows and web connectors (#190).
- **Translations:** text domain loading and a shipped POT (#190).
- **WordPress.org build:** `bin/build-release-zip.sh --wporg`. Each GitHub
  release now also carries `ai-site-connector-wporg-vX.Y.Z.zip` and its
  `.sha256`: the same plugin without the self-updater and rollback
  manager (#188).

## MCP protocol compliance (#186)

Notifications get `202`, `initialize` negotiates `protocolVersion`,
arguments are validated against `inputSchema`, unknown tools are
`-32602`, PHP Errors are `-32603` and audit-logged, and bad JSON is
`-32700`. MCP tools are now generated from the REST catalog, so REST, MCP
and WP-CLI stay in step (#193).

## Admin and performance

- API Explorer: GET by default, confirmation for writes, path parameters
  (#185).
- Credentials table shows scopes, allowlist and expiry; expiry uses the
  site timezone (#185).
- Onboarding, Setup Wizard and Rotate fixes; the Overview no longer waits
  on GitHub (#185).
- Accessible format picker, copy-failure handling, translated strings
  (#190).
- Fewer writes on every request (last-request stamp, role caps, audit
  table probe, usage counters), batched webhook delivery and audit
  pruning, bounded snapshots and resumable hashing (#181, #182, #189,
  #193).

## Developer

CI runs PHP 7.4–8.4 and WordPress 5.6–7.1, PHPUnit on three PHP versions,
PHPStan level 5, a report-only Plugin Check, offline OpenAPI validation
and a POT freshness check (#183, #190). New suites cover MCP conformance,
surface parity, the updater, webhooks, connection packs and multisite.

## Upgrade and rollback

Download `ai-site-connector-v0.15.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256`.

To roll back, reinstall the v0.14.0 ZIP from the Releases page. Settings
and data are kept. v0.14.0 ignores data added in this release, such as
the webhook queue, and duplicate scans in progress must be started again.
