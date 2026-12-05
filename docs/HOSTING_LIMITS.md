# Hosting limits: timeouts, budgets and filters for large sites

Every AI Site Connector call runs inside one PHP request. On shared hosting
(SiteGround, Bluehost, ...) or behind a proxy (Cloudflare closes a request
after 100 seconds with a 524), a scan that is fine on a small site can time
out on a large one. This page lists every bound the plugin applies, and how
to tune it.

Start by reading your real limits: `GET /diagnostics/site-report` (MCP
`wp_site_report`) reports `php.max_execution_time`, `memory_limit`,
`upload_max_filesize` and `post_max_size`.

## Rules of thumb

- **Keep each call well under the shortest timeout in the chain.** That is
  the lowest of PHP `max_execution_time`, the web server or PHP-FPM request
  timeout, and the proxy timeout (Cloudflare: 100 s on most plans). Aim for
  calls that finish in under 30 s.
- **Page instead of asking for more.** Every list endpoint is paginated. On
  large sites prefer keyset paging: pass the previous page's
  `next_after_id` as `after_id`. It costs the same at any depth and never
  skips or repeats rows when content changes between pages; `offset` gets
  slower the deeper you go.
- **Run big jobs from WP-CLI when you can.** WP-CLI has no web-server or
  proxy timeout, and PHP's CLI `max_execution_time` is 0 (unlimited) by
  default. `wp ai-connector content-inventory --all`, `broken-links --all`
  and `export` walk everything in one command.
- **Resumable means repeat, not retry.** `media/duplicates` returns a
  `scan_id`; call again with it until `complete` is true. Each call does a
  bounded slice of work.

## Per-endpoint bounds

| Endpoint (MCP / WP-CLI) | Per-call bound | Default | Hard maximum | Notes |
| --- | --- | --- | --- | --- |
| `GET /export/content-inventory` (`wp_content_inventory`, `content-inventory`) | `limit` posts | 100 | 500 | `offset` or `after_id`. Lower `limit` and set `include_seo=false` if pages time out. |
| `GET /media/audit` (`wp_media_audit`, `media-audit`) | `limit` attachments | 100 | 500 | Stats every file on the page; slow disks or network storage need a smaller `limit`. |
| `GET /media/duplicates` (`wp_media_duplicates`, `media-duplicates`) | `max_scan` attachments stat'ed per call | 5,000 | 20,000 | Then hashes at most the hash budget (below) and at most 5,000 files per call. Files over `max_file_bytes` (default and max 50 MB) are reported, never hashed. Scan state expires after one day; libraries over 200,000 attachments are refused. |
| `GET /content/broken-links` (`wp_broken_links`, `broken-links`) | `limit` posts, `max_links` links | 50 posts, 5,000 links | 200 posts, 5,000 links | Offline: no HTTP requests. A page stops early (`truncated: true`) when it reaches `max_links`; continue from `next_offset`/`next_after_id`. |
| `GET /export/media-manifest` | `limit` attachments | 1,000 | 5,000 | `include_sha256=true` hashes each local file up to 200 MB; set it to `false` on large libraries or page with a small `limit`. |
| `GET /export/bundle` (`wp_export_bundle`, `export`) | `max_items` per section | 1,000 | 5,000 | Runs every section in one request, and drives the duplicate scan for at most 20 calls or 20 seconds. On a large site use WP-CLI `export`, or request a few `sections` at a time. A section that fails is reported, not fatal. |
| `GET /diagnostics/redirects` (`wp_redirects`, `redirects`) | `limit` redirects | 500 | 1,000 | Use `after_id=0`, then `next_after_id`, to avoid total counts and deep OFFSET scans on plugin tables. |
| `GET /diagnostics/audit-log` (`wp_audit_log`, `audit-log`) | `limit` rows | 50 | 200 | Indexed filters (`tool`, `action`, `status`, `actor`, `since`); `search` is a `LIKE` scan, so narrow it with `since` on large logs. |
| `GET /diagnostics/page-builder` | `post_ids` | — | 100 | |
| `GET /terms` (`wp_list_terms`, `terms`) | `limit` terms | 100 | 500 | |
| `POST /content/update` | text fields | — | 1 MB each | `text_diff` previews skip sides over 200 KB and stop after 400 lines. Each post keeps its 10 newest snapshots. |
| `POST /media/sideload` (`wp_upload_media`) | download size, time | `wp_max_upload_size()` | filter | 30 s per hop, at most 5 redirects; private, loopback and metadata addresses are refused. |
| `POST /media/upload` (`wp_upload_media_inline`) | decoded size | `wp_max_upload_size()` | `ai_site_connector_sideload_max_bytes` | The base64 length is checked before decoding. The request body also has to fit the server's POST limits (`post_max_size`, proxy body limits); base64 adds a third. |
| `POST /media/metadata` (`wp_update_media_metadata`) | items per call | 100 | — | Dry run by default. |
| Admin "Export to disk" (media manifest) | items, time | 50 000 items, 20 s | `ai_site_connector_media_export_max_items` | Walks every page; a stop at either limit is reported as a partial export with the `after_id` to resume from. |
| `POST /cache/purge` (`wp_purge_cache`) | Cloudflare API call | — | 12 s | Skip a slow layer with e.g. `cloudflare=false`. |

## Filters

Add these in a small must-use plugin (`wp-content/mu-plugins/asc-limits.php`)
so they survive theme changes.

| Filter | Default | What it changes |
| --- | --- | --- |
| `ai_site_connector_duplicate_hash_budget` | 500 MB per call for administrators, 100 MB for other users | Bytes of media hashed per `media/duplicates` call. Lower it when hashing on slow storage runs into your timeout; the scan just takes more calls. |
| `ai_site_connector_sideload_max_bytes` | `wp_max_upload_size()` (64 MB if unknown) | Largest remote file `media/sideload` downloads. |
| `big_image_size_threshold` (WordPress core) | 2560 | Default `max_dimension` of the media audit (an explicit `max_dimension` argument wins). |
| `ai_site_connector_log_retention_days` | 90 (or the admin setting) | Audit-log retention; the daily prune always keeps the newest 100 rows. |
| `ai_site_connector_log_skip_prune` | `false` | Return `true` to skip the daily audit-log prune (e.g. when you archive the table yourself). |
| `ai_site_connector_mcp_list_unavailable_tools` | `true` | Return `false` to omit tools the caller cannot use from MCP `tools/list` (they are flagged otherwise). |

Example: halve the duplicate-scan hash budget on a host with a 60-second
PHP limit and network storage.

```php
<?php
// wp-content/mu-plugins/asc-limits.php
add_filter( 'ai_site_connector_duplicate_hash_budget', function () {
	return 100 * 1024 * 1024; // 100 MB per call, for everyone.
} );
```

## Constants

| Constant (`wp-config.php`) | Effect |
| --- | --- |
| `AI_SITE_CONNECTOR_USAGE_SAMPLE_RATE` | 0.0–1.0, default 1.0. Per-credential usage counters cost one small locked user-meta write per credential at the end of each API request; on very busy sites, sample (e.g. `0.1`) to cut those writes further. The Credentials tab scales sampled counts back up. |
| `AI_SITE_CONNECTOR_MCP_DISABLE` | `true` removes the `/mcp` route. |

## Symptoms and fixes

| Symptom | Likely cause | Fix |
| --- | --- | --- |
| HTTP 524 from Cloudflare, or 502/504 from the host | The call ran past the proxy or server timeout. | Lower `limit`/`max_scan`/`max_items`, page with `after_id`, or run the WP-CLI command on the server. |
| `media/duplicates` never reaches `complete` | Each call hashes less than new uploads add, or calls time out mid-hash. | Lower `ai_site_connector_duplicate_hash_budget` so calls finish, and keep calling with the same `scan_id`. |
| Deep `offset` pages get slower and slower | OFFSET scans every skipped row. | Switch to `after_id`. |
| `export/bundle` times out | All sections run in one request. | Use `wp ai-connector export`, or fetch `sections` a few at a time. |
| `Fatal error: Allowed memory size exhausted` on an export | Large pages held in memory. | Smaller `limit` / `max_items`; raise `WP_MEMORY_LIMIT` if the host allows. |
| HTTP 429 | A security plugin, WAF or the host rate-limits the API. | Slow the agent down; allowlist the agent's IP in the WAF if appropriate. The plugin itself does not rate-limit. |
