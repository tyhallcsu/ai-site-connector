# Release notes — v0.24.0

The round 12 release after v0.23.0: one paging vocabulary and a shared
`pagination` block across listing tools and routes, declared bounds and
status enums on the core-proxy tools, MCP-only tools listed in
`GET /tools`, an OpenAPI cache that follows plugin and route changes, an
Audit tab with the log first and a per-row details view, site-format dates
on the Connection and Credentials tabs, Overview heading fixes and a
Settings link on the Plugins screen (#319–#325).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **One paging contract:** every listing route and MCP tool accepts
  `limit` + `offset`, with `per_page` and `page` as aliases, and returns a
  `pagination` block (`limit`, `offset`, `total`, `has_more`,
  `next_offset`). See "Paging contract" in docs/COOKBOOK.md (#325).
- **Complete tool list:** `GET /tools` also lists the 11 tools reachable
  only through MCP, marked `surface: "mcp"` with the core route they
  mirror; catalog entries are marked `"both"` or `"rest"` (#323).
- **Fresh OpenAPI spec:** `/openapi.json` is rebuilt when a plugin is
  activated, deactivated or updated, or when the plugin's routes change,
  instead of serving a stale cache for up to an hour (#321).
- **Audit tab:** the filter and log come first, with the digest, webhook,
  retention and removal settings in an "Audit settings" section below.
  Each row has a Details view with the full message, credential, IP hash,
  user agent and redacted meta (#324).
- **Local dates:** the Connection tab's "Last successful request" and the
  Credentials "Expires" column use the site timezone and date/time format
  (#322).
- **Accessibility and navigation:** Overview card titles are `<h2>`, so
  headings no longer skip a level, and the Installed Plugins row has a
  Settings link to Tools → AI Site Connector (#319).

## Security

- The audit row details view never shows the raw IP column, redacts meta
  under secret-looking keys and values shaped like Authorization headers
  or Application Passwords, withholds meta that is not valid JSON, and caps
  the preview at 8 KiB. Only users who can already read the log see it
  (#324).
- MCP-only tools in `GET /tools` show `scope_off` unless the credential may
  call `POST /mcp`, matching MCP `tools/list` (#323).
- docs/SECURITY_MODEL.md now covers multisite reach, Abilities exposure
  and rate-limit coverage (#320).

## Upgrade notes

No routes are removed. Check these:

- **Core-proxy bounds.** `wp_list_posts` and `wp_list_pages` refuse
  `per_page` above 100 and unknown `status` values with
  `asc_invalid_arguments`; `wp_update_post` refuses unknown statuses.
  Before, `per_page` was silently clamped to 100 and unknown statuses
  reached core (#325).
- **Paging.** Existing arguments and result fields still work; results
  gain a `pagination` block and paged core-proxy results gain `limit`,
  `offset` and `next_offset`. When a request sends both a native argument
  and its alias, the native one wins. `wp_woocommerce_products` accepts
  `offset` only in multiples of `limit` (#325).
- **`GET /tools`.** The list is longer: MCP-only entries have no `route`
  key. Clients that read `route` from every entry should skip entries
  with `surface: "mcp"` (#323).
- **OpenAPI cache.** Caches from earlier versions are rebuilt on the first
  request after updating (#321).
- **Audit tab layout.** Settings cards moved below the log; use the "Jump
  to audit settings" link. Forms and field names are unchanged (#324).
- **Dates and headings.** Connection and Credentials dates follow the
  site's format; Overview card titles are `<h2>` (#319, #322).

## Fixed

- The audit-log route ignored `per_page` / `page` and returned the default
  50 rows from offset 0 (#325).
- `per_page` above 100 on the core proxies was clamped without warning, and
  unknown statuses came back as opaque core errors (#325).
- `GET /tools` omitted the tools available only through MCP (#323).
- `/openapi.json` could stay stale for up to an hour after ACF or
  WooCommerce routes appeared or disappeared (#321).
- Connection "Last successful request" showed raw ISO-8601 UTC, and
  Credentials "Expires" used a hard-coded format (#322).
- Overview card headings skipped from `<h1>` to `<h3>` (#319).

## Upgrade and rollback

Download `ai-site-connector-v0.24.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.24.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.24.0
```

To roll back, reinstall the v0.23.0 ZIP from the Releases page. Settings
and data are kept. v0.23.0 clamps core-proxy `per_page` to 100 without an
error, omits the `pagination` block and paging aliases, lists only catalog
tools in `GET /tools`, and keeps the OpenAPI cache for up to an hour. The
OpenAPI transient name is unchanged, so its cache is simply rebuilt.
