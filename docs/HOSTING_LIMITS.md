# Hosting limits: timeouts, budgets and filters for large sites

Every AI Site Connector call runs inside one PHP request. On shared hosting
(SiteGround, Bluehost, ...) or behind a proxy, a scan that is fine on a
small site can time out on a large one. Cloudflare returns a 524 when the
origin exceeds its [proxy timeout](https://developers.cloudflare.com/support/troubleshooting/http-status-codes/cloudflare-5xx-errors/error-524/). This page lists every bound the plugin applies, and how
to tune it.

Start by reading your real limits: `GET /diagnostics/site-report` (MCP
`wp_site_report`) reports `php.max_execution_time`, `memory_limit`,
`upload_max_filesize` and `post_max_size`.

## Rules of thumb

- **Keep each call well under the shortest timeout in the chain.** That is
  the lowest of PHP `max_execution_time`, the web server or PHP-FPM request
  timeout, and the proxy timeout configured for the site. Aim for calls that
  finish in under 30 s.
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
| `GET /export/bundle` (`wp_export_bundle`, `export`) | `max_items` per section | 1,000 | 5,000 | Starts no new section after `time_budget` seconds (default 45, max 600, `0` = none) and returns the rest in `pending` with `complete: false`; call again with `sections=<pending>`. Drives the duplicate scan for at most 20 calls or 20 seconds. On a large site use WP-CLI `export` (no budget), or request a few `sections` at a time. A section that fails is reported, not fatal. |
| `GET /diagnostics/redirects` (`wp_redirects`, `redirects`) | `limit` redirects | 500 | 1,000 | Use `after_id=0`, then `next_after_id`, to avoid total counts and deep OFFSET scans on plugin tables. |
| `GET /diagnostics/audit-log` (`wp_audit_log`, `audit-log`) | `limit` rows | 50 | 200 | Indexed filters (`tool`, `action`, `status`, `actor`, `since`); `search` is a `LIKE` scan, so narrow it with `since` on large logs. |
| `GET /diagnostics/page-builder` | `post_ids` | — | 100 | |
| `GET /terms` (`wp_list_terms`, `terms`) | `limit` terms | 100 | 500 | |
| `POST /content/update` | text fields | — | 1 MB each | `text_diff` previews skip sides over 200 KB and stop after 400 lines. Each post keeps its 10 newest snapshots. |
| `POST /media/sideload` (`wp_upload_media`) | download size, time | `wp_max_upload_size()` | filter | 30 s per hop, at most 5 redirects; private, loopback and metadata addresses are refused. |
| `POST /media/upload` (`wp_upload_media_inline`) | decoded size | `wp_max_upload_size()` | `ai_site_connector_sideload_max_bytes` | The base64 length is checked before decoding. The request body also has to fit the server's POST limits (`post_max_size`, proxy body limits); base64 adds a third. |
| `POST /media/metadata` (`wp_update_media_metadata`) | items per call | 100 | — | Dry run by default. |
| Admin "Download export" (media manifest) | items, time | 50 000 items, 20 s | `ai_site_connector_media_export_max_items` | Walks every page; a stop at either limit downloads a partial manifest (`complete: false`, `next_after_id`) and sets an `X-ASC-Export-Partial` header with the `after_id` to resume from. |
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
| `export/bundle` times out | One section, or a `time_budget` above the host limit, runs past the timeout. | Lower `time_budget` and continue with `sections=<pending>`, fetch one section with a smaller `max_items`, or use `wp ai-connector export`. |
| `Fatal error: Allowed memory size exhausted` on an export | Large pages held in memory. | Smaller `limit` / `max_items`; raise `WP_MEMORY_LIMIT` if the host allows. |
| HTTP 429 | A security plugin, WAF or the host rate-limits the API. | Slow the agent down; allowlist the agent's IP in the WAF if appropriate. The plugin itself does not rate-limit. |

## Host-specific authentication playbooks

A working public `/health` proves reachability, not authentication. Use
`/wp-json/wp/v2/users/me` with the intended Application Password to establish
whether WordPress recognizes the caller, then test the connector endpoint.
The [hosting-auth diagnostic](../scripts/diagnose-hosting-auth.sh) performs
these probes and a small JSON POST; use its environment-variable input mode
and redact credentials, cookies and personal data before sharing results.

Record the failing URL/method, UTC time, HTTP status, response content type,
and any request/ray/rule ID. A WordPress JSON error and a host-branded HTML
block page need different fixes. Apply a narrow exception only after the
matching security event identifies the responsible layer, then repeat the
same request. Include `/wp-json/ai-site-connector/v1/` and only the specific
core `/wp-json/wp/v2/` routes the workflow uses; sites with plain permalinks
may instead use `?rest_route=...`.

### SiteGround: SG Security / Security Optimizer

1. Open Security Optimizer's Activity Log and correlate the request time and
   source IP. Check both Unknown and Blocked entries; review an accidental IP
   block there. Login Access controls access to `wp-admin`, so an admin login
   failure does not establish that REST is disabled. See SiteGround's
   [Activity Log](https://www.siteground.com/tutorials/wordpress/security-optimizer/activity-log)
   and [Login Security](https://www.siteground.com/tutorials/wordpress/security-optimizer/login-security)
   instructions.
2. Read the connector's Diagnostics security restrictions. Its SiteGround
   detection distinguishes User Enumeration Protection (anonymous users
   listings/numeric user routes) from authenticated REST access; authenticated
   requests and `/wp/v2/users/me` are exempt. A detected restriction alone is
   not a failed Application Password test.
3. If the request is blocked before WordPress and the plugin log has no
   matching entry, send the sanitized request details to SiteGround support
   to check the hosting WAF and Authorization-header forwarding. Keep
   XML-RPC disabled if it is unused: the connector uses REST, and changing
   SiteGround's [XML-RPC setting](https://www.siteground.com/tutorials/wordpress/security-optimizer/site-security)
   does not repair REST authentication.

### Cloudflare: WAF, Bot Fight Mode and challenges

1. Find the request in Security Events using the Ray ID, time and path.
   Identify whether a custom rule, managed rule, rate limit or bot feature
   blocked it. A browser challenge cannot be completed by the connector's
   ordinary JSON API client.
2. For a managed-rule false positive, skip the identified rule for the
   required API paths and trusted source IPs where available. For Super Bot
   Fight Mode, use a narrowly scoped Skip rule selecting that feature.
   **Bot Fight Mode cannot be bypassed with a WAF Skip rule.** If it is the
   cause, the site owner must choose to disable that feature or use bot
   protection with supported exceptions. Cloudflare documents these
   differences in [security feature interoperability](https://developers.cloudflare.com/waf/feature-interoperability/).
3. A 524 is a timeout, not a rejected password. Reduce scan page sizes or use
   WP-CLI; changing an authentication exception will not extend the origin's
   PHP or proxy deadline. Check the current [524 guidance](https://developers.cloudflare.com/support/troubleshooting/http-status-codes/cloudflare-5xx-errors/error-524/)
   rather than assuming every account has the same timeout.

### WP Engine (WPE)

1. Check the environment's Password Protection setting when every request
   returns 401 or a browser login prompt. WP Engine uses an outer HTTP Basic
   Auth layer, and transferable environments cannot disable it until unlocked
   or transferred. The connector also uses Basic Auth for WordPress
   Application Passwords, so two different credential pairs cannot simply
   occupy the same Authorization header. Arrange a supported access path with
   the site owner/host; do not substitute WP Engine account/API credentials
   for the WordPress password. See [Password Protection](https://wpengine.com/support/password-protecting-wp-engine-site/).
2. For 403/challenge responses, review the environment's Web Rules and Global
   Edge Security settings, if enabled. Ask WP Engine support to inspect the
   request when its platform firewall blocked legitimate traffic. WP Engine
   documents [Web Rules](https://wpengine.com/support/web-rules-engine/) and
   [platform security](https://wpengine.com/support/wp-engines-security-environment/).
3. Use the portal or support for server rules: WP Engine no longer processes
   `.htaccess`, so adding Apache Authorization rewrites is ineffective there.
   See its [.htaccess migration guidance](https://wpengine.com/support/htaccess-deprecation/).

### Kinsta

1. Distinguish a WordPress JSON 401 from site-wide password protection.
   MyKinsta's [htpasswd protection](https://kinsta.com/docs/wordpress-hosting/mykinsta-tools/htpasswd/)
   protects the whole site, so its outer Basic Auth credentials can conflict
   with the connector's Application Password header just as on WP Engine.
2. In MyKinsta Bot protection, check the protection level and existing
   exceptions. When automation is blocked, test Allow typical WordPress
   automations or an exception scoped to the necessary source/path. These
   exceptions do not override Vulnerability protection or platform security;
   see [Bot Protection](https://kinsta.com/docs/wordpress-hosting/mykinsta-tools/wordpress-tools-bot-protection/).
3. Match the error page to Kinsta's [client-error guide](https://kinsta.com/docs/wordpress-hosting/wordpress-troubleshooting/wordpress-client-errors/).
   Send support the request time, URL and any firewall rule ID if the
   managed layer still blocks it. If you also operate a separate Cloudflare
   account, check that layer as well: requests it blocks never reach Kinsta.
   Kinsta advises against stacking its bot protection with external WAF/bot
   protection rules.

After an exception, confirm the intended authenticated call succeeds and an
anonymous call to the same protected connector route still fails. WAF
exceptions change network filtering; WordPress capabilities and connector
tool permissions must still enforce access.
