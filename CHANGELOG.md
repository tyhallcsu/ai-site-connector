# Changelog

All notable changes to AI Site Connector are documented here. The format
loosely follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/)
and the project follows [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.75.0] - 2027-01-01

Minor: the round 62 release after v0.74.0 (#689, #690, #691, #692,
#693, #694). AI clients can no longer write options or install plugins
and themes through WooCommerce's own REST routes. Redirect sources are
checked against the protected paths after percent-decoding. Dates that
are not in the calendar, such as `2026-02-31`, are refused instead of
being moved into the next month, and `wp_create_post` refuses terms and
images WordPress would silently drop. The scheduled audit digest no
longer skips events when WP-Cron runs late. No routes, tools, commands,
settings or filters are added or removed. Read **Upgrade notes** before
updating.

### Upgrade notes

- **WooCommerce options:** AI clients and restricted Application
  Passwords get a 403 `ai_site_connector_settings_protected` for every
  write to `/wc-admin/options` and the Blueprint import routes, on every
  WooCommerce version. `ai_site_connector_ai_settings_allowlist` does not
  open them. Reads are unchanged (#691).
- **WooCommerce plugins and themes:** the same callers get a 403
  `ai_site_connector_plugin_protected` for writes to WooCommerce's plugin
  and theme routes, the WooCommerce.com installer and marketplace
  activation, and inbox note buttons. Where OAuth authorization servers
  are configured, WooCommerce.com's own signed Bearer calls to the
  installer are refused too. The existing
  `ai_site_connector_allow_ai_plugin_management` filter allows all of
  these (#691).
- The must-use site guard goes from version 10 to 11 (#691).
- **Creating posts over MCP:** `wp_create_post` returns
  `asc_invalid_arguments`, and creates nothing, for a category or tag ID
  that does not exist or a `featured_media` that cannot be used. This
  check runs before the idempotency lookup, so a retry with the same
  `idempotency_key` after the term or image was deleted gets the error
  instead of the stored result (#689).
- **Impossible dates:** the MCP post tools, `wp_update_content` and the
  audit log's `since` and `until` return an error for a day that is not
  in the calendar. Relative audit log windows such as `24h` still work
  (#689, #690).
- **Redirect sources:** a source with an encoded slash or backslash
  (`%2F`, `%5C`) or a `.` or `..` segment is refused with
  `asc_redirect_invalid_source`, even for a legitimate old URL. Other
  encoded paths such as `/old%20page` still work (#694).
- **Audit digest email:** after a late run the email covers more than one
  day or week, and it shows the exact period. Its own `digest_sent` and
  `digest_failed` rows do not trigger an email by themselves (#693).

### Changed

- R62API-01: `wp_create_post` refuses category and tag IDs that do not
  exist and a `featured_media` that cannot be used, instead of creating
  the post without them (#689).
- R62QA-03: a scheduled audit digest that fails for some or all
  recipients, or has no valid recipient, leaves a `digest_failed` row in
  the audit log, with counts and no addresses (#693).

### Fixed

- R62QA-01: the scheduled audit digest continues from the end of the last
  one sent, so events are no longer skipped when WP-Cron runs late or a
  send fails for every recipient. It reaches back no further than the
  audit log retention, or one digest period if that is longer (#693).
- R62QA-02: the MCP post tools and `wp_update_content` refuse a date that
  is not in the calendar, such as `2030-02-31`, instead of moving it to
  3 March (#689).
- R62QA-05: the audit log refuses impossible `since` and `until` dates
  instead of moving them into the next month and leaving out rows (#690).
- R62QA-04: the broken-link scan no longer slows down sharply on long
  posts with many unclosed links (#690).
- R62API-02: listing terms with `hide_empty` on a hierarchical taxonomy
  reports the right total, so paging no longer stops before the last term
  (#694).
- R62UX-01: audit log paging and the live sign-in check keep search terms
  that contain `&`, `#`, `+` or `%` (#692).
- R62UX-02: searching for a user on the Credentials tab no longer says a
  password is being generated (#692).

### Security

- R62SEC-01: AI clients and restricted Application Passwords can no
  longer write options through WooCommerce's `/wc-admin/options` or
  Blueprint import routes. Before WooCommerce 11.1.1 the first one
  accepted any option name (#691).
- R62SEC-02: the same callers can no longer install or activate plugins
  or themes through WooCommerce's own REST routes (#691).
- R62SEC-03: redirect sources are checked against the protected paths
  after percent-decoding, so `/wp%2Dlogin.php` is refused like
  `/wp-login.php`. Encoded slashes and dot segments are refused (#694).

### Internal

- New unit, integration, multisite and JavaScript cases for the items
  above, and updated admin snapshots for #692. The POT gains the new
  strings (#689, #690, #691, #692, #693, #694).

## [0.74.0] - 2027-01-01

Minor: the round 61 release after v0.73.0 (#681, #682, #683, #684,
#685, #686). AI clients no longer see or search reviewer emails in
WooCommerce product reviews. A bare year such as `2026` is refused as a
date instead of being read as a time today. Update now and Rollback can
no longer run at the same time, Update now reports a failed release
lookup, and a rollback clears PHP's OPcache. Searching for a user on the
Credentials tab keeps the Generate form. No routes, tools, commands,
settings or filters are added or removed. Read **Upgrade notes** before
updating.

### Upgrade notes

- **Dates in exports, inventory and WP-CLI:** `since` (recent changes),
  `modified_after` and `modified_before` (content inventory) and
  `generate-password --expires` accept only `YYYY-MM-DD`, optionally
  followed by `HH:MM[:SS]` and `Z` or a numeric offset. Relative values
  (`+30 days`, `yesterday`), named time zones, a bare year and
  impossible dates such as `2026-02-31` return an error. Update scripts
  that pass `--expires="+30 days"` (#683).
- **Post dates over MCP:** `wp_update_post` refuses `2030`, `2030-01`,
  `tomorrow`, `+1 week` and timestamps, with or without status `future`.
  Complete dates still work, including a date-time without seconds
  (#685).
- **WooCommerce reviews:** AI clients get product reviews without the
  reviewer's email and avatar URLs, and a `reviewer_email` filter gets a
  403 `ai_site_connector_comment_pii_filter`. Cookie sessions, WP-CLI and
  other Application Passwords are unchanged (#682).
- **Credentials tab:** pressing Enter in a field of the Generate form,
  such as the name, now runs the user search instead of generating a
  password. Entries are kept. Use the Generate Connection Pack button to
  create the password (#684).
- **Audit log:** Update now writes an `update_failed` row when the
  release lookup fails (#686).

### Added

- R61UX-04: cache purge results in REST, MCP and WP-CLI JSON and YAML
  include `warning_details`, a stable `code` and `args` for each entry of
  `warnings`, in the same order. The English `warnings` text is unchanged
  (#681).

### Changed

- R61UX-02: Update now and Rollback are sent once, show progress, and
  share a lock across all sites of an install, so only one of them runs
  at a time. A repeat gets an "already running" notice (#686).
- R61API-01: `wp_create_post` and the `after` and `before` filters of the
  MCP post lists accept the same complete dates as `wp_update_post`, for
  example without seconds or with an offset of `+0200` (#685).

### Fixed

- R61QA-01: a rollback clears PHP's OPcache for the plugin files, so the
  replaced version stops running at once (#686).
- R61QA-02: a rollback that leaves a network-active plugin inactive opens
  the network admin Plugins list (#686).
- R61UX-01: Update now reports a failed release lookup instead of saying
  the site is already on the latest version (#686).
- R61UX-03: "Find another user" on the Credentials tab keeps the name,
  expiry, IP allowlist, sites and scopes already entered in the Generate
  form (#684).
- R61UX-04: the cache purge report in wp-admin shows translated warnings
  with steps an admin can take, instead of English text and REST
  parameters (#681).
- R61API-01: `wp_update_post` no longer reads a date such as `2030` as
  20:30 today, which could schedule a post for the same day (#685).
- R61API-02: `since`, `modified_after`, `modified_before` and
  `generate-password --expires` no longer read a bare year as a time
  today. A refused `--expires` creates no password (#683).

### Security

- R61SEC-01: AI clients no longer see reviewer emails or avatar hashes in
  WooCommerce product reviews (`/wc/v1` to `/wc/v3` and `/wc-analytics`),
  and cannot filter or search reviews by email (#682).

### Internal

- New unit, integration, multisite and JavaScript cases for the items
  above, and three updated admin snapshots. The POT gains the new strings
  (#681, #682, #683, #684, #685, #686).

## [0.73.0] - 2026-12-31

Minor: the round 60 release after v0.72.0 (#673, #674, #675, #676,
#677, #678). Update now keeps a working update whose activation printed
output, and an automatic rollback that leaves the plugin inactive is
reported as failed. REST routes with a trailing line break no longer
avoid the stricter rate limits, a malformed taxonomy `post_type` filter
gets a 400, and searches over MCP find non-ASCII titles in any case. No
routes, tools, commands, settings or filters are added or removed. Read
**Upgrade notes** before updating.

### Upgrade notes

- **Taxonomy lists:** a `post_type` that is not one valid post type key
  returns a 400 in REST and MCP and an error in WP-CLI. This includes
  lists (`post,page`), a trailing comma and blanks. Case is still
  ignored, and an omitted or empty value still lists every visible
  taxonomy (#676).
- **Synced pattern search:** `wp_list_block_parts` with `search` matches
  synced patterns by title or slug, no longer by their content. A term
  starting with `-` is matched literally instead of excluding results
  (#678).
- **MCP title completion:** on WordPress 6.2 and later, a completion of
  several words matches them in any order, as WordPress search does
  (#678).
- **Audit log:** pre-flight rows hold only the status and code, in
  English, without the hint or transport error text; rows already stored
  are not changed (#674). An automatic rollback that leaves the plugin
  inactive writes `update_rollback_failed` instead of
  `update_auto_rollback` (#677).
- **OpenAPI clients:** on sites with an OAuth authorization server
  configured, the document lists Bearer as an alternative to Basic
  authentication. Regenerate clients built from it if you need this
  (#675).
- **Expiring passwords:** rotating an Application Password keeps its
  expiry. To keep access, generate a new one with a later expiry, switch
  the AI client to it, then revoke the old one. The reminder email now
  says so (#673).

### Changed

- R60API-05: the OpenAPI document offers Bearer authentication when an
  OAuth authorization server is configured, matching the discovery
  document. Turning OAuth on or off rebuilds the cached document (#675).

### Fixed

- R60QA-01: an automatic rollback that leaves the plugin inactive is
  logged as failed, with the reason, and opens the inactive Plugins list
  (the network admin one for a network-active plugin) (#677).
- R60QA-02: Update now no longer rolls back a working update because
  something printed output during activation. The plugin shows a warning
  and the health check decides (#677).
- R60UX-01: the expiry reminder email no longer advises rotating or
  extending the password, which does not move the expiry (#673).
- R60UX-02: pre-flight audit log messages are always in English. The
  on-screen notice keeps its translated hint (#674).
- R60UX-03: double-clicking Create AI user no longer shows "already
  exists" in place of the success step. Without JavaScript a double
  submit still can (#674).
- R60API-01: the OpenAPI document declares `items` on every array
  schema, as OpenAPI 3.0 requires. Cached documents are rebuilt (#675).
- R60API-02: MCP title completion and the `wp_list_block_parts` search
  find non-ASCII text whatever its case (#678).
- R60API-03: a malformed taxonomy `post_type` filter gets a 400 instead
  of listing every taxonomy or filtering by a different type (#676).
- R60API-04: `wp_list_block_parts` search finds synced patterns by slug
  and no longer matches their content (#678).
- R60API-06: long block markup echoed by a block edit is no longer cut
  in the middle of a non-ASCII character (#673).

### Security

- R60SEC-01: a REST route sent with a trailing line break now counts
  against the expensive-route and batch limits like the route itself
  (#676).

### Internal

- R60QA-03: the release ZIP smoke test covers the post-update health
  check and the automatic rollback (#677).
- New unit and integration cases for the items above. The POT gains the
  new strings (#673, #674, #677).

## [0.72.0] - 2026-12-31

Minor: the round 59 release after v0.71.0 (#662, #665, #666, #667,
#668, #669, #670). A new password that was not shown yet is no longer
lost when a second one is generated or rotated, a rollback that leaves
the plugin inactive says so, and filters holding only commas or spaces
get a 400 in search and replace and the export bundle instead of
selecting everything. WP-CLI CSV exports of the audit log and terms warn
when rows remain. No routes, tools, commands, settings or filters are
added or removed. Read **Upgrade notes** before updating.

### Upgrade notes

- **Blank-only filters:** in search and replace, a `fields`,
  `post_types` or `statuses` value that holds only commas or spaces
  returns a 400 (`asc_invalid_fields`, `asc_invalid_post_types` or
  `asc_invalid_statuses`). The export bundle does the same for
  `sections` (`asc_invalid_param`) and refuses `sections=0` as an
  unknown section. An empty string or empty list still means all, and a
  trailing comma is still skipped (#670).
- **WP-CLI scripts:** `audit-log` refuses a `--limit` outside 1-200
  instead of clamping it, so `--limit=1000` is now an error, and refuses
  a `--limit` or `--offset` that is empty or not a whole number. REST
  and MCP are unchanged (#665).
- **Top-level terms of flat taxonomies:** listing tags or another flat
  taxonomy with `parent=0` now returns one page of `limit` terms (100 by
  default) instead of every term. Follow `next_offset` for the rest.
  This applies to REST, MCP and WP-CLI (#669).
- **Generate and Rotate:** while another new password has not been
  shown yet, both are refused and open the page that shows it. Copy it,
  then repeat the action (#666).
- **Audit log:** a rollback whose reactivation fails writes one
  `update_rollback_failed` event when the plugin is left inactive, no
  longer followed by `update_rollback_completed` (#666).
- **AI settings allowlist filter:** in the must-use site guard, a single
  string returned by `ai_site_connector_ai_settings_allowlist` counts as
  a one-item list, as in the main plugin. Before, the guard then allowed
  nothing. The guard file is refreshed although its version stays 10
  (#662).

### Changed

- R59API-04: the OpenAPI document declares the 410, 415, 501 and 502
  responses of the media sideload and upload, connection pack, search
  and replace, batch update and duplicate scan operations. Cached
  documents are rebuilt (#669).
- R59QA-03: search and replace loads each round of candidate posts with
  one query instead of one query per post (#670).

### Fixed

- R59UX-01: generating or rotating a second Application Password no
  longer hides the first one's new secret before it was shown. The
  notice that holds a new password is stored on its own, so other
  notices do not replace it either. On a database without named locks
  (SQLite), two overlapping requests can still both create a password
  (#666).
- R59UX-02: a rollback that cannot reactivate the plugin opens the
  inactive Plugins list instead of a page that no longer exists, and is
  logged once, as failed. When the plugin is active but WordPress
  reported a problem, the Overview tab shows a warning. An inactive
  plugin cannot show its own notice on the Plugins list (#666).
- R59UX-03: the audit digest email lists one-time pack download links
  under Credentials and no longer lists restored posts under REST
  (#667).
- R59API-01: listing terms with `parent=0` on a flat taxonomy respects
  `limit` and `offset` (#669).
- R59API-02: WP-CLI `audit-log` and `terms` with `--format=csv` warn on
  stderr when more rows remain, with the offset to continue from.
  Standard output stays pure CSV (#665).
- R59API-03: WP-CLI `audit-log` refuses an invalid `--limit` or
  `--offset` instead of reading it as another number (#665).
- R59QA-01: search and replace and the export bundle refuse a filter
  that holds only commas or spaces instead of treating it as all (#670).

### Internal

- R59QA-02: `bin/ci-local.sh` runs the feature reference, translation
  template, required and forbidden files, dev-site config, SVG, admin
  JavaScript, CI timeout and reproducible ZIP checks, or reports them as
  SKIP when a tool is missing. A test compares its commands with
  `ci.yml`, and `--only NAME` no longer reports a known gate as unknown
  at random (#668).
- Dev tooling: phpstan-wordpress 2.0.6 and PHPCSUtils 1.2.4, with the
  findings they report corrected. The daily password sweep callback no
  longer returns its counts; they stay in the `app_password_sweep_run`
  audit event (#662).
- New unit and integration cases for the items above. The POT gains the
  new strings (#666, #670).

## [0.71.0] - 2026-12-31

Minor: the round 58 release after v0.70.0 (#652, #654, #655, #656,
#657, #658, #659). AI clients can no longer store custom CSS, site-wide
or on single blocks, and media sideload and webhook URLs whose host or
port WordPress or cURL would read differently are refused. More list
filters get a 400 instead of a wider list, WP-CLI refuses empty limit
flags and numbers that are not whole, and submitting Rotate twice no
longer hides the new password. No routes, tools, commands, settings or
filters are added or removed. Read **Upgrade notes** before updating.

### Upgrade notes

- **Webhook and sideload URLs:** a webhook already saved with a Unicode
  domain stops delivering until it is saved again in its `xn--` form.
  Numeric IPv4 forms such as `127.1`, a trailing dot, percent-encoded
  hosts, port 443 on `http://` and port 80 on `https://` are refused
  too, with `asc_url_invalid`. Hosts allowed through
  `ai_site_connector_url_guard_allow_host` are not checked (#654).
- **Custom CSS:** AI credentials and OAuth Bearer AI clients on an
  Administrator lose `edit_css`, so custom CSS they add or change in
  global styles, blocks (WordPress 7.0+) or block widgets is removed on
  save. CSS an admin stored is kept when the client leaves it unchanged.
  The existing `ai_site_connector_allow_ai_unfiltered_html` filter gives
  the capability back. Where only the must-use site guard runs, any
  global styles edit by an AI client drops the custom CSS there, and a
  changed field loses all its block CSS (#655).
- **List filters:** an invalid entry in `post_type` or `status` (content
  inventory, link scan), `post_types` (recent changes) or `post_ids`
  (page builder) now returns a 400, including `post_ids=0` and
  `post_ids=-5`. In WP-CLI, IDs separated only by spaces and an empty
  `recent-changes --post_types=` are refused (#659). Over MCP, an
  invalid `slug` (`wp_list_posts`, `wp_list_pages`) or `role`
  (`wp_list_users`) is an `asc_invalid_arguments` error (#658). The
  audit log refuses a `tool`, `action` or `status` filter with no valid
  slug characters, and `actor=0` now returns only events with no
  signed-in user (#656).
- **WP-CLI scripts:** numeric flags accept digits only, and
  `generate-password` refuses an empty `--scopes`, `--ip-allowlist`,
  `--sites` or `--expires`; both exit 1. `refresh-mcp-preset` exits 1
  when some passwords were not updated (#657).
- **Audit log:** a pre-flight check turned off by filter is recorded as
  `pre_flight_skipped`, no longer as `pre_flight_failed` (#657).
- The must-use site guard goes from version 9 to 10 (#655).

### Security

- R58SEC-01: `AI_Site_Connector_Url_Guard` refuses, before any DNS
  lookup, a host that WordPress or cURL would rewrite before connecting
  (reason `host_not_canonical`), or a port they could read differently
  (reason `port_not_canonical`). The connection was not pinned to the
  checked IP address for such URLs. Redirect hops and webhook deliveries
  use the same check (#654).
- R58SEC-02: AI clients no longer keep `edit_css`, in the connector and
  in the site guard. One rule on the final content of every AI save lets
  a block keep custom CSS only when a stored block of the same type
  holds exactly that CSS, on at most as many blocks as hold it now. An
  AI client can still remove CSS by leaving it out (#655).

### Changed

- `slug` on `wp_list_posts` and `wp_list_pages` accepts a
  comma-separated list, refused as a whole when one entry is invalid
  (#658).

### Fixed

- R58API-01: WP-CLI `generate-password` and `rotate-password` refuse an
  unknown `--format` before a password is created or revoked (#657).
- R58API-02: WP-CLI `generate-password` refuses an empty limit flag
  instead of creating a password without that limit (#657).
- R58API-03: the audit log filters by actor 0 (signed-out, cron and
  WP-CLI events) instead of returning every user's rows; a `search` of
  `0` filters too (#656).
- R58API-04: `wp_list_posts`, `wp_list_pages` and `wp_list_users` refuse
  a slug or role that sanitizes to nothing instead of listing everything
  (#658).
- R58API-05, R58QA-02: new strict parser `key_filter()` in
  `AI_Site_Connector_Params` replaces `list_arg()` for post type and
  status filters. The page-builder check no longer reads `-5` as post 5,
  and the WooCommerce product list accepts `0` as `search` and `sku`.
  The zero-SKU case was checked against WooCommerce source, not a live
  store (#659).
- R58API-06: WP-CLI numeric flags refuse values that are not whole
  numbers instead of reading `abc` as 0 (#657).
- R58QA-01: refreshing older MCP preset scopes counts and audits only
  the passwords that were really updated; the admin notice and
  `refresh-mcp-preset` report the rest (#657).
- R58UX-01: submitting Rotate twice returns to the first connection
  pack, or says the password was already rotated, instead of hiding the
  new password behind an error (#657).
- R58UX-02: saving digest settings with the same cadence keeps the next
  send time (#657).
- R58UX-03: a test digest that could not be sent to every recipient
  shows a warning naming the ones that failed (#657).
- R58UX-04: a skipped pre-flight check is no longer audited as failed
  (#657).

### Internal

- Both PHPStan configs use at most 4 worker processes and a 1800 s
  process timeout, to make incomplete results less likely on a busy
  machine. The checks are unchanged (#652).
- New test file `test-strict-list-filters-r58.php` (#659), plus new unit
  and integration cases for the other items. The POT gains the new
  strings (#654, #657).

## [0.70.0] - 2026-12-29

Minor: the round 57 release after v0.69.0 (#642, #643, #644, #645,
#646, #647, #648). AI and restricted credentials can no longer change a
login password, email or user meta, or delete another user, through
WooCommerce's customers routes, and recording credential usage can no
longer undo a change to a password's limits made at the same moment. An
audit webhook with every event unticked now forwards nothing instead of
everything, invalid list filters get a 400 instead of an unfiltered
list, and sending the Generate form twice creates one password. No
routes, tools, commands, settings or filters are added or removed. Read
**Upgrade notes** before updating.

### Upgrade notes

- **Audit webhook:** a site that saved the webhook with every event
  unticked received all events until now. After the update it forwards
  only test events until events are ticked; the Audit tab shows a
  warning. A webhook whose event list was never saved keeps the default
  list (#643).
- **WooCommerce customers:** AI credentials, OAuth Bearer AI clients and
  passwords with an expiry, scopes, an IP allowlist or a site allowlist
  get 403 `rest_forbidden_app_password_auth` when they set `password`,
  `email` or `meta_data`, or delete another user, on
  `/wc/v*/customers`, `/customers/<id>` or in a `/customers/batch` item.
  Creating a customer needs an email, so these credentials can no longer
  create customers, and one refused item refuses the whole batch. The
  existing `ai_site_connector_block_app_password_management` filter
  lifts these refusals. AI clients also no longer get other customers'
  names, email, username, avatar, creation dates, billing, shipping or
  `meta_data`, and cannot find them by email; that masking has no
  opt-out (#645).
- **List filters:** `include` and `slug` on term lists (`GET /terms`,
  `wp_list_terms`, WP-CLI) and `include` and `category` on the
  WooCommerce product list (REST, `wp_woocommerce_products`, WP-CLI)
  return 400 `asc_invalid_param` when any entry is invalid, including
  `include=0`. Before, bad entries were dropped, which could return the
  unfiltered list. A trailing comma is still accepted (#646).
- **Password limits:** a change to a password's limits is not saved if
  another process holds that user's lock for 5 seconds. A password being
  generated or rotated is then revoked with an error; an existing one
  keeps its old limits. If a preset refresh on the Credentials tab meets
  a busy lock, it can still report success while the old scopes stay
  (#645).
- **Multisite:** network-activated plugins now count as active in
  `GET /plugins`, the `/health` `active_plugin_count`, the site report
  and the site manifest, so those values can change (#647).
- The must-use site guard goes from version 8 to 9 (#645).

### Security

- R57SEC-01: new `AI_Site_Connector_Permissions::wc_customer_changes()`
  feeds the existing `account_credential_fields()` and
  `is_foreign_user_delete_request()` checks, batch items included. The
  site guard refuses the same requests where the connector is not
  running; it does not mask reads. `strip_wc_customer_pii()` on
  `woocommerce_rest_prepare_customer` removes other customers' personal
  data for AI clients, and `restrict_core_user_search()` now also runs
  on `woocommerce_rest_customer_query`. WooCommerce orders and
  `/wc-analytics` reports are not filtered; use route scopes for them.
  Checked against WooCommerce source and unit tests, not on a live
  WooCommerce site (#645).
- R57SEC-02: every writer of the per-password extras row in
  `AI_Site_Connector_App_Password_Meta` reads and writes under one
  per-user database lock, shared by all sites of a network.
  `add_usage()` writes only while the row is still the one it read;
  otherwise it drops those counts, never the scopes, expiry or
  allowlists. A database without `GET_LOCK` saves limits unlocked
  (#645).

### Changed

- R57QA-01: the content inventory loads AIOSEO data with one table check
  and one row query per page (`AI_Site_Connector_SEO::aioseo_rows()`)
  instead of two queries per post (#647).

### Fixed

- R57UX-01: an empty saved webhook event selection forwards nothing
  except the test event; the save notice and the Audit tab say so
  (#643).
- R57UX-02: a webhook URL with a mistyped scheme (such as `htps://`) is
  refused with an inline error and shown as typed, instead of being
  saved as blank. An empty field still turns the webhook off (#643).
- R57UX-04: while Application Passwords are blocked, the Credentials
  table and Get Started step 4 say that stored passwords cannot be
  listed, instead of reporting that none exist (#644).
- R57UX-06: each rendered Generate form creates one password. A repeat
  returns to the tab with the first connection pack still in the notice,
  or explains why nothing was created. The button is also disabled while
  the form is being sent (#644).
- R57API-02: new strict parsers `id_filter()` and `slug_filter()` in
  `AI_Site_Connector_Params` refuse a list filter with an invalid entry
  before any query runs (#646).
- R57API-03: `wp ai-connector self-test --user=<admin>` checks `/health`
  as an anonymous caller, so `health_endpoint` no longer fails with a
  false information-leak warning (#646).
- R57API-01: network-activated plugins are reported as active in the
  plugin list, health count, site report and site manifest (#647).
- R57UX-03: the live sign-in check says the temporary password was
  revoked only when it was. If the revocation failed it says to revoke
  the password on the Credentials tab, and a passed check is shown as a
  warning (#647).
- R57API-04: an MCP batch in which every message failed no longer
  updates the last successful AI request; one success is enough (#648).
- R57UX-05: admin page tabs wrap inside their group and Overview cards
  shrink to fit, so a 320px viewport no longer scrolls sideways (#648).
- A masked user search by an AI credential with `list_users` matches the
  user ID only when the term is all digits. MySQL cast a term such as
  `1abc` to 1, so it also returned user 1 (#642).

### Internal

- The R56SEC-01 integration check is deterministic, and the release ZIP
  leaves out `changes/` (#642).
- New tests `test-admin-reflow-r57ux.php` (#648),
  `test-creds-r57ux.php` and `admin-submit-once.test.mjs` (#644), and
  `test-r57-network-plugins-aioseo.php` (#647), plus new unit and
  integration cases for the other items. The POT gains the new admin
  strings (#643, #644, #647).

## [0.69.0] - 2026-12-28

Minor: the round 56 release after v0.68.0 (#636, #637, #638, #639). An
AI credential with `list_users` could search or sort users on a display
name that the responses blank because it is the user's login, and so
rebuild hidden login names letter by letter; search and sort now run on
the masked name. MCP catalog tools no longer fail with a 400 when an
optional argument is sent as JSON null. The media manifest, media audit
and duplicate scan load attachment parents in one query per page, and
the audit digest email pluralises its day count. No routes, tools,
commands, settings, filters or permissions are added or removed. Read
**Upgrade notes** before updating.

### Upgrade notes

- No routes, tools, commands, settings, filters, error codes or
  permissions are added or removed.
- For AI credentials with `list_users`, a display-name search on core
  `GET /wp/v2/users` and MCP `wp_list_users` matches the masked name:
  a user whose display name is their login and who has no published
  posts of a REST-visible type is no longer found by a substring of
  that name. Name sorts (including the login, email and slug sorts that
  map to the display name, and XML-RPC `wp.getUsers`) order such users
  as an empty name. These masked user queries bypass core's user-query
  cache. Sign-ins without `list_users` are unchanged (#639).
- MCP catalog tools drop a JSON `null` value of a declared argument
  (also inside nested objects and list items) before the REST call, so
  it counts as not provided instead of failing with 400
  `rest_invalid_param`. Nulls inside free-form objects such as
  `wp_update_content` `changes` are kept, so `changes.meta` `{key:
  null}` still deletes a meta key (#637).
- The audit digest email's summary line is now built from two plural
  strings and a new `%1$s in the last %2$s.` template; translations
  need the new strings (#636).

### Security

- R56SEC-01: new `AI_Site_Connector_Permissions::masked_display_name_sql()`
  (a `CASE` that is empty exactly where `hides_user_name_from_ai()`
  hides the name), `mask_login_name_query_args()` and a
  `pre_user_query` action `mask_login_name_query()` move a
  display-name search for `list_users` AI clients (core
  `/wp/v2/users` and `wp_list_users`) onto the masked name and rewrite
  every `display_name` ORDER BY to it. XML-RPC `wp.getUsers` also
  orders by the masked name. The name/login comparison is
  byte-wise after `LOWER()`, so accent-insensitive collations do not
  mask a visible accented name. Completes R33SEC-02 (#639).

### Fixed

- R56API-01: `stringify_numbers()` in `AI_Site_Connector_MCP_Server`
  removes null values of declared object properties, recursing into
  nested objects and list items (such as `items[].expected_modified_gmt`
  of `wp_batch_update_content`), so `dispatch_tool()` no longer
  forwards a null that `object_errors()` already treated as absent
  (#637).
- R56QA-01: new `AI_Site_Connector_Export::prime_attachment_parents()`
  loads the distinct parents of a page of attachments with one
  `_prime_post_caches()` call. `media_manifest()`,
  `Media_Audit::audit()` and the completing duplicate-scan call
  `Media_Audit::scan_response()` call it before their permission
  checks, instead of one query per parent (#638).
- R56UX-01: the audit digest count line pluralises the event count and
  the day count separately, so it reads "5 events in the last 1 day."
  and "1 event in the last 7 days." (#636).

### Internal

- New tests `test-mcp-asc56.php` (#637),
  `test-media-parent-prime-r56qa01.php` with its WP_Query double
  (#638), and integration `test-security-r56sec.php` (#639); new cases
  in `test-security-r33sec.php`, `test-review-491-r5.php` (#639) and
  `test-audit-digest-compose.php` (#636). The large-library
  integration fixture attaches media to posts and budgets
  `/export/media-manifest` (#638). The POT gains the digest strings
  (#636).

## [0.68.0] - 2026-12-27

Minor: the round 55 release after v0.67.0 (#632, #633). 0.66.0 capped
the page number on the REST listing routes, `wp_list_posts`,
`wp_list_pages` and `wp_list_users`; the legacy `GET /posts` and
`/pages` routes and the WooCommerce product list still let a huge page
overflow into earlier rows or a database error. They now refuse it the
same way. Clearing the audit Retention window field and saving no
longer shrinks retention to 1 day. No routes, tools, commands,
settings, filters or permissions are added or removed. Read
**Upgrade notes** before updating.

### Upgrade notes

- No routes, tools, commands, settings, filters or permissions are
  added or removed. No new error codes: the refusals below reuse
  `rest_invalid_param`.
- The legacy `GET /posts` and `/pages` routes refuse a page whose
  offset would overflow with a 400 `rest_invalid_param` ("page must be
  <= N at M items per page."). Their `page` arg now declares a schema
  `maximum`, so a far larger page gets the REST schema 400 first.
  Before, such a page returned earlier rows or a database error (#632).
- The WooCommerce product list (`woocommerce_products` /
  `wp_woocommerce_products`, its REST route and CLI) declares a `page`
  `maximum`, refuses a page above the limit for the chosen `limit` with
  a 400 `rest_invalid_param` before any product query runs, and refuses
  an `offset` whose page would overflow (#632).
- The audit Retention window field is now `required`. An empty, absent,
  non-numeric, decimal or sub-1 value is refused with an error notice
  naming the window still in force, and the stored window and audit log
  are left unchanged. Before, it was clamped to 1 day. Values above
  3650 still clamp to 3650 (#633).

### Fixed

- R55QA-01 / R55API-01: `AI_Site_Connector_REST_Read::legacy_list_args()`
  declares `'maximum' => Paging::max_page( LEGACY_LIST_MAX )` on `page`,
  and `legacy_list()` refuses a page above `max_page( $per_page )` with
  the translated message and `params` shape of `Paging::apply_aliases()`
  before building the WP_Query. This completes R53API-01 (#632).
- R55API-01: the WooCommerce product `product_args()` (REST schema, MCP
  inputSchema and CLI) declare a `page` maximum,
  `product_offset_to_page()` refuses an offset whose page would
  overflow instead of returning a float page, and
  `AI_Site_Connector_Integrations::products()` refuses a page above
  `max_page( $limit )` before calling `wc_get_products()` (#632).
- R55UX-01: `AI_Site_Connector_Admin_Audit::handle_save_retention()`
  reads the raw `retention_days` value and refuses anything that is not
  a whole number of at least 1 with an error flash, without calling
  `update_option` or recording an audit event. The input carries
  `required` (#633).

### Internal

- REST route snapshot (`tests/phpunit/fixtures/rest-routes-snapshot.json`)
  regenerated for the new `page` maximum on `/posts` and `/pages`.
  New tests in `test-paging-r5api17.php` and
  `test-integrations-product-scope.php` (#632).
- New tests in `test-admin-r49ux.php`; admin snapshots `audit.html`,
  `audit-filtered.html` and `audit-pruning-off.html` updated for the
  `required` attribute; the POT gains the new retention error
  string (#633).

## [0.67.0] - 2026-12-27

Minor: the round 54 release after v0.66.0 (#629). 0.66.0 made the post
proxies refuse a post type whose REST route is nested under another
object (such as `wp_font_face`), but three other route builders still
returned its raw regex path. `wp_get_blocks`, `wp_list_revisions` and
the block outline now refuse such a post the same way `wp_get_post`
does, `wp_resolve_url` no longer returns a `rest_route` that 404s, and
the access preview leaves the route unresolved. Every route builder now
shares one rule. No routes, tools, commands, settings, filters or
permissions are added or removed. Read **Upgrade notes** before
updating.

### Upgrade notes

- No routes, tools, commands, settings, filters or permissions are
  added or removed. No new error codes: the refusals below reuse
  `asc_unsupported_post_type`.
- `wp_get_blocks`, `wp_list_revisions` and the block outline with a
  post whose type has a nested REST route (such as `wp_font_face`) now
  return a 400 `asc_unsupported_post_type` before any scope check,
  like `wp_get_post`. Before, they checked scopes against a regex path
  no real scope matches, so a broad `font-families/*` scope got in. The
  message now reads "has no REST route of its own (not registered with
  show_in_rest, or nested under another object)" (#629).
- `wp_resolve_url` returns an empty `rest_route` for such a post
  instead of a regex path that 404s (#629).

### Fixed

- R54QA-01: `AI_Site_Connector_Block_Edit::rest_route_of()`,
  `URL_Resolver::rest_route_for()` and `Access_Preview::post_type_base()`
  call the new `AI_Site_Connector_MCP_Server::post_type_own_route()`,
  which applies the `post_type_route()` rule (not REST-enabled or a
  nested rest_base gives no route) to the literal slug, so a custom
  post type registered as `media` is not aliased to `attachment`. It
  shares `registered_rest_path()` and `is_nested_route()` with
  `post_type_route()`. The access preview leaves `{base}` unresolved
  for such a type (reported as `asc_unsupported_post_type`), and
  `core_post_route()` skips an empty base instead of matching every
  route (#629).

### Internal

- New test `tests/phpunit/test-nested-rest-base-in-process-r54qa01.php`
  (`NestedRestBaseInProcessR54QA01Test`), including a CPT named
  `media`. `test-block-outline-r5sec08.php`,
  `test-class-url-resolver-review.php`,
  `test-review-resolver-archive-url.php` and
  `test-review-resolver-front-page.php` now also load
  `class-mcp-server.php`, which the route builders depend on (#629).

## [0.66.0] - 2026-12-27

Minor: the round 53 release after v0.65.0 (#626). Passwords saved with
the 0.17.0-or-earlier "MCP (all tools)" preset on WordPress 6.5 or
later sites were never flagged as stale, because the 0.17.1 removal
entry rebuilt the old expansion with today's route cut. They are now
offered the preset refresh. An out-of-range `page` on listing routes
and tools is refused with a 400 instead of returning a wrong page or a
SQL error, post types with a nested REST route are refused by
`wp_list_posts` / `wp_get_post` before any dispatch, the stale-preset
check builds the tool catalog once per request, and the stale-preset
notice names only what the refresh changes. No routes, tools, commands,
settings, filters or permissions are added or removed. Read
**Upgrade notes** before updating.

### Upgrade notes

- No routes, tools, commands, settings, filters or permissions are
  added or removed. No new error codes: the refusals below reuse
  `rest_invalid_param` and `asc_unsupported_post_type`.
- A `page` where `page * limit` would overflow an integer now gets a
  400 `rest_invalid_param` on every REST listing route that takes the
  page alias, the MCP catalog tools, `wp_list_posts`, `wp_list_pages`
  and `wp_list_users`. Their schemas declare the largest page as
  `maximum`. Before, such a page returned a wrong page, a wrapped
  offset or a SQL error (#626).
- On WordPress 6.5 or later sites, Application Passwords saved with the
  0.17.0-or-earlier "MCP (all tools)" preset are now listed as stale,
  "saved before 0.17.1", on the Credentials tab and by
  `wp ai-connector refresh-mcp-preset`. Refreshing them drops the font
  write scopes such as `POST /wp/v2/font-families/(?P/*` that 0.17.1
  withdrew (#626).
- `wp_list_posts` and `wp_get_post` with a post type whose REST route
  is nested (such as `wp_font_face`) now return a 400
  `asc_unsupported_post_type` naming the route instead of a 404
  `rest_no_route`. Such types are also skipped in post-type route
  lists and completions (#626).

### Changed

- R53UX-02: the stale-preset notice on the Credentials tab says what
  the refresh changes. It names missing routes only when a password is
  missing routes and write access only when a removed scope is a write
  scope; when the refresh only removes scopes that never matched a
  route, it says access does not change (#626).
- R53QA-01: the Credentials tab and `wp ai-connector
  refresh-mcp-preset` build the MCP preset changes once per request
  through the new `mcp_preset_changes()`, instead of rebuilding the
  tool catalog about five times per scoped password (#626).

### Fixed

- R53UX-01: `withheld_write_scopes( $as_stored = true )` also adds the
  0.64.0 cut (at `<` only) of each withheld route, and the `0.17.1`
  entry in `mcp_preset_removals()` uses it, so pre-0.17.1 preset
  passwords on sites with `wp_font_face` are recognised as preset
  expansions. The default call is unchanged (#626).
- R53API-01: new `AI_Site_Connector_Paging::max_page( $limit )`;
  `apply_aliases()` and `Paging::normalize()` refuse a page past it at
  the actual limit (#626).
- R53QA-02: `post_type_route()` refuses a rest_base holding `(` or `<`,
  and `core_type_scopes()` reads the registered route through the new
  `post_type_rest_path()`. Preset scopes are unchanged (#626).

### Internal

- New and updated tests: `tests/phpunit/test-mcp-nested-rest-base-r53qa02.php`,
  `tests/phpunit/test-paging-r5api17.php`,
  `tests/phpunit/test-mcp-preset-refresh.php` and
  `tests/phpunit/test-review-r52ux01-legacy-font-scope.php` (#626).
- The REST route snapshot `tests/phpunit/fixtures/rest-routes-snapshot.json`
  is regenerated: 8 routes gain a page `maximum`. The POT file holds
  the new notice and REST error strings (#626).

## [0.65.0] - 2026-12-27

Minor: the round 52 release after v0.64.0 (#623). The "MCP (all tools)"
scope preset cut each route at the first `<` only, so core's
`wp_font_face` route became the dead scope
`GET /wp/v2/font-families/(?P/*`, listed on the Credentials tab and
stored on every preset password. The preset now cuts at regex groups
too, and passwords saved with the old expansion are offered a refresh.
No routes, tools, commands, settings, filters, error codes or
permissions are added or removed. Read **Upgrade notes** before
updating.

### Upgrade notes

- No routes, tools, commands, settings, filters, error codes or
  permissions are added or removed.
- On sites that register font faces (WordPress 6.5 or later), the
  "MCP (all tools)" preset stores one route scope fewer: the dead
  scope `GET /wp/v2/font-families/(?P/*` is gone, and font-face
  reads stay allowed through `GET /wp/v2/font-families/*`. Access does
  not change, because the dead scope never matched a route (#623).
- Application Passwords saved with the 0.64.0-or-earlier preset on
  those sites are now listed as stale, "saved before 0.65.0", on the
  Credentials tab and by `wp ai-connector refresh-mcp-preset`.
  Refreshing them removes the dead scope and adds nothing (#623).

### Fixed

- R52UX-01: the "MCP (all tools)" preset turned the `wp_font_face`
  rest_base `font-families/(?P<font_family_id>[\d]+)/font-faces` into
  the scope `GET /wp/v2/font-families/(?P/*`, and
  `withheld_write_scopes()` reported a raw `(?P<…>[\d]+)` key. A new
  `scope_route()` helper cuts a route at the first `<` placeholder or
  `(` regex group, and the withheld list drops duplicates. Passwords
  holding the old expansion are recognised through a new 0.65.0 entry
  in `mcp_preset_removals()`, built by
  `AI_Site_Connector_MCP_Server::legacy_fragment_scopes()` (#623).

### Internal

- New and updated tests:
  `MCPScopePresetTest::test_preset_scopes_hold_no_regex_fragment` with
  core's real `wp_font_face` rest_base in the fixture, and
  `tests/phpunit/test-review-r52ux01-legacy-font-scope.php` (#623).
- Admin snapshots `app-passwords.html`, `app-passwords-user.html` and
  `app-passwords-preview.html` drop the garbled scope and say "Stores
  56 route scopes" (#623).
- The legacy-scope removal entry merged as `0.64.1` is keyed `0.65.0`,
  the release that ships it, so stale passwords read "saved before
  0.65.0" (this release PR).

## [0.64.0] - 2026-12-27

Minor: the round 51 release after v0.63.0 (#619, #620). Restoring a
trashed scheduled post whose date has passed now brings it back as a
draft, with a warning naming the old date, instead of refusing with
`asc_schedule_date`; this replaces the 0.63.0 behaviour, which left no
plugin tool able to recover the post. Duplicate media scans load
attachment metadata in batches instead of running one database query
per attachment. No routes, tools, commands, settings, filters, error
codes or permissions are added or removed. Read **Upgrade notes**
before updating.

### Upgrade notes

- No routes, tools, commands, settings, filters, error codes or
  permissions are added or removed.
- `wp_trash_content` with `action: restore` (and the WP-CLI command),
  dry run included, no longer returns `400 asc_schedule_date` for a
  post that was scheduled when trashed and whose date has passed. The
  post is restored as a **draft** with its date kept, and the result
  carries one warning naming the old schedule in UTC. Reschedule it
  with `wp_update_content` (status `future` and a new `date_gmt`) or
  publish it. This replaces the 0.63.0 upgrade note "Change its date
  first", which no plugin tool allowed. A still-future scheduled post
  restores as before (#620).

### Fixed

- R51QA-01: restoring a trashed scheduled post past its date failed
  with `asc_schedule_date` in dry run and apply, and neither restore
  nor `wp_update_content` (which refuses trashed posts) could change
  the date. It now restores as a draft with a warning, the same way as
  the existing fallback for users without `publish_posts`; dry run and
  apply return the same `status_after` and warning (#620).

### Changed

- R51QA-02: duplicate media scans (`wp_media_duplicates`,
  `media-duplicates` and the export bundle's `duplicate-media.json`)
  prime attachment postmeta in batches of 1000 before resolving file
  paths, and once per 250-entry hash queue chunk. On a 10k-attachment
  library a stat call dropped from about 10,000 postmeta reads to 11,
  and a 300-file hash call from 300 to 2. Results are unchanged (#619).

### Internal

- New and updated tests: `tests/phpunit/test-content-trash-restore.php`
  expired-schedule draft restore and no-warning cases, and the
  expired-schedule case in `tests/integration/test-content-trash.php`
  (#620); batched meta priming cases in
  `tests/phpunit/test-class-media-audit.php` and duplicate scan query
  budgets in `tests/integration/test-large-library-performance.php`
  (#619).
- `docs/OPERATOR_REFERENCE.md` trash and restore paragraph describes
  both draft fallbacks (#620).

## [0.63.0] - 2026-12-27

Minor: the round 50 release after v0.62.0 (#608, #609, #610, #611,
#612, #613), plus fixes for issues #603, #604 and #605 (#606, #607).
Redirect tools refuse sources that reach the REST API or MCP endpoint
through `?rest_route=` or `/index.php`. An audit retention filter that
returns 0 or less keeps the documented 90-day window instead of
pruning the log to one day. Restoring a trashed scheduled post whose
date has passed is refused instead of publishing it, and a failed
restore keeps its recovery state. Duplicate media scans report a failed
attachment query instead of a clean result. The Connection Test prompt
no longer asks admins to paste the Application Password into the chat.
No routes, tools, commands, settings, filters or permissions are added
or removed. Read **Upgrade notes** before updating.

### Upgrade notes

- No routes, tools, commands, settings, filters or permissions are
  added or removed. One error code is added (`asc_scan_query_failed`,
  see Added).
- `wp_create_redirect` (and WP-CLI) refuses a redirect source
  whose query string has a `rest_route` key (any case, encoded, empty
  or not the first parameter), `<base>/index.php` (treated like the
  site root) and `/index.php/wp-json/...`, with
  `asc_redirect_protected_source`. Existing redirects are not changed
  (#613).
- An `ai_site_connector_log_retention_days` filter that returns 0, a
  negative number, `null`, `false` or a non-scalar value now means the
  default 90 days, as its docblock says, instead of a 1-day window
  that pruned every audit row older than 24 hours. Sites relying on the
  old behaviour should return 1 (#609).
- `wp_trash_content` with `action: restore` (and the WP-CLI command)
  now refuses, dry run included, to restore a post that was scheduled
  when trashed and whose date has passed, with `400 asc_schedule_date`.
  Change its date first. A still-future
  scheduled post restores as before (#607, closes #604).
- `wp_media_duplicates` and export bundles return
  `500 asc_scan_query_failed` ("start a new scan") when the attachment
  query fails, instead of reporting a complete, clean scan (#606,
  closes #603).
- The Connection Test copy-paste prompt no longer contains an
  `Authorization: Basic ...` line or a password placeholder. It shows a
  `Username:` line and tells the agent to use its configured client
  (#611).

### Security

- R50SEC-01: a redirect source of `/index.php?rest_route=/...`,
  `/<page>?rest_route=/...`, `/index.php` or `/index.php/wp-json/...`
  could take over the REST API or MCP endpoint on plain or PATH_INFO
  permalink sites. `normalize_source()` now refuses these, comparing
  query keys case-insensitively after decoding, for relative and
  same-host absolute sources and every base path (#613).

### Added

- Error code `asc_scan_query_failed` (canonical
  `ai_site_connector_scan_query_failed`), registered in the error
  catalogue and `docs/ERROR_CODES.md` (#606).

### Fixed

- R50QA-01: an `ai_site_connector_log_retention_days` filter return of
  0 or less clamped to a 1-day window. The new
  `AI_Site_Connector_Audit_Log::clamp_retention()` maps it to the
  90-day default, and the audit Retention form probe uses the same
  helper (#609).
- Restoring a trashed scheduled post after its date passed could
  publish it although the dry run previewed a future state; the
  schedule is now checked before preview and apply (#607, closes
  #604).
- A failed core untrash update discarded the trash recovery metadata,
  so a retry restored the wrong status. Missing keys are restored while
  the post stays trashed, newer keys are kept, and the temporary status
  filter is always removed (#607, closes #605).
- A failed attachment query in a duplicate media scan looked like an
  empty library, so scans and export bundles could report complete,
  clean results; it now returns a sanitized error (#606, closes #603).
- R50UX-01: the Connection Test agent prompt told admins to paste the
  Application Password into the AI chat. It now points them to the AI
  tool's private configuration, like Get Started (#611).
- R50UX-02: the Docs tab quick starts ended with the public `health`
  tool, which needs no credential and never updates Connection Test.
  They now end with `wp_whoami` or `GET /me/capabilities` (#608).
- R50API-02: the `/health` and MCP `wp_health` descriptions (GET
  /tools, tools/list, OpenAPI, the Connection tool table and
  FEATURES.md) promised WordPress/PHP versions, theme, plugin count and
  multisite flag to every authenticated caller; they now say these
  need `edit_posts` (#610).

### Changed

- R50API-01: MCP `completion/complete` matches an all-digit post id
  prefix with indexed `ID BETWEEN` ranges instead of a full-table
  `CAST(ID AS CHAR) LIKE` scan. Results, filters, order and limit are
  unchanged (#612).

### Internal

- New tests: `tests/phpunit/test-class-redirects.php` rest_route and
  index.php cases (#613); new `tests/phpunit/test-audit-log-retention.php`
  and retention probe cases in `tests/phpunit/test-admin-r49ux.php`
  (#609); new `tests/phpunit/test-content-trash-restore.php` and
  restore cases in `tests/integration/test-content-trash.php` (#607);
  duplicate scan failure cases in
  `tests/phpunit/test-class-media-audit.php` (#606);
  `tests/phpunit/test-class-admin-connection-prompt.php` and
  `tests/integration/test-admin-ux.php` (#611);
  `test_docs_quick_starts_verify_with_a_signed_in_call` (#608); new
  `tests/phpunit/test-rest-health-description-r50api02.php` (#610);
  prefix range cases in `tests/phpunit/test-mcp-completions-r5api29.php`
  (#612).
- Admin snapshots `docs.html` (#608), `connection.html` and
  `connection-disabled.html` (#610, #611) are updated; the .pot is
  regenerated (#608, #611) and `docs/FEATURES.md` regenerated (#610).

## [0.62.0] - 2026-12-27

Minor: the round 49 release after v0.61.0 (#597, #598, #599), plus
fixes for issues #589, #590 and #591 and a test-harness change
(#592, #593, #594, #596). AI clients and restricted Application
Passwords can no longer delete other users through core's
`DELETE /wp/v2/users/<id>`. The audit Retention card says when a filter
disables pruning or pins the retention window. Block outlines cut at
the depth limit report `truncated`, export bundles count offloaded
media on every page, and the example stdio MCP bridge checks JSON-RPC
response envelopes. No routes, tools, commands, settings, filters or
permissions are added or removed. Read **Upgrade notes** before
updating.

### Upgrade notes

- No routes, tools, commands, settings, filters or permissions are
  added or removed.
- AI credentials, OAuth Bearer AI clients and Application Passwords
  that carry restrictions can no longer delete another user through
  `DELETE /wp/v2/users/<id>`, directly or inside `/batch/v1`. The
  request is refused with `403 rest_forbidden_app_password_auth` and
  audited as `application_password_management_refused` (meta
  `action: delete_user`). Deleting the caller's own account and user
  deletion with an unrestricted Application Password still work. The
  must-use site guard applies the same rule (#598).
- Audit Log: when the `ai_site_connector_log_skip_prune` filter skips
  pruning, the Retention card says so, hides the next scheduled prune
  and disables **Prune now**; Prune now shows an info notice instead of
  "Pruned 0 audit log rows." When an
  `ai_site_connector_log_retention_days` filter pins the window to the
  stored value, the retention form is locked, and saving a retention a
  filter overrides shows a warning instead of a success message (#599).
- `wp_list_blocks` and `wp_get_blocks` now return `truncated: true`
  when the depth limit omitted inner blocks. Clients that treated
  `truncated` as "row limit reached" may see it on deeply nested
  posts (#594).

### Security

- R49SEC-01: an AI credential, an OAuth Bearer AI client or a
  restricted Application Password on an Administrator could send
  `DELETE /wp/v2/users/<id>?force=true&reassign=<ai id>`, directly or
  in `/batch/v1`, to delete human admins and move their content to the
  AI account. `check_app_password_management()` now refuses a delete
  of any user other than the caller (every route, body and query `id`
  is checked, in any case, encoded or with a trailing line break),
  through the same `ai_site_connector_block_app_password_management`
  filter path as R14/R15/R21. The must-use site guard returns the same
  403 (#598).

### Fixed

- R49UX-01: the audit Retention card and **Prune now** no longer
  claim pruning runs when the `ai_site_connector_log_skip_prune`
  filter skips it (#599).
- R49UX-02: the retention lock missed a filter that returns the stored
  value, and saving a retention a filter overrides reported success. A
  pass-through, capping or flooring filter still leaves the form
  editable (#599).
- Block outlines (`wp_list_blocks`, `wp_get_blocks`) that stopped at
  the depth limit reported `truncated: false`; they now report
  `truncated: true` and still list later siblings (#594, closes #590).
- Export bundle `media-seo-audit.json` kept only the first page's
  `offloaded` count; it now sums every page (#593, closes #589).
- Example stdio MCP bridge: responses are checked against the JSON-RPC
  2.0 envelope (version, matching id, exactly one of result or error,
  error object types) before they are forwarded, so a malformed or
  mismatched reply is no longer reported as a successful catalog or
  tool result. The bridge is not part of the plugin ZIP (#592, closes
  #591).

### Changed

- CI: R49QA-01: CI runs for pushes to `main` are keyed by commit SHA,
  so a later merge can no longer cancel a tagged release commit's
  pending CI run and block the publish. PR runs still share one group
  per PR (#597).

### Internal

- The runtime smoke harness sets `DISABLE_WP_CRON` in its disposable
  site, so an overlapping cron request can no longer change rows during
  read-only database fingerprint checks (#596, closes #595).
- New tests: delete-user cases in `tests/phpunit/test-security-r15sec.php`,
  `tests/phpunit/test-site-guard-limits.php` and
  `tests/integration/test-security-r15sec.php` (#598); new
  `tests/phpunit/test-admin-r49ux.php` and the `audit-pruning-off`
  admin snapshot (#599); depth-truncation cases in
  `tests/phpunit/test-mcp-block-paths.php` (#594); new
  `tests/phpunit/test-export-bundle-offloaded.php` (#593); envelope
  cases in `examples/mcp-server/tests/bridge.test.mjs` (#592);
  `test_main_push_runs_never_share_a_concurrency_group` in
  `tests/ci/test_ci_workflow.py` (#597).
- The .pot is regenerated for the new strings (#598, #599).

## [0.61.0] - 2026-12-26

Minor: the round 48 release after v0.60.0 (#582, #583, #584, #585),
plus one MCP bridge follow-up (#586). Restricted Application Passwords
can no longer change plugins through `/wp/v2/plugins`, matching the
site guard. The redirect tools refuse core's `/login`, `/login.php`,
`/wp-login`, `/admin` and `/dashboard` shortcuts as sources. The audit
digest subject date uses the site timezone, and its omitted-events
notice has plural forms. The example stdio MCP bridge no longer copies
remote error bodies into protocol errors. No routes, tools, commands,
settings, filters or permissions are added or removed. Read **Upgrade
notes** before updating.

### Upgrade notes

- No routes, tools, commands, settings, filters or permissions are
  added or removed.
- Application Passwords that carry restrictions (`expires_at`,
  `scopes`, `ip_allowlist` or `blog_ids`) are now refused when they
  install, activate, deactivate or delete plugins through
  `/wp/v2/plugins`, whatever their app id, not only AI clients.
  Unrestricted Application Passwords are not affected. The
  `ai_site_connector_allow_ai_plugin_management` filter still opts
  other plugins in; the connector itself stays protected either way.
  The refusal message now says "AI clients and restricted Application
  Passwords ..." (#583).
- Redirects: `/login`, `/login.php`, `/wp-login`, `/admin` and
  `/dashboard` are refused as redirect sources (error code
  `asc_redirect_protected_source`) under the domain root, the home path
  and the site path, ignoring case, a trailing slash and any query
  string. This applies to REST `/redirects`, MCP `wp_create_redirect`
  and Abilities. Longer paths such as `/admin/old-page` or
  `/login-help` are still allowed. Existing stored redirects are not
  changed (#584).
- Audit digest email: the subject date now uses the site timezone
  instead of UTC, matching the times in the body. Mail filters keyed on
  the subject date may see a different day for sites far from UTC
  (#582).

### Security

- R48SEC-01: restricted non-AI Application Passwords could install,
  activate, deactivate and delete plugins through `/wp/v2/plugins`.
  `require_no_connector_plugin_change()` now also refuses when the
  current Application Password has restrictions, matching the site
  guard mu-plugin, the settings guard and Application Password
  management (#583).
- R48SEC-02: an AI client with `manage_redirects` could store a rule
  for core's `/login`, `/admin` or `/dashboard` shortcuts that fired
  before WordPress's own redirect and sent people who type site/login
  to another host. These exact paths are now refused as sources
  (#584).
- Example stdio MCP bridge: non-2xx HTTP responses no longer copy the
  remote JSON body into the MCP protocol error. The status code is
  kept with a fixed message. The bridge is not part of the plugin ZIP
  (#586, refs #559).

### Fixed

- R48QA-01 / R48UX-01: the audit digest subject date was built in UTC
  while the body used the site timezone, so it could be a day off. It
  now uses `wp_date()` (#582).
- R48UX-02: the digest's "older events are not listed" notice now uses
  plural forms ("1 older event is not listed") and localised numbers
  (#582).

### Changed

- CI: R48QA-02: the weekly Node.js runtime drift check
  (`bin/check-node-runtime.py`) also checks mcp-remote's own
  `engines.node`, tests the documented Node.js against the full engines
  range (disjoint and exclusive ranges now fail), reads `README.md`,
  and names the files to update in each drift message (#585).

### Internal

- New tests: subject-date and plural-notice cases in
  `tests/phpunit/test-audit-digest-compose.php` (#582); restricted
  Application Password plugin cases in
  `tests/phpunit/test-security-r34sec.php`,
  `tests/phpunit/test-security-r35sec.php` and
  `tests/integration/test-security-r35sec.php` (#583); new
  `tests/phpunit/test-class-redirects.php` and two refusal cases in
  `tests/integration/test-redirects.php` (#584); new cases and a
  fixture in `tests/ci/test_check_node_runtime.py` (#585); 503, 429
  and 401 error-body cases in
  `examples/mcp-server/tests/bridge.test.mjs` (#586).
- The .pot is regenerated for the new and changed strings (#582,
  #583).

## [0.60.0] - 2026-12-26

Minor: the round 47 release after v0.59.0 (#577, #578, #579). The
audit digest email shows each event's summary, shows times in the site
timezone and names it, and has all its text translatable. WP-CLI
`create-user` without `--email` names the default address and the
`--email` option when that default is refused on a dotless or long
host. The weekly dependency-drift workflow now checks the documented
Node.js runtime against the npm registry. No routes, tools, commands,
settings, filters or permissions are added or removed. Read **Upgrade
notes** before updating.

### Upgrade notes

- No routes, tools, commands, settings, filters or permissions are
  added or removed.
- Audit digest email: event times are now shown in the site timezone,
  and the header names that zone ("Times are in the site timezone
  (...)"), instead of unlabelled UTC. Anyone who reads or parses digest
  times as UTC should expect local times. Rows that record only a
  summary now show that summary instead of an empty description, and
  the plain-text body no longer says `day(s)` (#578).
- Audit digest email: the heading, group headings, `View full log:`,
  the `[TEST]` subject prefix and the other visible strings are now
  translatable, so on a translated site the digest and a test digest's
  subject can appear in the site language. Mail filters that match the
  English `[TEST]` prefix may need updating on translated sites (#578).
- WP-CLI `wp ai-connector create-user` without `--email`: when the
  derived default address is refused because the host has no dot (such
  as `localhost`) or the address is over 100 characters, the error now
  names the default address and says to choose another with
  `--email=<address>`. Error codes and the default address are
  unchanged; an explicit invalid `--email` keeps the original message
  (#577).

### Fixed

- R47UX-01: audit digest rows that record only a `summary` (refused AI
  credential requests, permission changes and others) showed an empty
  description (`action — `). Each row now uses `summary` when set and
  otherwise `message`, the same fallback the Audit tab and the webhook
  use (#578).
- R47UX-02: the audit digest email mixed translated and hard-coded
  English. The heading, test-send banner, empty-window line, group
  headings, `… +N more`, `View full log:` and the `[TEST]` subject
  prefix now go through the translation functions, and the plain-text
  body reuses the same strings (#578).
- R47UX-03: audit digest times were shown in UTC with no label. They
  now use the site timezone, and the header names it, matching the
  Audit tab (#578).
- R47QA-01: WP-CLI `create-user` without `--email` on a dotless host
  (wp-env, Docker `localhost`) or a long host gave a generic invalid or
  too-long email refusal that never mentioned `--email`. The refusal
  now names the default address and the option. The `--email` synopsis
  mentions both cases (#577).

### Changed

- CI: R47QA-02: the weekly dependency-drift workflow has a new
  `node-runtime-latest` job that runs `bin/check-node-runtime.py
  --network` on Node 22, so the documented Node.js runtime is checked
  against the latest `mcp-remote` and MCP SDK on the npm registry. The
  drift issue lists the result and stays open until it passes. The
  check is documented in `CONTRIBUTING.md` (#579).

### Internal

- New tests: four cases in
  `tests/phpunit/test-cli-create-user-default-email-561.php` (#577);
  summary, translation, subject-prefix and timezone cases in
  `tests/phpunit/test-audit-digest-compose.php` (#578);
  `DriftWorkflowTest` cases in `tests/ci/test_dependency_lock.py`
  (#579).
- The .pot is regenerated for the new and changed strings (#577,
  #578).

## [0.59.0] - 2026-12-26

Minor: the round 46 release after v0.58.0 (#567, #568, #570, #571,
#572, #573). The link scanner reads an `href` past a `>` inside a
quoted attribute and ignores anchors inside HTML comments. WP-CLI
`create-user` gives each login its own default email, so a second
login no longer fails without `--email`. The desktop MCP setup names
Node.js 22 LTS, the Get Started checklist asks for a signed-in check,
the Updates card says why an administrator cannot update plugins, and
the example stdio bridge reports a malformed tool catalog as an error.
No routes, tools, commands, settings, filters or permissions are added
or removed. Read **Upgrade notes** before updating.

### Upgrade notes

- No routes, tools, commands, settings, filters or permissions are
  added or removed.
- WP-CLI `wp ai-connector create-user` without `--email`: the
  `ai-agent` login (or no login) still defaults to `ai-agent@<host>`.
  Any other login now defaults to the plus address
  `ai-agent+<login>@<host>` (characters outside `a-z0-9._-` become
  `-`), in the same `ai-agent` mailbox, instead of `ai-agent@<host>`
  for every login. Scripts that relied on the old shared address
  should pass `--email`. An address that is already in use is still
  refused (error code `email_exists`), now with a hint to choose
  another address with `--email=<address>` (#570).
- Broken-link scans (REST, MCP and WP-CLI share the parser) can report
  links they missed before, where a quoted attribute such as
  `title="2 > 1"` came before the `href`, and no longer report anchors
  inside HTML comments (#568).
- Desktop MCP setup (Claude Desktop, Cursor / VS Code hints and the
  Docs tab) now asks for Node.js 22 LTS or later instead of "Node
  18+": the unpinned `npx -y mcp-remote` the generated configs run
  crashes at load on Node 18. Machines still on Node 18 need a newer
  Node for those configs. The direct Claude Code HTTP transport needs
  no Node, and the in-tree stdio bridge still declares `>=18` (#571).

### Fixed

- Link scanner: `AI_Site_Connector_Link_Scanner::extract_links()`
  matched anchors with `/<a\b[^>]*>/i`, which stopped at the first `>`
  even inside a quoted attribute (hiding the `href`) and ran over HTML
  comments. A forward-only tokenizer now skips comments (including
  `<!-->`, `<!--->` and an unterminated comment), steps over every tag
  as a unit, ends a tag at the first `>` outside a quoted value and
  reads the first real `href` attribute (not `data-href`). Scanning
  stays linear and needs no DOM or libxml (#568).
- WP-CLI `create-user`: a second login without `--email` failed with
  "A user with that email address already exists." and no hint. Each
  login now gets its own default address, and the refusal names the
  address and the `--email` option (#570).
- R46UX-01: the Overview Updates card told an administrator who could
  not update plugins that only administrators can. It now names the
  cause: file changes disabled by `DISALLOW_FILE_MODS` or a
  `file_mod_allowed` filter (update through deployment), a multisite
  sub-site (ask a network administrator), or a role without
  `update_plugins`. The withdrawn-release advice follows the same
  causes (#573).
- Get Started step 5 suggested calling `/tools` or `/health`, but
  `/health` answers anonymous requests, so the step kept waiting. The
  hint now says to put the connection pack in the AI tool's private
  configuration, not the chat, then ask the assistant to call
  `wp_whoami` or `GET /me/capabilities` and confirm the AI user's
  login. The completion rule is unchanged (#572).
- Connection hints and the Docs tab said "Node 18+" for the desktop
  `mcp-remote` configs; they now say Node.js 22 LTS or later (#571).
- Example stdio bridge (`examples/mcp-server`, not in the plugin ZIP):
  a maintenance or proxy HTML page was reported as a successful, empty
  tool catalog. A non-JSON reply or a `tools/list` result without a
  `tools` array now returns JSON-RPC error `-32603` without echoing
  the remote body or credentials. A valid empty `tools` array is still
  a successful empty catalog (#567).

### Changed

- CI: `bin/check-node-runtime.py` checks the Node.js requirement of
  `mcp-remote` and the bridge SDK against fixtures, and against the npm
  registry with `--network` (#571).

### Internal

- New tests: `tests/phpunit/test-cli-create-user-default-email-561.php`
  and a WP-CLI block in `tests/runtime-smoke.sh` (#570);
  `tests/phpunit/test-node-runtime-560.php` and
  `tests/ci/test_check_node_runtime.py` with fixtures (#571);
  extraction, timing and scan-level cases in
  `tests/integration/test-link-scanner.php` (#568);
  `tests/integration/test-onboarding-signed-in.php` and a copy test in
  `tests/phpunit/test-class-onboarding.php` (#572); six cases in
  `tests/phpunit/test-admin-asc24-admin.php` (#573); six bridge cases in
  `examples/mcp-server/tests/bridge.test.mjs` (#567).
- The `docs.html`, `notice-pack.html` and `onboarding.html` admin
  snapshots are updated (#571, #572), and the README checklist preview
  `assets/brand/setup-checklist.png` is re-rendered (#572).
  `docs/OPERATOR_REFERENCE.md` and `examples/mcp-server/README.md` are
  updated (#567, #570, #571). The .pot is regenerated for the new and
  changed strings (#570, #571, #572, #573).

## [0.58.0] - 2026-12-26

Minor: the round 45 lane release after v0.57.0 (#555, #556). AI
clients and restricted Application Passwords can no longer open user
registration, change image sizes or set any option outside the settings
allowlist through XML-RPC `wp.setOptions`, with the connector or the
must-use site guard. The Audit Log Action filter is a list of recorded
action names, and a reversed date range is flagged instead of only
showing "No events match". No routes, tools, commands, settings,
filters or permissions are added or removed. Read **Upgrade notes**
before updating.

### Upgrade notes

- No routes, tools, commands, settings, filters or permissions are
  added or removed.
- XML-RPC `wp.setOptions`: when the caller is an AI client (AI
  Application Password or OAuth Bearer AI client) or a restricted
  Application Password, every option the call would write must map to
  a name in `ai_site_connector_ai_settings_allowlist` (`blog_title` to
  `title`, `blog_tagline` to `description`, `time_zone` to `timezone`;
  `date_format`, `time_format`, `default_comment_status` and
  `default_ping_status` map to themselves). `users_can_register` is
  always refused, and image sizes or any option added through
  `xmlrpc_blog_options` have no REST name, so they are refused too. A
  refused call writes nothing (no partial update), returns IXR fault
  403 and logs an `ai_credential_blocked` audit row (tool `xmlrpc`,
  reason `site_settings`). Ordinary passwords and calls that set only
  allowed names are unchanged (#556).
- Site guard: `mu-plugin/site-guard.php` is now Version 8, so
  installed copies refresh. Where the connector is not running it
  applies the same `wp.setOptions` rule to the client it recorded as
  AI or restricted, without an audit row (#556).
- Audit Log: the Action filter is now a select of recorded action
  names instead of a free-text box. Bookmarked links with a
  `filter_action` value that is not in the log (such as the kill-switch
  notice's `filter_action=connector_disabled`) still work and keep that
  value selected (#555).

### Security

- R45SEC-01: core's `wp_setOptions()` checks only `manage_options`,
  writes every option its `blog_options` does not mark read-only
  (including `users_can_register` and the image sizes) and fires no
  `xmlrpc_call` action, so the R44SEC-01 settings allowlist never saw
  it. A new `xmlrpc_methods` filter in `includes/class-permissions.php`
  sends `wp.setOptions` through `xmlrpc_set_options()`, which runs the
  original callback under a `pre_update_option` watch and decides at
  the first write, after core has signed the caller in. The site guard
  carries a self-contained copy of the rule (#556).

### Fixed

- R45UX-01: the Audit Log Action filter needed the exact action name,
  and partial text showed no events. It is now a select built from the
  new `AI_Site_Connector_Audit_Log::distinct_actions()` (same 1000 cap
  as `distinct_tools()`), matching the Tool filter beside it. The old
  `e.g. cache_purged` placeholder string is removed (#555).
- R45UX-02: a Since date later than Until silently showed "No events
  match". Both date inputs now get `aria-invalid="true"` and an inline
  "Since is later than Until, so no event can match. Swap the two
  dates." message, and the empty table row says why (#555).

### Changed

- CI: the release ZIP size budget in `tests/package-smoke.sh` rises
  from 640 KiB (655,360 bytes) to 768 KiB (786,432 bytes) (#557).

### Internal

- `docs/SECURITY_MODEL.md` adds "User registration and other settings
  over XML-RPC". New tests: `tests/phpunit/test-security-r45sec.php`
  (12 tests), 7 more in `tests/phpunit/test-site-guard-limits.php`,
  and `tests/integration/test-security-r45sec.php` against core's real
  `wp_xmlrpc_server` (#556). `tests/phpunit/test-admin-r45ux.php` and
  two `tests/integration/test-admin-audit-tab.php` cases; the
  `audit.html` and `audit-filtered.html` admin snapshots are
  regenerated (#555). The .pot is regenerated for the new and removed
  strings (#555, #556).
- Dependencies: `shivammathur/setup-php` 2.40.0 to 2.41.0 (#500),
  `softprops/action-gh-release` 3.0.6 to 3.1.0 (#501) and
  `phpstan/phpstan` 2.4.0 to 2.4.1 (dev, #502).

## [0.57.0] - 2026-12-26

Minor: the round 45 release after v0.56.0 (#553, #554). The MCP tools
`wp_create_post` and `wp_list_posts` refuse a negative or zero category
or tag id instead of turning `-5` into term 5, and WP-CLI
`media-sideload --post-id` takes digits only instead of attaching the
upload to post 1000 for `1e3`. No routes, tools, commands, settings,
filters or permissions are added or removed. Read **Upgrade notes**
before updating.

### Upgrade notes

- No routes, tools, commands, settings, filters or permissions are
  added or removed.
- MCP `wp_create_post` and `wp_list_posts`: every `categories` and
  `tags` item must be at least 1. A negative or zero id (`-5`, `"-5"`,
  `0`, `"0"`, `-5.0`) now fails with `asc_invalid_arguments` (for
  example `categories[0] must be >= 1`) instead of being turned into
  term 5 and assigned to the new post or used as the list filter
  (#553).
- WP-CLI `media-sideload --post-id`: `0` or an empty value still
  leaves the upload unattached, digits and non-negative ints (such as
  a `wp-cli.yml` default) pass through, and anything else (`1e3`,
  `12abc`, `12.9`, `-5`, `' 12'`, a bare `--post-id`) now stops with
  `--post-id must be a post ID (0 or empty leaves the upload
  unattached).` before the sideload runs, instead of attaching the
  upload to post 1000 or 12 and, with `--set-featured-image` or
  `--seo-social-image`, replacing that post's image (#554).

### Fixed

- R45API-01: the shared `$terms` items schema in
  `includes/class-mcp-server.php` had no minimum, and
  `create_post_body()` and `list_query()` ran `absint()` over the ids,
  so `-5` became term 5. The schema now sets `'minimum' => 1` and both
  mappers use `intval`, so a value that skips validation keeps its sign
  and never maps to a different term. `featured_media` and `author`
  already had a minimum and are unchanged (#553).
- R45QA-01: `media_sideload()` in `includes/class-wp-cli.php`
  `(int)`-cast `--post-id`. It now uses the same `ctype_digit` check as
  `update-content --featured-image` from #547, finishing R44API-02
  (#554).

### Internal

- `tests/phpunit/test-class-mcp-server.php` adds
  `test_negative_or_zero_term_ids_are_refused_not_remapped` and
  `test_term_id_mapping_never_flips_a_sign` (#553).
  `tests/phpunit/test-cli-positional-ids-r44api02.php` adds
  `test_media_sideload_post_id_takes_digits_only` (#554). No tool
  descriptions, translatable strings or admin HTML changed, so
  `docs/FEATURES.md`, the .pot strings and the admin snapshots are
  unchanged.

## [0.56.0] - 2026-12-26

Minor: the round 44 release after v0.55.0 (#546, #547, #548, #549,
#550). AI clients and restricted Application Passwords can no longer
point the site address or admin email elsewhere, or set a setting
outside an allowlist, through core's `/wp/v2/settings`, with the
connector or the must-use site guard. Media metadata items and six
WP-CLI write commands refuse an id that is not a whole number instead
of acting on a different object, and a non-string media field value
instead of clearing it. One filter is added; no routes, tools or
settings change. Read **Upgrade notes** before updating.

### Upgrade notes

- No routes, tools, commands, settings or permissions are added or
  removed. One filter is added:
  `ai_site_connector_ai_settings_allowlist` (#549).
- Core settings (`/wp/v2/settings`, also as a `/batch/v1`
  sub-request): for an AI client (AI credential or OAuth Bearer AI
  client) or an Application Password with an expiry, route scopes, an
  IP allowlist or a site allowlist, a non-read request that sets `url`
  (`siteurl`), `email` (`admin_email`) or any registered REST setting
  outside the allowlist (`title`, `description`, `timezone`,
  `date_format`, `time_format`, `start_of_week`, `language`,
  `use_smilies`, `default_category`, `default_post_format`,
  `posts_per_page`, `show_on_front`, `page_on_front`,
  `page_for_posts`, `default_ping_status`, `default_comment_status`,
  `site_logo`, `site_icon`) now returns 403
  `ai_site_connector_settings_protected` (reason `site_settings`,
  refused names in `fields`) with an `ai_credential_blocked` audit
  row. Reading settings is unchanged. Use the new filter to change the
  allowlist; `url` and `email` stay refused whatever it returns, so
  change them from wp-admin or WP-CLI. Cookie sessions, WP-CLI and
  unrestricted human Application Passwords are unaffected (#549).
- Must-use site guard (version 7, resyncs on its own): applies the same
  settings rule where the connector is not running, without an audit
  row (#549).
- Media metadata items (`/media/metadata` over REST, `update-media
  --items-file` over WP-CLI): an `attachment_id` that is not an int, a
  digit-only string or a whole float (`'1e3'`, `'12.9'`, `12.9`) now
  gets a per-item `attachment_id must be a positive integer.` error
  instead of updating attachment 1000 or 12. `alt_text`, `title`,
  `caption` and `description` must be strings: `false`, `null` or a
  number now gets a per-item error (`alt_text must be a string.`)
  instead of clearing or rewriting the field. Over REST the `items`
  arg now declares `required: [attachment_id]` and string fields, so a
  missing id or a wrong-typed field returns 400 from WordPress's
  argument validation (`rest_invalid_param`) (#548).
- WP-CLI `update-content`, `redirect-delete`, `update-media`,
  `rollback-content`, `trash-content` and `list-snapshots` refuse a
  positional id that is not a positive integer (`1e3`, `12abc`,
  `12.9`, `-5`, `0`) with `<label> must be a positive integer.`
  instead of acting on object 1000 or 12. `update-content
  --featured-image` takes digits only (`0` still removes the image)
  (#547).

### Added

- Filter `ai_site_connector_ai_settings_allowlist` (array of REST
  setting names) for the core settings an AI client may change (#549).

### Changed

- R44UX-01: the Permissions tab's "apply everywhere" switch
  (`ai_site_connector_switches_cover_core`) description says that, with
  an OAuth authorization server configured, signed-in OAuth Bearer AI
  clients are held to the same rules on core REST routes, and that
  unticking it lets them keep writing through `/wp/v2/*` while the
  connector is disabled or read-only. XML-RPC stays tied to Application
  Passwords. No behaviour change (#546).
- R44UX-02: the webhook secret length hints and the API Explorer
  query-length error use `_n()` plural forms; English output is
  unchanged (#550).

### Fixed

- R44API-01: `plan_metadata_item()` parsed `attachment_id` with `is_numeric()` plus `(int)`, so `'1e3'` targeted attachment 1000 and `'12.9'` attachment 12, and `is_scalar()` let `alt_text: false` clear the alt text. It now uses `AI_Site_Connector_Content_Batch::post_id()` (made public; only its visibility changed) and requires string field values. The REST `/media/metadata` `items` schema declares `required: [attachment_id]` and string fields; `attachment_id` stays untyped there so WordPress does not coerce `'1e3'` first (#548).
- R44API-02: six WP-CLI write commands cast their positional id with `(int)`, so `1e3` acted on object 1000 and `12abc` or `12.9` on object 12. They now use the trait's `positional_id()`, which refuses anything but a positive integer before the service runs (#547).

### Security

- R44SEC-01: core's settings controller calls `update_option()` directly, so an AI client on an Administrator could set `url` to another host (the login form and wp-admin redirects would then send human admins' passwords there) or change `admin_email` without the confirmation email. The new `site_settings_fields()` and `require_no_site_settings_change()` in `AI_Site_Connector_Permissions`, run from `maybe_enforce_app_password_extras()`, refuse such writes for AI clients and restricted Application Passwords (route matched in any case, URL-decoded, with a trailing slash or line break, and in `/batch/v1` sub-requests). Setting names come from `get_registered_settings()`; without it every non-`_` param counts (fail closed). The must-use site guard's new `ai_site_connector_site_guard_settings_request()` applies the same rule where the connector does not run; guard version 6 to 7. `docs/SECURITY_MODEL.md` has a new "Site address and admin email" paragraph (#549).

### Internal

- `tests/phpunit/test-security-r44sec.php` (`SecurityR44SecTest`) and two `SiteGuardLimitsTest` cases cover the settings rule (#549). `tests/phpunit/test-cli-positional-ids-r44api02.php` covers the WP-CLI ids (#547). `tests/phpunit/test-class-media.php` and a new `tests/integration/test-media-tools.php` case cover media metadata items; `tests/phpunit/fixtures/rest-routes-snapshot.json` is regenerated (#548). `tests/phpunit/test-permissions-core-switch-copy-r44ux.php` and `tests/phpunit/test-admin-plurals-r44ux02.php` cover the copy and plural forms; `languages/ai-site-connector.pot` and the Permissions admin snapshot are regenerated (#546, #549, #550).
- `tests/ci/test_package_size.py` and `tests/ci/test_package_versions.py` update one fixture ZIP entry with Info-ZIP `zip` instead of rewriting the archive with Python zlib, which undid the zopfli pass and tripped the size budget before the check under test (#548).

## [0.55.0] - 2026-12-26

Minor: the round 43 release after v0.54.0 (#542, #543). Batch content
update items refuse an `expected_modified_gmt` guard that is not a
string, which was silently dropped so the item ran unguarded, and a
`post_id` that is not a whole number. The REST route now type-checks
item fields. The audit log's Tool filter lists every recorded tool and
keeps an applied filter selected. No routes, tools or settings change.
Read **Upgrade notes** before updating.

### Upgrade notes

- No routes, tools, commands, settings, filters or permissions are
  added or removed (#542, #543).
- Batch content update items (`/content/batch-update` over REST and
  WP-CLI; MCP already type-checked them): an
  `expected_modified_gmt` that is present, not null and not a string
  (`false`, `true`, a number, a list or an object) now returns 400
  instead of running the item with no concurrency check. A `post_id`
  that is not an int, a digit-only string or a whole float (`'12.9'`,
  `'1e3'`, `' 12'`, `'-4'`, `'+7'`, `12.9`, `true`) now returns 400
  `asc_batch_items` (`items[N].post_id must be a positive integer.`)
  instead of targeting post 12 or 1000. A `null` or `''` guard still
  means no guard (#543).
- The REST `items` arg of `/content/batch-update` now declares
  `required: [post_id, changes]`, `changes` as an object and
  `expected_modified_gmt` as a string or null, matching the MCP schema.
  A missing `post_id` or `changes` and non-object `changes` were
  already refused, but over REST that 400 and a wrong-typed guard's may
  now come from WordPress's own argument validation
  (`rest_invalid_param`) rather than `asc_batch_items` (#543).

### Fixed

- R43QA-01: `Content_Batch::normalise()` turned a non-string `expected_modified_gmt` into `''` (no guard), so the dry run and apply ran without a concurrency check over REST and WP-CLI, and `is_numeric()` plus `(int)` let `'12.9'` target post 12 and `'1e3'` post 1000. It now refuses a non-string guard, and the new private `post_id()` helper accepts only an int, a digit-only string or a whole float (JSON `12.0`). The REST `items` schema declares `required: [post_id, changes]`, `changes: object` and `expected_modified_gmt: [string, null]`; `post_id` stays untyped there so WordPress does not coerce `'1e3'` before `normalise()` checks it, and unknown keys are still refused by `normalise()` (R41API-01) (#543).
- R43UX-01: the audit log's Tool filter dropdown capped `distinct_tools()` at 50 slugs, so tools late in the alphabet (`wp_update_post`, `wp_upload_media`, `wp_whoami` and others) were missing. The cap is now 1000. A `filter_tool` in effect that is not among the recorded tools (from a bookmark, a shared link or a pruned log) is added and sorted in by the new `audit_tool_choices()`, so it shows as selected instead of "(any)" and pressing Filter again keeps it (#542).

### Internal

- `tests/phpunit/test-admin-r43ux.php` (`AdminR43UxTest`) covers the Tool filter cap and choices (#542). `test_batch_items_refuse_a_wrong_typed_guard_or_post_id` and a REST integration test in `tests/integration/test-extension-tools.php` cover the batch item checks; `tests/phpunit/fixtures/rest-routes-snapshot.json` is regenerated for the new args (#543).

## [0.54.0] - 2026-12-26

Minor: the round 42 release after v0.53.0 (#536, #537, #538, #539).
On sites where the connector is not running, the must-use site guard
now holds OAuth Bearer AI clients to the AI credential rules.
`expected_modified_gmt` accepts the `modified_gmt` formats the read
tools return, so guarded edits no longer get a false 409. The revision
WordPress saves for an AI edit keeps the admin markup the edit left
unchanged. The release ZIP is recompressed with zopfli. No routes,
tools or settings change. Read **Upgrade notes** before updating.

### Upgrade notes

- No routes, tools, commands, settings, filters or permissions are
  added or removed (#536, #537, #538, #539).
- Must-use site guard (version 6, resyncs on its own): on sites where
  the connector is not running, an OAuth Bearer AI client (a signed-in
  user with a Bearer token, no Application Password and no cookie
  session, and a configured authorization server or the
  `ai_site_connector_is_bearer_ai_request` filter opting it in) is now
  held to the AI credential rules: no `unfiltered_html` or
  `unfiltered_upload` (kses filters what it saves), no plugin
  management through `/wp/v2/plugins`, and no Application Password,
  login password, email or role changes. Reads are unchanged. The
  existing `ai_site_connector_block_app_password_management` filter
  still applies (#537).
- `expected_modified_gmt` (`wp_update_content`, `wp_batch_update_content`
  items, `wp_edit_block`): the value is parsed as UTC and accepts the
  DB format, `Y-m-d\TH:i:s` (core REST / `wp_get_post`) and RFC 3339
  with `Z` or an offset (`wp_resolve_url`). An unparseable value now
  returns 400 `asc_invalid_param` (`param: expected_modified_gmt`)
  instead of 409 `asc_conflict` (#538).
- The release ZIP is recompressed with zopfli and `readme.txt` keeps
  only the five newest Upgrade Notice entries; the plugin's files and
  behaviour are unchanged (#539).

### Changed

- ZIP-BUDGET round 2: the release ZIP drops from 654,185 to 627,151
  bytes (99.8% to 95.7% of the unchanged 640 KiB budget) and the
  WordPress.org ZIP from 621,157 to 595,302 bytes. The build now
  recompresses every entry with zopfli (`advzip -z -4`, advancecomp):
  still standard deflate with the same files, names, times and modes,
  and still byte-reproducible. zopfli output differs between advancecomp
  releases (2.5 on Ubuntu 24.04, 2.6 on Homebrew), so the build only uses
  advancecomp 2.5: the one on PATH when it is 2.5, else one it builds once
  from the sha256-pinned upstream tarball (or `ASC_ADVZIP`). Release
  builds require it (`ASC_REQUIRE_ADVZIP=1`); a local build without it
  warns and keeps the plain `zip -9` archive. `readme.txt` keeps only the five newest
  Upgrade Notice entries (it kept every one since 0.15.0); the package
  smoke test fails when its Changelog or Upgrade Notice section has
  more than five. No PHP, asset or runtime file changes (#539).

### Fixed

- R42API-01: `Content_Update::update()` compared `expected_modified_gmt` byte for byte with the stored `post_modified_gmt`, so the value `wp_get_post` (core REST, `Y-m-d\TH:i:s`) or `wp_resolve_url` (`Y-m-d\TH:i:s\Z`) returns gave a false 409 `asc_conflict` on every guarded edit of an unchanged post. The new private `modified_conflict()` parses it with `parse_gmt()` and compares in the DB format after an exact-match check. For a new draft with a zero `post_modified_gmt`, both values core REST and `wp_resolve_url` derive are accepted (they differ across a DST change). Single updates, batch items and `wp_edit_block` share the guard; the batch plan token still binds the raw DB version (#538).
- R42QA-01: core saves the revision for an AI edit through `wp_insert_post()` with no ID, so `keep_unchanged_fields_for_ai()` treated it as a fresh insert and kses stripped the admin's `<iframe>` / `<script>` from the revision row while the post row kept them. An AI insert with post_type `revision` and a `post_parent` is now compared with the parent's stored row: each `AI_KSES_POST_FIELDS` value equal to the stored raw value keeps it, and post_content also goes through the unchanged-block helper. Changed content is still filtered; human sessions and non-revision inserts are untouched (#536).

### Security

- R42SEC-01: the must-use site guard recorded a client only from `wp_authenticate_application_password_errors`, so on a site where the connector is not running an OAuth Bearer AI client on an administrator or super admin kept `unfiltered_html` and could use core's `/wp/v2/plugins` writes, Application Password routes and login password, email and role changes. `ai_site_connector_site_guard_authenticated()` now falls back to the new `ai_site_connector_site_guard_bearer_client()`, which applies the connector's `is_bearer_ai_request()` rule (R21SEC-01, R25SEC-01) and checks authorization servers with the same issuer rule as `AI_Site_Connector_Discovery`. The record is decided on every read, not cached. Guard version 5 to 6; `docs/SECURITY_MODEL.md` describes the Bearer rule (#537).

### Internal

- `tests/multisite/site-guard.sh` installs a test-only fake OAuth server must-use plugin (`TEST_FAKE_BEARER_*` tokens) and checks the Bearer AI rules over real HTTP on a subsite without the connector (#537).
- CI and release workflows install advancecomp; the release `build` and `verify-published` jobs and the CI `package-smoke` job set `ASC_REQUIRE_ADVZIP=1`. `tests/ci/test_package_size.py` covers the five-entry readme rule (#539).

## [0.53.0] - 2026-12-26

Minor: the round 41 release after v0.52.0 (#530, #531, #532, #533).
Batch content update items refuse unknown fields instead of dropping
them, the Connection Test names the real Application Passwords
blocker, a per-user Application Passwords refusal marks the
Credentials User field, and AI edits of classic posts with many
different inline scripts are no longer quadratic. No routes, tools or
settings change. Read **Upgrade notes** before updating.

### Upgrade notes

- No routes, tools, commands, settings, filters or permissions are
  added or removed (#530, #531, #532, #533).
- `wp_batch_update_content` (REST, MCP and WP-CLI): an item key other
  than `post_id`, `changes` and `expected_modified_gmt` is now refused
  with `asc_batch_items` (`items[N]: unknown field(s) ...`) instead of
  being silently dropped; a `null` value still counts as not given.
  Over MCP the item schema declares `additionalProperties: false`, so
  the call is refused up front with `asc_invalid_arguments`. A client
  that sent extra item keys must remove them (#531).
- Translatable strings: the Connection Test labels "No — %s See
  Overview for the fix." and "No — %s See Credentials for the fix."
  are added and "No — blocked by Wordfence (see Overview for the
  fix)" is removed; `languages/ai-site-connector.pot` is regenerated
  (#532).

### Added

- R41UX-01: `AI_Site_Connector_Admin_Connection::app_passwords_unavailable_label()` builds the Connection Test "Application Passwords available" failure label: a blocker's own message first, then the plain-HTTP core cause from `AI_Site_Connector_Onboarding::plain_http_app_passwords_cause()`, then the generic text (#532).

### Changed

- R41API-01: `Content_Batch::normalise()` refuses unknown item keys (key names passed through `sanitize_key` in the message, as for media metadata items), and the `wp_batch_update_content` MCP item schema declares `additionalProperties: false`, extending the R16API-01 closed-schema approach to the nested item schema (#531).
- R41UX-02: the Credentials handler's own "limits of this Application Password cannot be saved" refusal uses the code `limits_save_failed` (as `create_for_user()` already does) instead of `app_passwords_unavailable`, and maps to no field. The text is unchanged (#530).
- R41QA-01: `AI_Site_Connector_Permissions::unfiltered_atoms()` keys stored runs by their bytes per first token, with distinct run lengths (longest first) and a per-size count of runs left; `keep_unchanged_markup_for_ai()` does one hash lookup per distinct length and skips kses for an empty gap between two kept runs. Same rule as before: the longest run wins and a run is kept no more often than it is stored (#533).
- Internal: unit tests in `tests/phpunit/test-creds-r41ux.php` (new), `test-creds-r19ux.php`, `test-class-extension-tools.php`, `test-mcp-asc16.php`, `test-admin-r39ux.php` and `test-security-r38sec-keep-markup.php` (two timing tests run in a separate process); integration cases in `tests/integration/test-creds-r41ux.php` (new) and `test-mcp-asc16.php` (#530, #531, #532, #533).

### Fixed

- R41API-01: a batch content update item with a mistyped key such as `expected_modified` lost its concurrency guard without a word, because unknown item keys were dropped (#531).
- R41UX-01: the Connection Test "Application Passwords available" row said "blocked by Wordfence" for every security-plugin blocker, AIOS included, and blamed a security plugin on plain-HTTP non-local sites where WordPress core turns Application Passwords off. It now matches Overview, Get Started and Credentials (#532).
- R41UX-02: Generate refused because Application Passwords are off for the chosen user (a Solid Security user-group rule or a core filter) only showed the page flash; the User select now gets `aria-invalid="true"` and the reason first in its description (#530).
- R41QA-01: saving a classic post holding many different inline scripts or styles through an AI credential was quadratic in the stored runs sharing a first token (20000 distinct `<script>` elements: 13.2 s before, 0.06 s after) (#533).

## [0.52.0] - 2026-12-25

Minor: the round 40 release after v0.51.0 (#527). An AI
edit of a media item's title or alt text no longer re-saves the
attachment's unchanged caption and description through kses, so a
human admin's iframes and scripts there are kept. No routes, tools or
settings change. Read **Upgrade notes** before updating.

### Upgrade notes

- No routes, tools, commands, settings, filters, permissions or
  translatable strings are added or removed (#527).
- Media edits by an AI credential (`wp_update_media_metadata` or core
  `POST /wp/v2/media/<id>`): a caption (`post_excerpt`) or description
  (`post_content`) the client leaves unchanged keeps its stored markup.
  A caption or description the client changes is still filtered by
  kses. Human Application Passwords and cookie sessions are unchanged
  (#527).

### Changed

- R40QA-01 / R40SEC-01: `AI_Site_Connector_Permissions` also registers `keep_unchanged_fields_for_ai()` on `wp_insert_attachment_data` (`PHP_INT_MAX`, 4 arguments), as the site guard has since R39SEC-01; the docblock names both filters. The callback is unchanged (#527).
- Internal: unit test `SecurityR38SecTest::test_keep_unchanged_fields_also_runs_for_attachments` in `tests/phpunit/test-security-r38sec.php`; integration case in `tests/integration/test-security-r38sec-review.php` renaming an attachment through `wp_update_media_metadata` and `POST /wp/v2/media/<id>` (#527).

### Fixed

- R40QA-01: an AI title-only or alt-text-only media update re-saved the stored caption and description through kses, silently stripping a human admin's iframes and scripts, because core runs `wp_insert_attachment_data` instead of `wp_insert_post_data` for attachments and the R38SEC-01 keep-unchanged-fields rule never ran for media (#527).

### Security

- R40SEC-01: same defect as R40QA-01. R38SEC-01 turns kses on for AI credentials but kept unchanged stored markup only for posts, not attachments; the connector now applies the rule to attachments too (#527).

## [0.51.0] - 2026-12-25

Minor: the round 39 release after v0.50.0 (#521, #522, #523, #524).
On network sites where the connector is not running, the must-use site
guard now also takes `unfiltered_html` and `unfiltered_upload` from AI
credentials, so kses filters what they save there too. AI edits of
classic posts with a large inline script, many comments or an
unterminated tag no longer spend seconds to minutes deciding which
stored markup to keep. The Application Passwords blocker notice names
the plugin that blocks, and a plain-HTTP site where WordPress refuses
Application Passwords is told the real fix. User creation measures
the email and display name as core stores them. No routes, tools or
settings change. Read **Upgrade notes** before updating.

### Upgrade notes

- No routes, tools, commands, settings, filters or permissions are
  added or removed (#521, #522, #523, #524).
- Must-use site guard (version 5, resyncs on its own): on sites where
  the connector is not running (for example another site of a
  network), an AI credential no longer holds `unfiltered_html` or
  `unfiltered_upload`, super admins included. Core's kses filters run
  on what it saves through REST and XML-RPC: `<script>` and `on*`
  handlers it writes are stripped. Post and attachment fields it
  submits unchanged keep their stored markup. Human Application
  Passwords and cookie sessions are unchanged. The existing filter
  `ai_site_connector_allow_ai_unfiltered_html` opts back in (#524).
- Creating an AI user (Setup Wizard or `wp ai-connector create-user`)
  refuses an email or display name that core's save filters would
  lengthen past its column, such as a 250-character display name
  containing `&`, with the existing `user_email_too_long` /
  `display_name_too_long` codes instead of a database error (#521).
- The Application Passwords blocker notice (Overview and Credentials)
  names AIOS or Solid Security on its button and documentation link
  when they are the blocker (it said Wordfence for all of them) (#523).
- On a plain-HTTP site where WordPress turns Application Passwords off,
  Credentials and Get Started step 1 name HTTPS, or for local
  development `WP_ENVIRONMENT_TYPE` `'local'` plus
  `AI_SITE_CONNECTOR_ALLOW_HTTP`, instead of the constant alone or the
  generic "check security plugins or filters" text. Step 1 now links
  to Credentials in that case even when `AI_SITE_CONNECTOR_ALLOW_HTTP`
  is defined (was Overview). The "Plain HTTP is allowed here" warning
  is no longer shown while core still refuses (#523).
- Translations: the blocker labels and the plain HTTP cause and fix
  strings are new or reworded; update translations from the
  regenerated `.pot` (#523).

### Added

- R39UX-01: blocker arrays from `AI_Site_Connector_Plugin::app_passwords_blocker()` carry `settings_label` and `doc_label`; `AI_Site_Connector_Admin_Page::render_app_passwords_blocker_notice()` prints them, with neutral wording when a blocker has none (#523).
- R39UX-02: `AI_Site_Connector_Plugin::app_passwords_off_over_plain_http()` (uses `wp_is_application_passwords_supported()`, with a fallback before WordPress 5.9) and the shared wording helpers `AI_Site_Connector_Onboarding::plain_http_app_passwords_cause()` and `plain_http_app_passwords_fix()` (#523).
- R39SEC-01: site guard function `ai_site_connector_site_guard_is_ai_credential()`, split out of the restricted check; the guard's authenticated-password record also stores whether it is an AI credential (#524).

### Changed

- R39SEC-01: `mu-plugin/site-guard.php` `Version` header is 5 (was 4) (#524).
- R39UX-02: `render_https_notice()` takes a third `$core_http_off` argument; the HTTPS error names `WP_ENVIRONMENT_TYPE` with the constant (#523).
- R39QA-01: `AI_Site_Connector_Permissions::unfiltered_atoms()` joins the stored content once and finds each run's end with one forward scan (`html_text_end()`); `kses_fragment()` runs once per distinct stored token; comment ends use one leftmost match. Results are unchanged (#522).
- R39QA-02: `AI_Site_Connector_User_Manager::length_error()` measures the value through the same core filter and unslash as `wp_insert_user()` (private `stored_value()`); error codes and messages are unchanged (#521).
- Internal: the multisite site guard job saves scripts as a super admin's AI and human Application Passwords through REST and XML-RPC, and its `php -S` router maps `/<site>/xmlrpc.php` to the root `xmlrpc.php` (#524).
- Internal: unit tests `tests/phpunit/test-security-r38sec-keep-markup.php`, `tests/phpunit/test-admin-r39ux.php`, new cases in `tests/phpunit/test-site-guard-limits.php`, `tests/phpunit/test-class-user-manager.php`, `tests/phpunit/test-class-onboarding.php` and `tests/phpunit/test-admin-https-copy-r15ux.php`; integration tests `tests/integration/test-user-manager-lengths.php` and new cases in `tests/integration/test-wordfence-blocker.php` (#521, #522, #523, #524).

### Fixed

- R39QA-01: an AI edit of a classic post with a large inline script, many comments or an unterminated tag rescanned the content quadratically while finding which stored markup to keep, taking seconds to minutes and timing out (#522).
- R39QA-02: a Setup Wizard or CLI email or display name at the length limit that contained `&` passed the check, grew to `&amp;` in core's save filters and failed with `db_insert_error` (#521).
- R39UX-01: the Application Passwords blocker notice said "Wordfence" on its button and link when the blocker was AIOS or Solid Security (#523).
- R39UX-02: on a plain-HTTP non-local site, Credentials and Get Started step 1 suggested `AI_SITE_CONNECTOR_ALLOW_HTTP` alone, or security plugins and filters, although core ignores the constant there (#523).

### Security

- R39SEC-01: R38SEC-01 applied only where the connector loads. On a network site without the connector, an AI credential on a super admin kept `unfiltered_html` / `unfiltered_upload`, so kses did not run on what it saved through REST or XML-RPC. The site guard now answers `do_not_allow` for those capabilities (`map_meta_cap`, last priority), turns kses on at `rest_pre_dispatch`, and keeps unchanged fields' stored markup through `wp_insert_post_data` and `wp_insert_attachment_data`. It does nothing where the connector is loaded (#524).

## [0.50.0] - 2026-12-25

Minor: the round 38 release after v0.49.0 (#515, #516, #517, #518).
AI clients on an Administrator lose `unfiltered_html` and
`unfiltered_upload`, so core's kses filters what they save, while
markup they leave untouched is kept. The must-use site guard refuses AI
plugin management on sites where the connector is not running. WP-CLI
`create-user` gets the wizard's email and display name length limits,
Get Started names the plain HTTP fix, and the Audit tab ties its locked
and consequence notes to their controls. No routes, tools or settings
change. Read **Upgrade notes** before updating.

### Upgrade notes

- No routes, tools, commands, settings or permissions are added or
  removed. One filter is new:
  `ai_site_connector_allow_ai_unfiltered_html` (#517).
- AI clients (AI credentials and OAuth Bearer AI clients) no longer
  hold `unfiltered_html` or `unfiltered_upload`, even on an
  Administrator or super admin. Core's kses filters now run on what
  they save through core REST (posts, pages, widgets, blocks), XML-RPC
  and the connector's content tools, as for an Author: `<script>`,
  `<iframe>` and `on*` handlers they write are stripped, and file types
  that need `unfiltered_upload` are refused. Fields, blocks and stored
  classic-content fragments the AI client leaves unchanged keep their
  stored markup, so a human admin's embeds survive an AI edit that
  never touched them. Cookie sessions, WP-CLI and other Application
  Passwords are unchanged. Return true from
  `ai_site_connector_allow_ai_unfiltered_html` (receives the capability
  and user ID) to restore the old behaviour (#517).
- Must-use site guard (version 4, resyncs on its own): on sites where
  the connector is not running (for example another site of a
  network), AI and restricted Application Passwords get 403
  `ai_site_connector_plugin_protected` for any non-read request to
  core's `/wp/v2/plugins` routes, batch sub-requests included.
  `ai_site_connector_allow_ai_plugin_management` opts other plugins
  back in, never the connector itself (#517).
- `wp ai-connector create-user`, and any other caller of the shared
  user creation, refuses an email over 100 characters or a display name
  over 250 with `user_email_too_long` / `display_name_too_long` instead
  of a database error (#515).
- Get Started step 1 on plain HTTP without `AI_SITE_CONNECTOR_ALLOW_HTTP`
  shows its own hint and an **Open Credentials** button (was Overview)
  (#518).
- Audit tab: new `id` and `aria-describedby` attributes on the V2-only
  checkbox, the constant-locked webhook secret, the retention input and
  Save button when a filter locks them, and the wipe-on-uninstall
  checkbox (#516).
- Translations: one Get Started string is new; update translations
  from the regenerated `.pot` (#518).

### Added

- R38SEC-01: filter `ai_site_connector_allow_ai_unfiltered_html` (bool, capability, user ID; default false) gives AI clients back `unfiltered_html` and `unfiltered_upload` (#517).
- R38UX-01: `AI_Site_Connector_Onboarding::connectivity_step()` builds the Get Started step 1 hint and CTA (#518).
- R38QA-01: `AI_Site_Connector_User_Manager::length_error()` holds the shared email and display name length check; `AI_Site_Connector_Admin_Wizard::length_error()` wraps it (#515).

### Changed

- R38SEC-02: `mu-plugin/site-guard.php` `Version` header is 4 (was 3) (#517).
- R38UX-01: Get Started step 1 on plain HTTP links to Credentials, where the HTTPS notice repeats the fix (#518).
- R38QA-01: the Setup Wizard no longer runs its own length pre-check; `create_user()` returns the codes and the wizard ties them to their fields as before (#515).
- Internal: `tests/integration/bootstrap.php` resets the Application Password resolver and re-runs `kses_init()` after each case (#517).
- Internal: unit tests `tests/phpunit/test-security-r38sec.php`, `tests/phpunit/test-admin-r38ux.php`, `tests/phpunit/test-cli-create-user-length-r38qa01.php`, new cases in `tests/phpunit/test-site-guard-limits.php`, `tests/phpunit/test-class-user-manager.php`, `tests/phpunit/test-class-onboarding.php`, `tests/phpunit/test-admin-r18ux.php` and `tests/phpunit/test-admin-wizard-r19ux.php`; integration tests `tests/integration/test-security-r38sec*.php` and new cases in `tests/integration/test-admin-audit-tab.php`; the `audit.html` and `audit-filtered.html` admin snapshots are updated (#515, #516, #517, #518).

### Fixed

- R38QA-01: `wp ai-connector create-user` skipped the wizard's email and display name length guard, so a too-long value failed in the database insert with a generic error (#515).
- R38UX-01: Get Started step 1 on plain HTTP showed the generic "connectivity checks failed" hint and linked to Overview, which shows the symptom but not the fix (#518).
- R38UX-02: Audit tab notes for the V2-only checkbox, the constant-locked webhook secret, the filter-locked retention controls and the wipe-on-uninstall checkbox were not announced with their controls (continues R21UX-04 / R24UX-04) (#516).

### Security

- R38SEC-01: an AI client on an Administrator kept `unfiltered_html`, so it could save `<script>` and `on*` handlers through core REST, XML-RPC or the connector's tools that would run in a human admin's browser. A `map_meta_cap` filter (last priority) now refuses the signed-in AI client's own `unfiltered_html` and `unfiltered_upload` checks, and kses is also turned on at `rest_pre_dispatch` for an AI client another auth plugin signed in early. Unchanged post fields, identical blocks and stored classic-content fragments (kept only as whole browser tags or elements) keep their stored markup (#517).
- R38SEC-02: on sites without the connector running, the must-use site guard did not refuse AI or restricted Application Passwords that install, activate, deactivate or delete plugins through `/wp/v2/plugins`. It now does, matched case-insensitively, URL-decoded and for batch sub-requests, independent of `ai_site_connector_block_app_password_management` (#517).

## [0.49.0] - 2026-12-25

Minor: the round 37 release after v0.48.0 (#509, #510, #511, #512).
The Setup Wizard's Email and Display name fields get the users-table
length limits and refuse a too-long value on the field, the Permissions
tab shows translated category names, the connection pack and cache
report notices stop skipping heading levels, and `wp_list_users` pages
stay stable when users share a display name. No routes, tools, settings
or permissions change. Read **Upgrade notes** before updating.

### Upgrade notes

- No routes, tools, commands, settings or permissions are added,
  removed or changed.
- `wp_list_users` (MCP) and `wp ai-site-connector list-users` now sort
  by `display_name` then user ID. Users who share a display name come
  back in ID order, and offset pages no longer repeat or skip them
  (#509).
- Setup Wizard: the Email input has `maxlength="100"` and the Display
  name input `maxlength="250"`, the `users` table column sizes. A longer
  value is refused before the user is created: the field is marked
  `aria-invalid="true"` with inline text ("The email address is too
  long. Use 100 characters or fewer." or "The display name is too long.
  Use 250 characters or fewer."), as well as the page-top notice (#511).
- Permissions tab: the Category column shows translated names (Read,
  Write, Admin, Destructive) instead of the raw slugs; Destructive is a
  warning badge. The slug stays in a `data-asc-category` attribute on
  the cell. Anything that scraped the slug text from the cell should
  read that attribute (#512).
- The connection pack notice title and the cache purge report title are
  `<h2>` (were `<h3>` and `<h4>`), and the per-format panel titles are
  `<h3>` (were `<h4>`). Custom CSS that targets `.asc-pack h4` needs
  updating (#510).
- Translations: three wizard strings and four category names are new;
  update translations from the regenerated `.pot` (#511, #512).

### Added

- R37UX-03: `AI_Site_Connector_Permissions::category_labels()` and `category_label()` map each permission category slug to a translated name; an unknown slug is returned unchanged (#512).
- R37UX-01: `AI_Site_Connector_Admin_Wizard::length_error()` and `display_error()` for the Setup Wizard's email and display name length refusals (#511).

### Changed

- R37UX-02: the connection pack and cache purge report notices use `<h2>` titles and `<h3>` format panel titles; `assets/admin.css` styles `.asc-pack h2, .asc-pack h3` (#510).
- R37UX-03: the Permissions tab Category column shows the translated category name, with Destructive as an `asc-badge asc-bad` badge, and keeps the slug in `data-asc-category` (#512).
- Internal: unit tests `tests/phpunit/test-mcp-read-tools-totals.php` (`test_user_list_order_has_an_id_tiebreak`), `tests/phpunit/test-admin-notice-headings-r37ux.php`, `tests/phpunit/test-permissions-category-r37ux.php`, new cases in `tests/phpunit/test-admin-wizard-r18.php` and `tests/phpunit/test-admin-wizard-r19ux.php`, and an integration paging-contract test for users who share a display name; the `notice-pack.html`, `notice-cache-report.html`, `wizard.html` and `permissions.html` admin snapshots are updated (#509, #510, #511, #512).

### Fixed

- R37API-01: `wp_list_users` (and WP-CLI `list-users`) sorted by `display_name` only, which is not unique, so offset pages could repeat or skip users who share a name. The order now breaks ties by user ID (#509).
- R37UX-01: the Setup Wizard Email and Display name fields had no length limit. `wp_insert_user()` checks neither length, so a too-long value failed in the database insert and was only reported in a page-top notice. The handler now refuses it before creating the user and ties the refusal to its field (#511).
- R37UX-02: the connection pack and cache purge report notices, shown under the page `<h1>`, jumped to `<h3>`/`<h4>`, so screen-reader heading navigation skipped levels (continues R5UX-13) (#510).
- R37UX-03: the Permissions tab Category column printed the raw English slugs while the rest of the row was translated (#512).

## [0.48.0] - 2026-12-25

Minor: the round 36 release after v0.47.0 (#506). The Setup Wizard's
Username field now has core's 60-character limit, and a refusal for a
too-long username is tied to the field. No routes, tools, settings or permissions change.
Read **Upgrade notes** before updating.

### Upgrade notes

- No routes, tools, commands, settings or permissions are added,
  removed or changed.
- Setup Wizard: the Username input has `maxlength="60"`, so browsers
  stop typing at 60 characters. If `wp_insert_user()` still refuses a
  login as too long (`user_login_too_long`), the field is marked
  `aria-invalid="true"` and its help starts with "The username is too
  long. Use 60 characters or fewer." The help text now reads "Use up to
  60 letters, numbers, dots, dashes, underscores or @." Translations of
  the old help strings need updating (#506).

### Changed

- R36UX-01: the Setup Wizard Username help text states the 60-character limit; the `.pot` has the changed and new strings (#506).
- Internal: unit tests `test_username_error_maps_user_login_too_long`, `test_too_long_username_is_kept_and_marked` and `test_username_field_has_core_maxlength` in `tests/phpunit/test-admin-wizard-r19ux.php`; the `wizard.html` admin snapshot is updated (#506).

### Fixed

- R36UX-01: the Setup Wizard Username field had no length limit, and the `user_login_too_long` refusal `wp_insert_user()` returns for a username over 60 characters was not tied to the field. `username_error()` now maps that code, so the field is marked invalid and explains the limit, through the same path as R19UX-04 (#506).

## [0.47.0] - 2026-12-25

Minor: the round 35 release after v0.46.0 (#499, #503). AI clients
(AI credentials and OAuth Bearer AI clients) can no longer install
plugins or activate, deactivate or delete any plugin through core's
`/wp/v2/plugins` routes; v0.46.0 only protected AI Site Connector
itself. A new filter opts other plugins back in. MCP `tools/list` now
marks the two tools that reach other hosts as open-world. Read
**Upgrade notes** before updating.

### Upgrade notes

- No routes, tools or commands are removed.
- AI clients: every non-read request (anything but GET, HEAD or
  OPTIONS) to core's `/wp/v2/plugins` or `/wp/v2/plugins/...` is
  refused with 403 `ai_site_connector_plugin_protected` and an
  `ai_credential_blocked` audit row: reason `plugin_management` for
  installs and other plugins, `connector_plugin_change` for AI Site
  Connector itself. This covers `POST /wp/v2/plugins` (install by slug,
  with `status=active` also activating) and `/batch/v1` sub-requests.
  Reads, cookie sessions and WP-CLI are unchanged. Return true from
  `ai_site_connector_allow_ai_plugin_management` (bool, route, method,
  params) to let AI clients manage other plugins under core's own
  capability checks; the connector stays protected either way (#499).
- MCP clients: `tools/list` sends `openWorldHint: true` for
  `wp_upload_media` and `wp_purge_cache`, and the tool-list signature
  changes, so clients see a changed tool list once. Clients that
  auto-approve closed-world tools may now ask before running these
  two (#503).

### Added

- R35SEC-01: filter `ai_site_connector_allow_ai_plugin_management` (bool, route, method, params) to let AI clients install, activate, deactivate or delete plugins other than AI Site Connector (#499).

### Changed

- R35API-01: the REST catalog `mcp` blocks of `upload_media` and `purge_cache` set `open_world`; `tool_definitions()` passes it through (default false, core `/wp/v2` proxy tools stay false), `descriptor_for()` sends it as `openWorldHint` and `list_signature()` includes it (#503).
- R35SEC-01: `docs/SECURITY_MODEL.md` "The connector itself" describes the wider plugin guard. The `.pot` has one new string (#499).
- Internal (CI): `tests/integration/test-security-r35sec.php` covers install, activate and delete refusals with an Administrator AI credential, the audit row, GET and cookie sessions, and the filter; `tests/integration/test-security-r34sec.php` now expects other-plugin and install requests to be refused and asserts reason `connector_plugin_change` for the connector cases (#499).
- Internal: unit tests `tests/phpunit/test-security-r35sec.php` and updated `tests/phpunit/test-security-r34sec.php` (#499); `MCPServerTest::test_every_tool_has_a_title_and_annotations` checks `openWorldHint` per tool (#503).

### Fixed

- R35API-01: MCP `tools/list` set `openWorldHint` false for every tool, including `wp_upload_media` (downloads any public http(s) URL) and `wp_purge_cache` (calls third-party purge APIs such as Cloudflare when configured) (#503).

### Security

- R35SEC-01: the v0.46.0 guard refused only changes to the connector's own `/wp/v2/plugins` entry. An AI client on an Administrator could still install a plugin from wordpress.org (`POST /wp/v2/plugins`, `status=active` also activates) or activate any installed plugin, for example one that runs supplied PHP, and use it to deactivate or unhook the connector. The REST AI-client gate now refuses every plugin install and status change or delete by AI clients by default (#499).

## [0.46.0] - 2026-12-25

Minor: the round 34 release after v0.45.0 (#494–#496). AI
clients (AI credentials and OAuth Bearer AI clients) can no longer
deactivate, update or delete AI Site Connector itself through core's
`/wp/v2/plugins` route. The R33SEC name and slug hiding from v0.45.0 now
applies to AI clients only, so WP-CLI `list-users` and `list-revisions`
show names, slugs and author URLs again, and user and revision listings
make one author lookup per user. The Setup Wizard role list and role
messages show translated role names, and the Site Health rollback
snapshot summary has plural forms. Read **Upgrade notes** before
updating.

### Upgrade notes

- No routes, tools or commands are removed.
- AI clients: every non-read request to core's `/wp/v2/plugins` that
  targets AI Site Connector itself (deactivate, update or delete, by
  path or by a `plugin` query or body parameter, including inside
  `/batch/v1`) is refused with 403 `ai_site_connector_plugin_protected`
  and an `ai_credential_blocked` audit row (reason
  `connector_plugin_change`). Reads, other plugins, cookie sessions and
  WP-CLI are unchanged (#496).
- WP-CLI and other non-AI callers: `list-users` and `list-revisions`
  (and `wp_list_users` / `wp_list_revisions` outside an AI request)
  return user names, slugs and author URLs again, and a `list-users`
  search runs over ID, slug and display name (never login or email).
  The v0.45.0 hiding still applies to AI clients (#496).

### Changed

- R34QA-01: the R33SEC name and slug rule in `wp_list_users` and `wp_list_revisions` applies only to AI requests; the WP-CLI `list-users --search` help is corrected (#496).
- R34SEC-01: `docs/SECURITY_MODEL.md` documents the connector-plugin guard ("The connector itself"). The `.pot` has one new string (#496).
- R34UX-02: the Site Health "Rollback snapshots" summary is built from two plural-aware clauses; the old msgid is replaced by two plural entries in the `.pot` (#494).
- Internal (CI): `tests/integration/test-security-r34sec.php` covers the plugin guard (PUT/POST/DELETE, a `plugin` body-param override, a tag-wrapped param, a `/batch/v1` sub-request) and non-AI user listings; `tests/integration/test-user-manager-r34ux.php` covers translated role names on real WordPress; two R33SEC cases in `tests/integration/test-user-pii-ai.php` now sign in as an AI client (#495, #496).
- Internal: unit tests `tests/phpunit/test-security-r34sec.php`, new cases in `tests/phpunit/test-class-wp-cli-tools.php`, `tests/phpunit/test-user-manager-roles.php` and `tests/phpunit/test-class-site-health.php`; the R33SEC unit tests sign in as an AI client; an identity `translate_user_role()` test stub (#494–#496).

### Fixed

- R34QA-01: since v0.45.0, WP-CLI `list-users` / `list-revisions --user=admin` and other non-AI callers lost user names, slugs and author URLs for users with no published posts (#496).
- R34QA-02: AI requests listing users or revisions ran up to two post-count queries per user per row. The public-author lookup is now memoized per user for the request and cleared on `clean_post_cache` (#496).
- R34UX-01: the Setup Wizard Role list, its `forbidden_role` / `forbidden_role_multisite` refusal messages and the Overview "Authenticated as" role showed English role names on a non-English site; AI Site Operator now uses the plugin text domain (#495).
- R34UX-02: the Site Health "Rollback snapshots" summary read "1 are stuck" and could not be pluralised in translation; the stuck clause is left out when there are none (#494).

### Security

- R34SEC-01: an AI client with plugin capabilities could deactivate, update or delete AI Site Connector through core's `/wp/v2/plugins`, switching off the kill switch and every other connector control. The REST AI-client gate now refuses these requests, matching the plugin as written and as core sanitizes it (#496). Known residual: `mu-plugin/site-guard.php` has no equivalent rule; it only matters once the plugin is already inactive.

## [0.45.0] - 2026-12-25

Minor: the round 33 release after v0.44.0 (#488–#491). Core's default
display name is the login name and its default slug is derived from it,
so for users other than the caller who have no published posts, AI
clients (AI credentials and OAuth Bearer AI clients) no longer get their
slug, author link, or a name that is their login, from core's users
routes, XML-RPC, `wp_list_users`, `wp_list_revisions`, templates or the
audit log. WP-CLI `update-media` needs `upload_files`, as REST does. An
audit digest save where every recipient is invalid keeps the existing
list, and the Overview and Connection Test show translated role names.
Read **Upgrade notes** before updating.

### Upgrade notes

- No routes, tools or commands are removed.
- AI clients, for any user other than the caller with no published posts
  of a REST post type (public authors and the caller are unchanged):
  core's `/wp/v2/users` drops `name`, `slug` and `link`; XML-RPC
  `wp.getUsers` / `wp.getUser` drop `display_name` and `nicename`;
  `wp_list_users` returns an empty `name`, `slug` and `url`. A client
  with `list_users` keeps a display name that is not the login name
  (#491).
- AI clients: a `/wp/v2/users` `slug` lookup matches public authors
  only; without `list_users`, a search core does not already limit to
  public authors (`who=authors`) is limited to them and ordered by ID.
  With `list_users` the user search runs over ID and display name only
  (not the slug), and ordering by slug falls back to display name. XML-RPC
  `wp.getUsers` ordered by `nicename` is ordered by display name, and
  `wp.getAuthors` is ordered by ID (#491).
- AI clients: XML-RPC `wp.getAuthors` returns an empty `display_name`
  for another user whose display name is their login name; `wp.getPage`
  / `wp.getPages` (`wp_author`, `wp_author_display_name`),
  `metaWeblog.getPost` / `metaWeblog.getRecentPosts`
  (`wp_author_display_name`), `wp_list_revisions` (`author_name`),
  `/wp/v2/templates` and `/wp/v2/template-parts` (`author_text`) and the
  audit-log tool (`actor_name`, when it is the actor's login) return an
  empty name where the users routes would hide it (#491).
- WP-CLI: `update-media` now needs a `--user` with `upload_files`, as
  REST `/media/metadata` and MCP `wp_update_media_metadata` do. Without
  it the command exits with a 403 `rest_forbidden` error (a JSON error
  document under `--format=json`) before it reads `--items-file` (#488).
- Audit digest: a save where every typed recipient is invalid now keeps
  the stored recipient list instead of clearing it (which sent the
  digest to the site admin email). A blank field still means the admin
  email (#489).

### Changed

- R33UX-02: Overview ("Authenticated as") and Connection Test ("Signed in as … (roles: …)") show translated role names for the signed-in user, and "Super Admin" (multisite super admin) or "No role on this site" in place of an empty list. A role slug core no longer defines is shown as the slug. The `.pot` has two new strings (#490).
- R33UX-01: the audit digest card has `id="asc-audit-digest"`; the audit row for a digest settings save counts the recipients in effect after the save. The `.pot` has three new strings (#489).
- R33SEC-01, R33SEC-02: `docs/SECURITY_MODEL.md` documents the name and slug rule for AI clients and the residual below; the `wp_list_users` and `wp_list_revisions` tool descriptions say which names they leave empty (#491).
- Internal (CI): `tests/integration/test-user-pii-ai.php`, `tests/integration/test-review-473-r2.php`, `tests/integration/test-review-491-r1.php` and `tests/integration/test-review-491-r7.php` cover default display names and slugs on real WordPress (core users, `wp.getUsers`, `wp.getAuthors`, `wp.getPage`, `metaWeblog.getPost`, `wp_list_users`, `wp_list_revisions`, templates); `tests/integration/test-audit-digest.php` covers the all-invalid recipient save (#489, #491).
- Internal: unit tests `tests/phpunit/test-security-r33sec.php`, `tests/phpunit/test-review-491-r1.php` to `-r8.php`, `tests/phpunit/test-admin-audit-r33ux.php`, `tests/phpunit/test-admin-roles-r33ux.php` and new cases in `tests/phpunit/test-cli-tool-gates.php`; the `WP_User` and `WP_User_Query` test stubs gain name fields; admin HTML snapshots updated for the digest card `id` and role names (#488–#491).

### Fixed

- R33UX-01: an audit digest save where every recipient was invalid overwrote the stored list with an empty value, so the digest quietly switched to the site admin email. The list is now kept, the warning names who the digest still goes to, and the Recipients field keeps what was typed, marked `aria-invalid` with an inline error tied by `aria-describedby`. A clean save drops the kept input (#489).
- R33UX-02: the Overview and Connection Test showed raw role slugs (`administrator`) and an empty list for a user with no role on the site (#490).

### Security

- R33SEC-01: XML-RPC `wp.getAuthors`, `wp.getPage` / `wp.getPages`, `metaWeblog.getPost` / `metaWeblog.getRecentPosts`, `wp_list_revisions`, core's templates and template-parts `author_text` and the audit-log tool's `actor_name` gave AI clients another user's display name, which by core default is their login name, and `wp.getAuthors` was sorted by it. These names are now empty for users the users routes hide (on WordPress 5.6, including inside `system.multicall`), and `wp.getAuthors` is ordered by ID (#491).
- R33SEC-02: core's `/wp/v2/users`, XML-RPC `wp.getUsers` / `wp.getUser` and `wp_list_users` gave AI clients the slug (by default `sanitize_title()` of the login), author link and login-equal name of users with no published posts, and slug searches, exact slug lookups and slug ordering could confirm a guessed login. These fields are removed and slug matching and ordering are limited as described in Upgrade notes. Known residual: a `list_users` AI client can still search on the display name, so a hit can confirm a guessed login where the display name is still the login, though the row shows neither (#491).
- R33API-01: WP-CLI `update-media` checked only the tool gate and per-item `edit_post`, so a `--user` without `upload_files` (for example a contributor who owns an attachment) could read and `--apply` media metadata that REST and MCP refuse (#488).

## [0.44.0] - 2026-12-25

Minor: the round 32 release after v0.43.0 (#483–#485). For AI clients
(AI credentials and OAuth Bearer AI clients) without `list_users`, core's
block renderer refuses another user's `core/avatar` and `core/post-author`
blocks, and every avatar an AI client is shown, except its own, carries
no Gravatar email hash. WP-CLI read and diagnostic commands now apply the
same tool permissions as REST and MCP, and the catalog CLI commands accept
the REST/MCP arguments. Generate secret clears the stale invalid flag on
the webhook secret field. Read **Upgrade notes** before updating.

### Upgrade notes

- No routes, tools or commands are removed.
- WP-CLI: `routes`, `page-builder`, `redirects`, `audit-log` and
  `mcp-self-test` now need an administrator, as their REST routes do.
  Scripts calling them without `--user` get "Run this as an
  administrator, e.g. --user=admin." `export` also needs
  `view_diagnostics` (as `/export/bundle`) (#485).
- WP-CLI: `content-inventory`, `media-audit`, `media-duplicates`,
  `broken-links`, `taxonomies`, `terms`, `resolve-url`, `list-snapshots`
  and the diagnostics commands are refused (with a `tool_denied` audit
  row) when their tool is turned off on the Permissions tab, when the
  kill switch is on, or when the `ai_site_connector_can_execute_tool`
  filter denies them. `media-audit` and `media-duplicates` also need
  `upload_files` (#485).
- Block renderer for AI clients without `list_users`:
  `/wp/v2/block-renderer/core/avatar` (another user's `userId`, or the
  author of `post_id`) and `core/post-author` (another user's post) are
  refused with `ai_site_connector_user_pii_block` (403). A `name`
  parameter is judged as the block core renders. Cookie sessions, WP-CLI
  and plain Application Passwords are unchanged (#484).
- Avatars for AI clients: while an AI client is served, every avatar URL
  except the caller's own is Gravatar's default image with no hash
  (`pre_get_avatar_data` at `PHP_INT_MAX`), including avatars for callers
  with `list_users` (#484).

### Added

- R32API-02: WP-CLI `broken-links --max_links`, `media-audit --max_dimension` and `--max_bytes`, `media-duplicates --max_file_bytes`, and `content-inventory --include_terms` / `--include_seo` (on by default, `--no-<flag>` turns them off), matching REST and MCP. `broken-links` warns on stderr which posts `--max_links` cut short (#485).

### Changed

- R32API-01: WP-CLI `mcp-self-test`, `routes`, `page-builder`, `redirects`, `audit-log` (`view_diagnostics`), `export` (`export_manifest` + `view_diagnostics`), `taxonomies`, `terms`, `resolve-url`, `list-snapshots` (`read_content`), `content-inventory`, `broken-links` (`export_manifest`) and `media-audit`, `media-duplicates` (`export_manifest` + `upload_files`) check the same tool permission as their REST route, after context and format and before the service runs (#485).
- R32SEC-01: `docs/SECURITY_MODEL.md` gains "Avatars and the block renderer"; the `.pot` has one new string (#484).
- Internal (CI): `tests/integration/test-user-pii-ai.php` covers the block renderer refusals, the `name` override and hash-free avatars on real WordPress; `tests/integration/test-surface-parity.php` checks every catalog tool's arguments against its CLI command's options (intended differences in `tests/integration/fixtures/cli-option-aliases.php`); `tests/runtime-smoke.sh` runs the diagnostics commands as `--user=admin` and checks the no-user and kill-switch refusals (#484, #485).
- Internal: unit tests cover the block renderer gate and avatar filter (`tests/phpunit/test-security-r32sec.php`, new `WP_Comment` stub), the CLI tool gates and catalog parity (`tests/phpunit/test-cli-tool-gates.php`, `tests/phpunit/test-cli-catalog-parity-r32api.php`), `resolve-url` JSON output (`tests/phpunit/test-cli-json-output.php`) and Generate secret (`tests/js/admin-secret-confirm-role.test.mjs`) (#483, #484, #485).

### Fixed

- R32API-03: `wp ai-connector resolve-url --format=json` printed its JSON with `WP_CLI::log()`, so `--quiet` dropped it. It now uses `WP_CLI::line()` (#485).
- R32UX-01: after a refused webhook save, Generate secret filled the secret field but left `aria-invalid="true"` and the stale "not saved" description on it, so screen readers called the new secret invalid. Both are now cleared before focus moves to the field (#483).

### Security

- R32SEC-01: AI clients with `edit_posts` but no `list_users` could render `core/avatar` or `core/post-author` for another user through `/wp/v2/block-renderer` and read that user's login (in the alt text) and Gravatar email hash. These blocks are now refused unless they draw the caller, and avatar URLs shown to AI clients carry no hash except the caller's own (#484).
- R32API-01: WP-CLI read and diagnostic commands ran with the tool turned off or the kill switch on, and the diagnostics commands ran without an administrator. They now apply the same gate as REST and MCP (#485).

## [0.43.0] - 2026-12-25

Minor: the round 31 release after v0.42.0 (#477–#480). For AI clients
(AI credentials and OAuth Bearer AI clients), the audit-log tool (REST
`/diagnostics/audit-log`, MCP `wp_audit_log`) no longer looks up other
users by login or email, no longer returns other actors' login names,
and masks other users' logins and emails in row text; every row gains
`actor_name`. XML-RPC `wp.getUsers` no longer sorts by login name or
email for AI clients. A refused audit webhook save marks the refused
field inline and returns to the webhook card. Read **Upgrade notes**
before updating.

### Upgrade notes

- No routes or tools are removed.
- Audit-log tool for AI clients: `actor` accepts a numeric user id or
  the caller's own login or email (case-insensitive). Any other login or
  email is refused with `asc_audit_unknown_actor` (400) whether or not
  the user exists. When `actor` was a login or email, the response's
  `filters` leave out `actor_user_id`. `actor_login` is blank on every
  row but the caller's own, and other users' logins and emails in
  `message` and `summary` are replaced with `[user]`. `search` matches
  `message` and `summary` only on rows whose actor and target user are
  the caller or nobody (never on `live_signin_check` or
  `ai_user_admin_refused` rows); `tool`, `action` and `request_id` still
  match. Cookie sessions, WP-CLI and other Application Passwords are
  unchanged (#478).
- Audit-log rows gain `actor_name` (the actor's display name) for every
  caller, and new `live_signin_check` rows record the checked user as
  `target_user_id` (#478).
- XML-RPC `wp.getUsers` for AI clients: users are ordered by display
  name instead of login name (the default) or email; `orderby=email` or
  `login` sorts by display name, keeping the ASC/DESC direction. Other
  sign-ins are unchanged (#480).

### Added

- R31SEC-01: The `actor_name` field on audit-log tool rows, and `AI_Site_Connector_Audit_Log::LOGIN_SLOTS` (where the plugin's audit messages write a login) (#478).

### Changed

- R31SEC-01: The audit-log tool resolves an AI client's `actor` filter without a user lookup and does not echo the resolved id; `live_signin_check` audit rows record `target_user_id` (#478).
- R31UX-02: The Audit tab's webhook card has `id="asc-audit-webhook"`; a refused save stores which field was refused (`url` or `secret`) and its message, and redirects to `#asc-audit-webhook` (#479).
- R31UX-01: The Connection tab's "Sign in as" list already includes AI users without a connector password (through `list_candidate_users()`, since R17UX-01); a code comment says so and regression tests pin it. No behaviour change (#477).
- Internal (CI): the real-WordPress integration tests cover the AI-client audit-log actor filter, login masking and search (`tests/integration/test-audit-log-tool.php`), `wp.getUsers` ordering for AI credentials (`tests/integration/test-user-pii-ai.php`), the refused webhook save (`tests/integration/test-audit-webhook.php`) and password-less AI users in "Sign in as" (`tests/integration/test-connection-r31ux.php`) (#477, #478, #479, #480).
- Internal: unit tests cover the audit-log changes (`tests/phpunit/test-security-r31sec*.php`), `wp.getUsers` ordering (with a `WP_User_Query` stub fixture), the webhook field errors and the "Sign in as" candidates; the `audit.html` and `audit-filtered.html` admin snapshots are updated for the card id (#477, #478, #479, #480).

### Fixed

- R31UX-02: A refused audit webhook save showed its error only at the top of the Audit tab. It now shows under the URL or secret field, marks that field `aria-invalid` and ties the error to it with `aria-describedby`, and lands on the webhook card (#479).

### Security

- R31SEC-01: AI clients could look up any user by login or email through the audit-log tool's `actor` filter (and learn the matching user id), read every actor's login name, and read or search other users' logins and emails in row text. These are now refused or masked for AI requests, except for the caller's own (#478).
- R31QA-01: XML-RPC `wp.getUsers` sorted users by login name (or email with `orderby=email`) for AI clients, so their position revealed where each hidden login or email fell alphabetically. Any ORDER BY on `user_login` or `user_email` now becomes `display_name` for AI clients, closing the ordering side channel R30SEC-01 left open there (#480).

## [0.42.0] - 2026-12-25

Minor: the round 30 release after v0.41.0 (#471–#474). AI clients (AI
credentials and OAuth Bearer AI clients) no longer receive other users'
email address, login name, real name, nickname, registration date or
Gravatar hash from core's `/wp/v2/users` routes or XML-RPC
`wp.getUsers`/`wp.getUser`/`wp.getAuthors`, and their user searches
(core and `wp_list_users`) no longer match on email or login name.
`wp_list_block_parts` reads at most 12200 synced patterns per call,
whatever the page. The Setup Wizard's Role select and Administrator
confirmation field point screen readers at their help text, and the
Plugins-row "GitHub release" link announces that it opens a new tab.
Read **Upgrade notes** before updating.

### Upgrade notes

- No routes or tools are removed.
- AI clients on `/wp/v2/users`: for every user except the client's own
  (`/wp/v2/users/me`), responses no longer include `username`, `email`,
  `first_name`, `last_name`, `nickname`, `registered_date` or
  `avatar_urls`, in any context. `name`, `slug`, `url` and `roles` stay.
  A search only matches `ID`, `user_nicename` and `display_name` (asked-for
  `search_columns` are narrowed, never widened), and `orderby=email` or
  `login` falls back to `display_name`. Cookie sessions, WP-CLI and other
  Application Passwords are unchanged (#473).
- AI clients on XML-RPC: `wp.getUsers` and `wp.getUser` drop `username`,
  `email`, `first_name`, `last_name`, `nickname` and `registered` for
  every user except the caller (`wp.getProfile` is unchanged);
  `wp.getAuthors` returns an empty `user_login` for every user but the
  caller and is ordered by display name (#473).
- `wp_list_users`: with `list_users`, `search` no longer matches login
  names; it searches `ID`, `user_nicename` and `display_name`, as without
  `list_users` (#473).
- `wp_list_block_parts`: `page` has a schema `maximum` of 122, so the MCP
  server refuses larger values with `asc_invalid_arguments`. One call
  reads at most 12200 `wp_block` posts; when that cap cuts a listing
  short (or the next page would start past it), the `wp_block` type
  returns what it found with `next_page` null and `scan_limit_reached:
  true` on its `totals` entry and at the top level. WP-CLI
  `list-block-parts --page` above 122 returns an empty `wp_block` page
  with `scan_limit_reached: true` (#472).

### Added

- R30API-01: `AI_Site_Connector_MCP_Read_Tools::PART_SCAN_MAX` (12200) and `PART_MAX_PAGE` (122), and the `scan_limit_reached` field on `wp_list_block_parts` (#472).
- R30SEC-01: `AI_Site_Connector_Permissions::AI_USER_SEARCH_COLUMNS` and the `strip_user_pii()` (`rest_prepare_user`), `restrict_core_user_search()` (`rest_user_query`), `strip_xmlrpc_user_pii()` (`xmlrpc_prepare_user`) and `watch_xmlrpc_get_authors()`/`hide_xmlrpc_author_logins()` (`xmlrpc_call`/`pre_user_query`) hooks (#473).

### Changed

- R30API-01: The `wp_list_block_parts` description gives the 12200 cap (#472).
- R30SEC-01: `wp_list_users` search uses `AI_USER_SEARCH_COLUMNS` even when the client has `list_users`, so its total cannot confirm a login name (#473).
- R30UX-01: The Setup Wizard's Role select has `aria-describedby="ai_role_help"`, and the Administrator confirmation field is described by the DANGER notice, the exact phrase to type and its help, so screen readers announce the phrase after the placeholder is gone (completes R21UX-04) (#474).
- R30UX-02: The Installed Plugins row's "GitHub release" link ends with the screen-reader "opens in a new tab" cue and uses `rel="noopener noreferrer"` like the other external links (completes R5UX-22) (#471).
- `docs/SECURITY_MODEL.md`: new "User personal data" rule next to the commenter rule (#473).
- Internal (CI): the real-WordPress integration tests `tests/integration/test-user-pii-ai.php` (REST `context=edit`, view context, `users/me`, email and login searches, XML-RPC `wp.getUsers` through core's Application Password login) and `tests/integration/test-review-473-r2.php` (XML-RPC `wp.getAuthors`) (#473).
- Internal: unit tests cover the user PII strip and search restriction, `wp_list_users` search columns, the block-parts scan cap, the wizard `aria-describedby` targets and the Plugins-row link; the `wp_block` test mock builds chunks lazily; the wizard admin snapshot is updated (#471, #472, #473, #474).

### Fixed

- R30API-01: `wp_list_block_parts` with a huge `page` (for example `page=100000000`, MCP or WP-CLI) read the whole `wp_block` table, one 200-row query per chunk, and returned nothing (#472).
- R30UX-01: The wizard's Role help and the Administrator DANGER notice and confirmation phrase were not tied to their fields for screen readers (#474).
- R30UX-02: The Plugins-row "GitHub release" link opened a new tab without saying so (#471).

### Security

- R30SEC-01: AI clients read every user's email address, login name, real name, nickname, registration date and Gravatar hash from core's `/wp/v2/users` routes and XML-RPC `wp.getUsers`/`wp.getUser`/`wp.getAuthors`, and could confirm an email address or login name through user search counts (core search and `wp_list_users`). These are now removed or restricted for AI requests, except on the client's own user (#473).

## [0.41.0] - 2026-12-25

Minor: the round 29 release after v0.40.0 (#465–#468). AI clients (AI
credentials and OAuth Bearer AI clients) no longer receive the Gravatar
`author_avatar_urls` (a hash of the commenter's email address) from
core's `/wp/v2/comments` routes. `wp_list_comments` reads at most 12200
comments per call, whatever the offset or page, so a huge offset no
longer scans the whole comment table. "Find another user" now says how
many users a search matched, and the Export tab lists every `/export`
REST route. Read **Upgrade notes** before updating.

### Upgrade notes

- No routes or tools are removed.
- AI clients on `/wp/v2/comments`: responses no longer include
  `author_avatar_urls` for AI credentials and OAuth Bearer AI clients,
  in edit or view context (including embeds). Cookie sessions, WP-CLI
  and other Application Passwords keep the avatars core allows (#465).
- `wp_list_comments`: `offset` and `page` have a schema `maximum` of
  12200, so the MCP server refuses larger values with
  `asc_invalid_arguments`. One call reads at most 12200 comments; when
  that cap cuts a listing short (or the next page would start past it),
  the page returns what was found with `has_more` false,
  `next_offset`/`next_page` null, `total_exact` false and the new
  `scan_limit_reached: true`. Narrow with `status`, `post_id` or
  `search` to reach older comments. WP-CLI `list-comments
  --offset/--page` reaches the same cap (#466).

### Added

- R29API-01: `AI_Site_Connector_MCP_Read_Tools::COMMENT_SCAN_MAX` and `COMMENT_MAX_OFFSET` (12200), and the `scan_limit_reached` pagination field on `wp_list_comments` (#466).
- R29SEC-01: `AI_Site_Connector_Permissions::REST_COMMENT_PII_FIELDS` (the commenter email, IP and user agent plus `author_avatar_urls`) (#465).
- R29UX-01: `AI_Site_Connector_Admin_App_Passwords::user_search_result()` and `user_search_status()` (#467).
- R29UX-02: `AI_Site_Connector_Admin_Export::rest_routes()` and `route_access_label()` (#468).

### Changed

- R29API-01: The `wp_list_comments` description mentions the 12200 cap and `scan_limit_reached` (#466).
- R29UX-01: "Find another user" on the Credentials and Connection tabs prints a `role="status"` line saying how many users a search matched, that none matched, or that matches are users whose Application Passwords you may not manage, and when only the first 50 are shown. The Credentials tab preselects a single manageable match (a refused submission's user still wins); the Connection tab preselects only users it lists (#467).
- R29UX-02: The Export tab's "REST routes for AI agents" table lists all six `/export` GET routes and has a "Who can call it" column ("Administrators" for `bundle` and `site-manifest`, "Users who can edit posts" for the rest) (#468).
- `docs/SECURITY_MODEL.md`: the commenter PII rules cover `author_avatar_urls` (#465).
- Internal (CI): the real-WordPress integration test `tests/integration/test-core-comments-pii.php` calls XML-RPC `wp.getComment` and `wp.getComments` through core's login and checks that AI credentials get no commenter email or IP while plain Application Passwords do; the REST case checks avatars and email hashes in edit and view context (R29QA-01, #465).
- Internal: a drift test checks the Export tab route list against the routes `class-rest-export.php` registers; the export admin snapshot is updated (#468).
- Internal: the POT is regenerated for the new user search and Export tab strings (#467, #468).
- Internal: unit tests cover the avatar strip, the comment scan cap and the user search status (#465, #466, #467).

### Fixed

- R29API-01: `wp_list_comments` with a huge `offset` or `page` (for example `offset=100000000` with `status=all`) read every matching comment, one query per 200 rows (#466).
- R29UX-01: A user search gave no feedback on its result, and the Connection tab could "preselect" a lone match the admin may not manage, which was not among the options (#467).
- R29UX-02: The Export tab's REST routes table omitted `/export/content-inventory` and `/export/bundle` (#468).

### Security

- R29SEC-01: AI clients received `author_avatar_urls` from core's `/wp/v2/comments` routes. The Gravatar URLs carry a hash of the commenter's email address, bypassing the R27SEC-01 email strip, and view context (where only the avatars are present) was not stripped at all. They are now removed for AI requests (#465).

## [0.40.0] - 2026-12-25

Minor: the round 28 release after v0.39.0 (#458–#462). XML-RPC
`wp.getComment` and `wp.getComments` no longer give AI clients the
commenter's email address or IP, which completes the 0.39.0 comment
fix. MCP catalog tools such as `wp_edit_block` accept a JSON integer
for a string argument (a block path) and pass it to the REST route as a
string, and MCP tools refuse a JSON float for a string argument instead
of rewriting it. On multisite, Rotate and the Credentials Sites field
say when a password will work on this site only, and the selected
connection-format tab no longer relies on colour alone. Read
**Upgrade notes** before updating.

### Upgrade notes

- No routes or tools are removed.
- AI clients on XML-RPC: `wp.getComment` and `wp.getComments` results
  no longer include `author_email` or `author_ip` for AI credentials
  and OAuth Bearer AI clients. Cookie sessions, WP-CLI and other
  Application Passwords are unchanged (#461).
- MCP string arguments: a JSON float for a `type: string` argument
  (for example `path: 2.0` or `title: 1.5`) is now refused with
  `asc_invalid_arguments` ("quote numbers with a decimal point"). It
  used to be accepted, and `2.0` became `"2"`, a different block. Send
  such values as strings. JSON integers for string arguments keep
  working and now also reach catalog REST routes as strings (#460).

### Added

- R28API-01: `AI_Site_Connector_MCP_Server::stringify_numbers()`, which turns integers for `type: string` properties (including nested object properties and array items) into strings before catalog tools are dispatched (#460).
- R28UX-01: `AI_Site_Connector_Admin_App_Passwords::rotation_site_lock()`, `site_lock_narrows()` and `rotated_message()` (#459).
- R28UX-02: `AI_Site_Connector_Admin_App_Passwords::site_allowlist_field()` (#459).
- R28QA-01 / R28SEC-01: `AI_Site_Connector_Permissions::strip_xmlrpc_comment_pii()` on `xmlrpc_prepare_comment` (#461).

### Changed

- R28UX-01: On multisite, when a site admin rotates the operator user's password and the new password is locked to this site, the Rotate confirmation (and its no-JS page) and the success notice say it will work on this site only (blog ID N) (#459).
- R28UX-02: On multisite, the Credentials Sites field tells site admins that passwords they create for other users are limited to this site (blog ID N), prefills that ID for a preselected locked user, and keeps a refused submission's value. Network admins keep "Leave blank for every site." (#459).
- R28UX-03: The selected connection-format tab shows a blue top bar, and a Highlight border in forced-colors (Windows High Contrast) mode (#458).
- `docs/SECURITY_MODEL.md`: the commenter PII rules cover XML-RPC (#461).
- Internal (CI): a real-WordPress integration test, `tests/integration/test-core-comments-pii.php`, checks on every compat row that AI credentials get no commenter email, IP or user agent from `/wp/v2/comments`, that email and IP searches and their cache stay restricted, and that the `author_email` filter returns 403 (R28QA-02, #462).
- Internal: the multisite CI job checks the Rotate site-lock warning on a real network (#459).
- Internal: the POT is regenerated for the new Rotate and Sites strings (#459).
- Internal: unit tests cover numeric MCP string arguments, XML-RPC comment stripping, the Rotate site-lock text and the format-tab styles (#458, #459, #460, #461).

### Fixed

- R28API-01: The MCP validator accepted a JSON integer for a string argument, then catalog REST routes refused it (`wp_edit_block` with `path: 2` failed with "path is not of type string.") (#460).
- R28UX-01: Rotating a multisite operator password promised the same limits while the new password was locked to this site (#459).
- R28UX-03: The selected connection-format tab was marked only by a faint background change (#458).

### Security

- R28QA-01 / R28SEC-01: XML-RPC `wp.getComment` and `wp.getComments` gave AI credentials the commenter's email address and IP, bypassing the R27SEC-01 fix for `/wp/v2/comments`. These fields are now removed for AI requests (#461).

## [0.39.0] - 2026-12-24

Minor: the round 27 release after v0.38.0 (#451–#455). AI clients
(AI credentials and OAuth Bearer AI clients) no longer receive
commenters' email addresses, IPs or user agents from core's
`/wp/v2/comments` routes, cannot filter comments by author email, and
their comment searches no longer match on email or IP. MCP list methods
treat a `null` cursor as page one, the Audit tab no longer offers a
zero-row CSV download, and the Credentials usage column no longer
rounds small sample rates to 0%. Read **Upgrade notes** before updating.

### Upgrade notes

- No routes or tools are removed.
- AI clients on core comment routes: `GET /wp/v2/comments` (list,
  single comment, embeds) and comment POST/PUT responses no longer
  include `author_email`, `author_ip` or `author_user_agent` for AI
  requests, even with `context=edit`. The `author_email` filter of
  `GET|HEAD /wp/v2/comments` is refused with
  `403 ai_site_connector_comment_pii_filter`, and a `search` there must
  also match the comment text or author name. Cookie sessions, WP-CLI
  and other Application Passwords are unchanged (#454).
- MCP `tools/list`, `resources/list`, `resources/templates/list` and
  `prompts/list` now answer `"cursor": null` with page one instead of
  `-32602` "unknown cursor". Any other cursor value is still refused
  (#451).

### Added

- R27SEC-01: `AI_Site_Connector_Permissions::strip_comment_pii()` (`rest_prepare_comment`), `require_no_comment_pii_query()` and `restrict_core_comment_search()` (`rest_comment_query`), and the `ai_site_connector_comment_pii_filter` error (#454).
- R27UX-01: `AI_Site_Connector_Admin_Audit::audit_csv_export_label()`, which returns an empty label for zero rows (#452).
- R27UX-02: `AI_Site_Connector_Admin_App_Passwords::usage_sample_label()` (#455).

### Changed

- R27SEC-01: For AI requests, core comment searches reuse the `wp_list_comments` search restriction (R5SEC-15) with their own query `cache_domain`, so restricted results never share a query-cache entry with unrestricted ones. `docs/SECURITY_MODEL.md` documents the comment PII rules (#454).
- R27UX-02: The Credentials usage column's sample note keeps up to two decimals ("sampled at 0.1%", "0.25%", "12.5%") and shows "(sampled at under 0.01%)" below that (#455).
- Internal (CI): the Multisite job runs a new `tests/multisite/wizard-operator-role-http.php`, which checks the operator-only Setup Wizard path for a real site admin on a two-site network without WP-CLI (R27QA-01, #453).
- Internal: the POT is regenerated for the new admin and error strings (#452, #454, #455).
- Internal: unit and integration tests cover null MCP list cursors, the empty-filter audit export, core comment PII stripping and filtering, and sample-rate labels (#451, #452, #454, #455).

### Fixed

- R27API-01: MCP list methods rejected a JSON `"cursor": null` with `-32602` "unknown cursor", and `observed_method()` stopped recording the list as fetched (#451).
- R27UX-01: When a filter matched no audit rows, the Audit tab showed an enabled "Download all 0 filtered rows as CSV" button that downloaded only the header row; it now shows "Nothing to export for this filter." (#452).
- R27UX-02: The Credentials usage column showed "(sampled at 0%)" for small sample rates (#455).

### Security

- R27SEC-01: The AI Site Operator role has `moderate_comments` and the "MCP (all tools)" preset allows `GET /wp/v2/comments`, so AI clients could read commenters' email addresses, IPs and user agents with `context=edit`, confirm an address by filtering on `author_email`, and match email or IP through `search`. These are now stripped, refused and restricted for AI requests (#454).

## [0.38.0] - 2026-12-24

Minor: the round 26 release after v0.37.0 (#446–#448). `wp_get_post`
and `wp_list_posts` `fields` accept dotted sub-fields such as
`content.raw` (also for media), and an invalid field name is now
refused with `asc_invalid_arguments` instead of being dropped, which
used to return the full object. On multisite, the Setup Wizard offers
site administrators without network user rights only the AI Site
Operator role, so it no longer creates AI users the Credentials tab
cannot manage, and the Generate and live sign-in pickers list only
users whose Application Passwords the admin may manage. The
withdrawn-release notice on the Updates card points only at controls
the page shows. Read **Upgrade notes** before updating.

### Upgrade notes

- No routes or tools are removed.
- `wp_get_post` / `wp_list_posts` `fields`: a list containing an
  invalid name (anything other than a top-level REST field name,
  `[a-z0-9_]{1,64}` after lowercasing, followed by up to three dotted
  sub-keys) used to succeed with that name ignored, and a list made only
  of invalid names returned the whole object. It now fails with
  `asc_invalid_arguments`, naming the rejected field. Clients that sent
  mistyped field names must fix them (#448).
- `wp_get_post` / `wp_list_posts` `fields`: an empty projection (for
  example `fields=["nonexistent_field"]` on a post without it) is now
  `{}` for `wp_get_post` instead of `{"items":[]}`, and an item with no
  matching fields in `wp_list_posts` is `{}` instead of `[]` (#448).
- Multisite: a site administrator without `manage_network_users` can
  create Setup Wizard AI users only with the AI Site Operator role.
  `AI_Site_Connector_User_Manager::create_user()` refuses any other role
  from those callers with `forbidden_role_multisite` before any write.
  WP-CLI and network administrators keep every editable role (#446).
- Multisite: the Credentials tab's Generate picker and the Connection
  tab's live sign-in picker list only users whose Application Passwords
  the current admin may manage (#447).

### Added

- R26API-01: `fields` in `wp_get_post` and `wp_list_posts` accepts dotted sub-field names (`content.raw`, `title.rendered`, `meta.My_Key`; up to three sub-keys, case kept) using core's nested `_fields` syntax, and returns the sub-field nested as core does; with `compact`, `title.rendered` is flattened to a string like `title` (#448).
- R26UX-01: `AI_Site_Connector_User_Manager::limited_to_operator_role()` and the `forbidden_role_multisite` error (#446).
- R26UX-02: `AI_Site_Connector_Admin_App_Passwords::manageable_users()`, which keeps only users that pass `may_manage_target()` without side effects or audit rows (#447).
- R26UX-03: `AI_Site_Connector_Admin_Overview::withdrawn_advice()` builds the withdrawn-release advice from the controls the Updates card renders (#447).

### Changed

- R26UX-01: On multisite, `assignable_roles()` returns only the AI Site Operator role for site administrators without `manage_network_users` (not on WP-CLI), so the Setup Wizard offers that role alone and drops the Administrator confirmation row. The role help says why; when the operator role cannot be given either, a network-specific notice replaces the form. Single-site markup is unchanged (#446).
- R26UX-02: The Credentials tab's candidate list (Generate select, list and preview) and the Connection tab's live sign-in select go through `manageable_users()`; on multisite a site admin is no longer offered AI users, credential holders, search hits or super admins they may not manage (#447).
- R26API-01: For `WP_REST_Posts_Controller` the dotted `_fields` are passed through; other controllers (including `WP_REST_Attachments_Controller`, which matches names exactly) get the parent field and the sub-field is projected locally, so media `caption.raw` keeps the caption. Object-valued fields from `register_rest_field` are walked too. The `fields` inputSchema descriptions and the `wp_get_post` description mention dotted names (#448).
- Internal: the POT is regenerated for the new and changed admin strings (#446, #447).
- Internal: unit and integration tests cover the operator-only wizard role, the manageable-user pickers, the withdrawn-release advice branches and dotted `fields` projection (#446–#448).

### Fixed

- R26UX-01: On multisite, the Setup Wizard offered Editor and Administrator to site administrators who can mint Application Passwords only for AI Site Operator users, and fell back to Editor when the operator role was missing; the Credentials tab then refused with "You are not allowed to manage Application Passwords for this user" (#446).
- R26UX-02: When the live sign-in check refused the chosen user, it said "Choose a user for the live sign-in check."; it now says the admin may not manage that user's Application Passwords and keeps the search (#447).
- R26UX-03: The withdrawn-release notice on the Updates card pointed at Update now or a backup list "below" even when neither was shown; it now names only the controls shown, `AI_SITE_CONNECTOR_UPDATE_DISABLE`, the `update_plugins` capability or `docs/RECOVERY.md` (#447).
- R26API-01: `wp_get_post` and `wp_list_posts` silently dropped dotted or invalid `fields` names, and when none were left returned the full object (#448).

### Security

- No security fixes in this release.

## [0.37.0] - 2026-12-24

Minor: the round 25 release after v0.36.0 (#437–#443). OAuth clients
that send their token as an `access_token` query or form-body parameter
are now treated as AI clients, so every AI guard applies to them. A new
or rotated Application Password whose scopes, IP allowlist, site
allowlist or expiry did not save is revoked instead of returned. On
multisite, a password's site allowlist also limits `network_sites` /
`network_site`, and the Credentials tab and Access preview show only
users the admin may manage. `wp_list_posts` offset paging steps by the
rows core read, the Create AI user wizard preselects the
least-privileged role, the 401 hint ends its sentence after the guide
URL, and the release ZIP is about 43 KB smaller. Read **Upgrade notes**
before updating.

### Upgrade notes

- No routes or tools are removed.
- Release ZIP: both ZIPs leave out `languages/ai-site-connector.pot`,
  `examples/` (including the stdio MCP bridge in
  `examples/mcp-server/`), `scripts/` (including
  `scripts/diagnose-hosting-auth.sh`), `CHANGELOG.md` and
  `SECURITY.md`. They stay in the GitHub repository, and each GitHub
  release attaches `ai-site-connector-vX.Y.Z.pot`. Nothing at runtime
  read them; clone the repository for the bridge or the script.
  `docs/RECOVERY.md` and `mu-plugin/site-guard.php` still ship (#437).
- OAuth: a client that sends `access_token` as a query parameter or a
  form-body parameter (RFC 6750 2.2/2.3) is now an AI client. The kill
  switch, read-only mode, rate limits, the audit `oauth2_bearer`
  marker and the Application Password and account-credential guards
  apply to it (#443).
- Filter `ai_site_connector_is_bearer_ai_request`: it now also runs
  (default false) for signed-in REST requests that carry no recognised
  token, and gets a third `$has_token` argument. Sites that opted in
  with `__return_true` now also flag token-less REST clients that are
  not an Application Password or wp-admin cookie session; check
  `$has_token` to keep the old scope (#443).
- Application Passwords: when any requested limit (scopes, IP
  allowlist, site allowlist, expiry) does not save, admin Generate,
  `wp ai-connector generate-password` and Rotate revoke the new password
  and return 500 `limits_save_failed` instead of the plaintext; Rotate
  keeps the old password. The failure is audited as
  `application_password_limits_failed`. Admin Generate refuses before
  minting when a limit is requested and the extras class is missing
  (#439).
- Multisite: an Application Password with a site allowlist lists and
  looks up only those sites in `network_sites` / `network_site`, even
  for super admins; other sites return 404 `asc_site_not_found`. The
  list reports `site_allowlist` (#442).
- Multisite: the Credentials tab and Access preview list only users
  whose Application Passwords the current admin may manage, and
  `AI_Site_Connector_Access_Preview::explain()` refuses other users with
  403 `rest_forbidden_target_user`. WP-CLI `access-preview` is
  unaffected (#439).
- `wp_list_posts` offset mode: `next_offset` and `has_more` step by
  `limit` (rows read), not by the number of items returned (#441).

### Added

- R25QA-01: `AI_Site_Connector_Application_Passwords::ensure_extras_saved()` (`ensure_site_lock_saved()` now wraps it), the `limits_save_failed` (500) error and the `application_password_limits_failed` audit event (#439).
- R25SEC-02: `AI_Site_Connector_Access_Preview::explain()` takes an `authorize` argument (default true) (#439).
- R25SEC-03: `network_sites` and `network_site` responses report `site_allowlist` (sorted blog IDs, or `null` when not limited) (#442).
- R25SEC-01: the `ai_site_connector_is_bearer_ai_request` filter receives a third `$has_token` argument (#443).
- ZIP-BUDGET: each GitHub release attaches `ai-site-connector-vX.Y.Z.pot`; `languages/index.php` keeps the `Domain Path` folder in the package (#437).

### Changed

- ZIP-BUDGET: the GitHub release ZIP is about 43 KB smaller (647,046 to
  604,466 bytes at 0.36.0, under the unchanged 640 KiB budget). Both ZIPs
  leave out the translation template, `examples/`, `scripts/`,
  `CHANGELOG.md` and `SECURITY.md`; they stay in the repository, and each
  GitHub release now attaches `ai-site-connector-vX.Y.Z.pot`. The empty
  `languages/` folder keeps an `index.php` for the `Domain Path` header.
  `docs/RECOVERY.md` and `mu-plugin/site-guard.php` still ship (#437).
- The Diagnostics sign-in check's 401 hint now links the host-specific
  authentication guide (`docs/HOSTING_LIMITS.md`) at the installed release
  instead of naming `SECURITY.md` and a local script (#437).
- The admin header mark PNG is requantized (7,593 to 5,561 bytes, visually
  identical at its 64px display size) (#437).
- R25UX-01: The Create AI user wizard preselects AI Site Operator, then Editor, then Administrator (new `AI_Site_Connector_Admin_Wizard::default_role()`), instead of the first offered role. When AI Site Operator is not offered, the intro and role help no longer recommend it and say why it is missing (#438).
- R25SEC-03: The network_sites and network_site descriptions (REST and MCP) say a site-limited password lists only its sites; docs/FEATURES.md and the Connection admin snapshots are regenerated (#442).
- R25QA-02: The live sign-in flash message moved unchanged into `AI_Site_Connector_Admin_Connection::live_signin_message()` (#440).
- Internal: the POT is regenerated for the new and changed admin strings (#437, #438, #439, #440).
- Internal: the package smoke, package size and WordPress.org package checks enforce the trimmed file list (#437); unit, integration and multisite tests cover the wizard default role, the limits check, the manageable-user filter, the 401 hint, offset paging, the network site allowlist and the query/body access token (#438–#443).

### Fixed

- R25API-01: `wp_list_posts` in offset mode repeated posts, or looped on the same offset with `has_more=true`, when core hid rows the caller cannot read (for example other authors' drafts) (#441).
- R25QA-02: The 401 sign-in hint ran the hosting-guide URL into the next sentence on the Connection tab, in the pre-flight badge, in the audit log and in WP-CLI (#440).
- R25UX-01: The Create AI user wizard preselected Administrator when AI Site Operator was not offered (#438).

### Security

- R25SEC-01: An OAuth client that sent its token as an `access_token` query or form-body parameter skipped the kill switch, read-only mode, rate limits and the Application Password and account-credential guards (#443).
- R25QA-01: A new or rotated Application Password whose scopes, IP allowlist, site allowlist or expiry did not save was returned without those limits (fail open) (#439).
- R25SEC-02: On multisite, a site admin could see a super admin's Application Password inventory in the Credentials tab and Access preview (#439).
- R25SEC-03: On multisite, `network_sites` listed, and `network_site` described, sites outside the password's site allowlist (#442).

## [0.36.0] - 2026-12-24

Minor: the round 24 release after v0.35.0 (#430–#434). Creating an AI
user in the Setup Wizard needs `promote_users` and a role the current
user may assign. `rollback_content` joins the dry-run access model:
dry runs need `read_content`, real runs check `write_content` before
anything state-derived, and tools/list, GET /tools, Abilities and the
Access preview report it. A multisite site lock that fails to save now
revokes the new Application Password instead of returning it. MCP
instructions match the `read_content` switch, the `wp://post/{id}`
resource refuses a trailing newline, the remaining WP-CLI CSV exports
say when they are cut off, and the stale MCP preset refresh is
confirmed with a per-password route list. Read **Upgrade notes**
before updating.

### Upgrade notes

- No routes or tools are removed.
- Setup Wizard: Create AI user needs the `promote_users` capability and
  a role from `get_editable_roles()`, as on core's Add New User screen.
  The role list offers only those roles, the Administrator confirmation
  appears only when Administrator may be given, and the form is hidden
  with a notice when no role may be given. `create_user()` refuses
  other callers with `forbidden_promote_users` or `forbidden_role`
  before any write; WP-CLI is unaffected (#431).
- rollback_content: dry runs need `read_content`, and real runs check
  `write_content` first, so a caller without it gets the permission
  refusal instead of `conflict`, `no_op` or a restore validation error.
  With `read_content` and `write_content` both off, tools/list,
  GET /tools, the Abilities API and the Access preview no longer offer
  rollback_content, and the Access preview lists `read_content` under
  its `dry_tools`. WP-CLI `rollback-content` follows the same rules
  (#433).
- MCP: the `wp://post/{id}` resource no longer matches a URI with a
  trailing newline (`wp://post/5\n` is resource-not-found, -32002)
  (#433).
- Multisite: when a site lock is required (a site admin's carve-out
  for the AI operator user) and the new password's site allowlist does
  not save, Generate and Rotate revoke the new password and return 500
  `site_lock_failed` instead of the plaintext. Rotate keeps the old
  password. The failure is audited as
  `application_password_site_lock_failed` (#434).
- Credentials: Update stale "MCP (all tools)" passwords now asks for
  confirmation, listing each password and the routes it gains or
  loses; without JavaScript it shows a confirmation page. Scripts that
  post the form must send `ai_site_connector_confirmed=1`, as for
  Rotate (#434).
- WP-CLI: `redirects`, `media-audit`, `content-inventory` (without
  `--all`) and `broken-links` (without `--all`) print a warning on
  stderr with `next_offset` / `next_after_id` when a `--format=csv`
  page is cut off; stdout stays pure CSV (#430).

### Added

- R24SEC-01: `AI_Site_Connector_User_Manager::assignable_roles()` and the `forbidden_promote_users` and `forbidden_role` errors (#431).
- R24QA-02: `AI_Site_Connector_Application_Passwords::ensure_site_lock_saved()`, the `site_lock_failed` (500) error and the `application_password_site_lock_failed` audit event (#434).
- R24UX-01: stale MCP preset rows carry `routes_added` and `routes_removed`; the `missing` and `removed` counts and WP-CLI output are unchanged (#434).
- R24QA-01: WP-CLI `warn_csv_cut_off()` and `next_page_hint()` helpers, shared with `recent-changes` (#430).

### Changed

- R24API-01: The rollback_content catalog entry declares `read_content` in `dry_permissions`; its description says dry runs need `read_content` and real runs need `write_content`; docs/FEATURES.md is regenerated (#433).
- R24API-02: MCP `initialize` instructions say content tools only dry-run (in read-only mode or with `write_content` off) only when `read_content` is on; otherwise they say the content tools are unavailable, dry runs included (#433).
- R24API-03: The resource-read audit message sanitizes the URI as the error path does (#433).
- R24UX-01: The Credentials notice lists each stale MCP preset password (user, name, release it was saved before, routes added with write routes marked, routes removed), and the refresh goes through `Admin_Confirm::require_confirmation()`; only passwords that pass `authorize_target()` are listed and refreshed (#434).
- R24UX-02: The live sign-in check comes back to Connection with the tested user selected and the user search kept; a "Find another user" search with a single database match preselects that user (#432).
- R24UX-03: The Updates card's queued status mentions "Check for updates now" only to users who can see that button (#432).
- R24UX-04: Disabled Generate Connection Pack, Purge all caches now and Download export buttons are described (`aria-describedby`) by the notice that explains why (#434).
- R24UX-05: Each user's Application Password table is named by that user's heading (`aria-labelledby`) (#434).
- R24UX-06: The plugin removal help shows `wp user delete` in `<code>` instead of Markdown backticks (#432).
- Internal: the POT is regenerated for the new admin strings (#431, #432, #434).
- Internal: unit and integration tests for the wizard role gate, the rollback access gate, the MCP instructions and resource URI, the site lock check, the preset refresh confirmation, the admin a11y attributes and the CLI CSV warnings; the Connection, Audit, App Passwords and Diagnostics admin snapshots are updated (#430–#434).

### Fixed

- R24QA-01: WP-CLI redirects, media-audit, content-inventory and broken-links CSV exports were cut off silently; finishes R23API-03 (#430).
- R24QA-03: rollback_content real runs answered conflict, no-op and restore validation checks before checking `write_content`, unlike update_content (R23QA-02) (#433).
- R24API-02: MCP instructions promised dry runs to callers with `read_content` off, where dry runs are refused (#433).
- R24API-03: `wp://post/5\n` was read as post 5 (#433).
- R24UX-02: The live sign-in check lost the tested user and the search (#432).
- R24UX-03: The Updates status named a button that users without `update_plugins` cannot see (#432).
- R24UX-06: The plugin removal help showed stray Markdown backticks (#432).

### Security

- R24SEC-01: A role with `manage_options` and `create_users` but without `promote_users`, or whose `editable_roles` filter leaves out Administrator, could create an Administrator account through the Setup Wizard (#431).
- R24SEC-02: rollback_content compared the snapshot with the post before any permission check, so dry runs revealed changed fields and old values to callers without `read_content` (#433).
- R24QA-02: When saving a required multisite site lock failed, Generate and Rotate returned a network-wide Application Password (fail open) (#434).

## [0.35.0] - 2026-12-24

Minor: the round 23 release after v0.34.0 (#424–#427). On multisite,
Application Passwords that a site admin generates or rotates for the AI
operator user are locked to that site. The `read_content` gate from
0.34.0 now also covers trash and media-metadata dry runs, real runs
check `write_content` before answering anything state-derived, and
tools/list, GET /tools, `wp_whoami` and the Abilities API report the
dry-run requirement. OpenAPI array query parameters are comma-separated,
`wp_list_posts`/`wp_list_pages` let `offset` win over `page`, WP-CLI
recent-changes CSV says when it is cut off, and the Diagnostics cache
purge card follows the switches. Read **Upgrade notes** before updating.

### Upgrade notes

- No routes or tools are removed.
- Multisite: an Application Password that a site admin who is not a
  super admin generates or rotates for the AI operator user (the
  site-admin carve-out) is locked to the current site. A blank Sites
  allowlist becomes this site, and an allowlist naming another site is
  refused with 400 `invalid_site_allowlist`. Rotating a password minted
  earlier (every site, or other sites listed) returns one locked to this
  site only. Super admins, users with `edit_user`, single sites and
  WP-CLI are unaffected (#425).
- Tool access with `read_content` off: MCP tools/list, GET /tools,
  `wp_whoami` and the Abilities API no longer offer update_content,
  edit_block, search_replace_content, trash_content or
  update_media_metadata when their write permission is off too (only
  dry runs were left, and those need `read_content`), and never offer
  batch_update_content (#427).
- Dry runs of trash_content and update_media_metadata need the
  `read_content` permission; the Access preview lists it under
  `dry_tools`. Media-metadata dry runs no longer check `upload_media`
  (#427).
- Real runs of update_content, edit_block and trash_content check
  `write_content` first, so a caller without it gets the permission
  refusal instead of `asc_conflict`, `no_op`, `asc_block_mismatch` or
  `asc_not_block_content` (#427).
- OpenAPI: array query parameters (`post_types` on
  `/export/recent-changes`, `post_ids` on `/diagnostics/page-builder`)
  are declared `style=form, explode=false` (`?post_types=post,page`).
  `SPEC_REVISION` is 8, so cached specs are rebuilt. Regenerate clients
  built from an earlier spec (#426).
- MCP `wp_list_posts` / `wp_list_pages`: when `offset` is given it wins
  over `page`, as in the REST paging rules (#426).
- Diagnostics: the cache purge card follows the Purge cache switch,
  read-only mode and the kill switch. Purge cache is off by default, so
  on a default site the card shows a notice and a disabled button (the
  button was already refused there) (#424).

### Added

- R23SEC-01: `AI_Site_Connector_Application_Passwords::required_site_lock()` and `locked_site_allowlist()`, and the `invalid_site_allowlist` (400) error (#425).
- R23QA-01: `dry_permissions` and `dry_run_always` tool catalog fields; the Access preview derives `dry_tools` from them (#427).
- R23QA-02: `AI_Site_Connector_Content_Update::access_gate()` (#427).
- R23UX-01: `AI_Site_Connector_Admin_Diagnostics::purge_blocked_message()` (#424).
- R23UX-02 / R23UX-03: `AI_Site_Connector_Cache::admin_report()` and `cloudflare_configured()`; the admin cache report has a Notes row (#424).

### Changed

- R23QA-01: tools/list, GET /tools, `wp_whoami` and the Abilities API refuse the content-editing tools whose remaining dry runs need `read_content`, and refuse batch_update_content whenever `read_content` is off; REST and MCP tool descriptions say dry runs need `read_content` (#427).
- R23API-01: OpenAPI array query parameters use `style=form, explode=false`; `SPEC_REVISION` 8 (#426).
- R23API-02: `wp_list_posts` / `wp_list_pages` send `page=1` when `offset` is given (#426).
- R23API-03: `wp ai-site-connector recent-changes --format=csv` prints `has_more` and `next_cursor` to stderr as a warning when the list is cut off; stdout stays pure CSV (#426).
- R23UX-01: The Diagnostics cache purge card says it follows the Purge cache switch, read-only mode and the kill switch, links to Permissions, disables the button while blocked and refuses with admin wording (#424).
- R23UX-02: The card says only the runtime object cache is cleared when a persistent object cache is present (#424).
- R23UX-03: The card says whether Cloudflare is configured and names the `AI_SITE_CONNECTOR_CLOUDFLARE_TOKEN` and `AI_SITE_CONNECTOR_CLOUDFLARE_ZONE_ID` wp-config.php constants (#424).
- Internal: the POT is regenerated for the new admin strings (#424, #425).
- Internal: unit, integration and multisite tests for the site lock, the dry-run access model, the trash and media dry-run gate, write-first real runs, OpenAPI array params, list paging, the CSV warning and the cache card; the Diagnostics and Connection admin snapshots are updated (#424–#427).

### Fixed

- R23API-01: Generated clients that sent repeated array keys lost all but the last post type or post id, because PHP keeps only the last repeated key (#426).
- R23API-02: `{offset:0,page:3}` returned page 3, and a valid `offset` with a large `page` got 400 `rest_post_invalid_page_number` (#426).
- R23API-03: WP-CLI recent-changes CSV output was cut off silently (#426).
- R23UX-02: An admin cache purge on Redis or Memcached sites always flashed a warning about `object_global`; it is now a success with a neutral note (#424).
- R23UX-03: The cache purge card pointed at Cloudflare plugin options that do not exist (#424).

### Security

- R23SEC-01: On multisite, a site admin could mint network-wide Application Passwords for the AI operator user through the site-admin carve-out; after the operator joined another site, that admin held a working credential there and could not revoke it (#425).
- R23SEC-02: trash_content and update_media_metadata dry runs returned current content to callers with `read_content` switched off; finishes R22SEC-04 (#427).
- R23QA-02: Real runs of update_content, edit_block and trash_content answered conflict, no-op and block-shape checks from current content before checking `write_content` (#427).

## [0.34.0] - 2026-12-24

Minor: the round 22 release after v0.33.0 (#418–#422). OAuth Bearer
AI clients can no longer rotate Application Passwords through the
plugin's own rotate-password route, their publishes and schedules are
audited, and their audit rows say they came from a Bearer token.
Recent-changes cursors are signed or sealed per user and cleaned up at
uninstall. Content dry runs, which echo current titles, diffs and block
markup, now need the `read_content` permission, and search-replace
`plan_token`s expire and are bound to the credential and site. The
OAuth protected resource metadata URL starts at the host root on
subdirectory installs, and Try it and the Connection Test are clearer.
Read **Upgrade notes** before updating.

### Upgrade notes

- No routes or tools are removed.
- Content dry runs: dry runs of `/content/update` and MCP
  `wp_update_content`, `edit_block` and `search_replace_content` need
  the `read_content` tool permission as well as `write_content`. Real
  runs still need only `write_content`. Because `batch_update_content`
  validates every item as a dry run, every batch call (dry or real)
  now needs `read_content`; without it each item reports
  `rest_forbidden_tool` and the batch returns `invalid_items`. The
  Access preview lists `read_content` under the new `dry_tools` field
  and in the batch `tools` (#422).
- Search-replace: `plan_token` is now `v2.<issued_at>.<hmac>`, bound to
  the user, Application Password and site. A token from 0.33.0 or
  earlier is refused with 409 `asc_plan_changed`, and a token older
  than an hour (filter `ai_site_connector_search_replace_plan_ttl`) is
  refused with 410 `asc_plan_expired`. Run the dry run again (#422).
- OAuth Bearer AI clients: `POST /credentials/rotate-password` refuses
  them with 403 `rest_forbidden_app_password_auth` and writes an
  `application_password_rotation_refused` audit row (#420).
- Audit log: rows written for an OAuth Bearer AI client carry
  `meta.auth = oauth2_bearer` and show "OAuth Bearer token (AI client)"
  as the credential. The Audit CSV export has a new trailing `auth`
  column; the existing columns keep their positions (#420).
- OAuth on subdirectory installs: the `WWW-Authenticate` header and the
  `oauth_protected_resource` discovery field now point at
  `https://host/.well-known/oauth-protected-resource/<path>/wp-json/…`
  (RFC 9728 section 3.1) instead of a URL under the subdirectory.
  Without a web-server rewrite that URL is a 404 from the web server;
  add the rewrite from docs/DISCOVERY.md or set the new
  `ai_site_connector_oauth_protected_resource_metadata_url` filter.
  Root installs are unaffected (#418).
- Recent changes: cursors issued from now on are signed
  (`YYYYMMDDhhmmss-ID.<sig>`) or sealed (`s<hex>`) for the caller. An
  unsigned cursor from 0.33.0 still works only when it names a post the
  caller can edit at its current modified time; any other hand-made
  cursor is a 400 (#419).

### Added

- R22API-01: `ai_site_connector_oauth_protected_resource_metadata_url` filter, and a subdirectory section with Apache and nginx rewrite examples in docs/DISCOVERY.md (#418).
- R22SEC-03: `AI_Site_Connector_Audit_Log::row_auth()`, a `meta.auth = oauth2_bearer` marker on audit rows from OAuth Bearer AI clients, and a trailing `auth` column in the Audit CSV export (#420).
- R22SEC-04: `AI_Site_Connector_Content_Update::read_gate()` and a `dry_tools` field in the Access preview (#422).
- R22SEC-05: `ai_site_connector_search_replace_plan_ttl` filter (default 3600 seconds) (#422).

### Changed

- R22UX-01: API Explorer Try it shows the route with the path values filled in, in the write confirmation and every status line, instead of the route regex (#418).
- R22UX-02: Try it refusals (bad path value, allowlist, query, body, missing confirmation) say why in the status line and the screen-reader announcement (#418).
- R22UX-03: Connection Test shows the REST base and the MCP endpoint (`/mcp`) with separate labels; the route check is renamed "Plugin REST routes registered" (#418).
- R22SEC-03: The Audit tab shows "OAuth Bearer token (AI client)" as the credential for rows from OAuth Bearer AI clients (#420).
- R22SEC-04: Dry runs of update_content, edit_block, batch_update_content and search_replace_content need `read_content`; README permission rows are updated (#422).
- R22SEC-05: Search-replace `plan_token` uses the batch v2 format `v2.<issued_at>.<hmac>` (#422).
- Internal: the POT is regenerated for the new admin strings (#418, #420).
- Internal: unit and integration tests for the Bearer rotate refusal, Bearer publish auditing, the audit `auth` marker, signed and sealed cursors, the uninstall sweep, the dry-run read gate, the plan_token format and the subdirectory metadata URL; the Connection Test admin snapshots are updated (#418–#420, #422).
- Internal (R22QA-04): the remaining date-reading unit and integration tests no longer flake when a run crosses UTC midnight or Kiritimati local midnight (#421).

### Fixed

- R22SEC-02 / R22QA-02: Publishes, private publishes and schedules by OAuth Bearer AI clients wrote no `content_published` audit row, set no scheduled tag and did not reach the webhook (#420).
- R22API-01: On subdirectory installs the OAuth protected resource metadata URL put `/.well-known` after the subdirectory instead of right after the host (#418).
- R22API-02: A recent-changes page ending on a hidden post wrote a new transient on every call; sealed cursors store nothing, and the fallback without libsodium reuses one transient per position (#419).
- R22QA-03: Uninstall left recent-changes cursor transients behind (#419).

### Security

- R22QA-01 / R22SEC-01: An OAuth Bearer AI client could mint Application Passwords through `POST /credentials/rotate-password` (#420).
- R22SEC-03: Audit rows from OAuth Bearer AI clients looked like cookie, WP-CLI or cron activity (#420).
- R22SEC-06: A hand-made recent-changes cursor could bypass the hidden-row token, so `has_more` and `omitted_forbidden` could be used to binary-search hidden posts; cursors are now signed or sealed per user (#419).
- R22SEC-04: Dry runs returned current titles, diffs, block markup and search-replace matches to callers with the read_content permission switched off (#422).
- R22SEC-05: Search-replace `plan_token`s never expired and were not bound to the Application Password or site (#422).

## [0.33.0] - 2026-12-24

Minor: the round 21 release after v0.32.0 (#410–#415). AI clients
signed in with an OAuth Bearer token on a site that advertises
`oauth2_bearer` now get the same kill switch, read-only mode, rate
limits and credential-minting guards on WordPress core routes as
Application Password clients. The diagnostics sign-in probe no longer
follows redirects while sending a password. Recent changes can be paged
with `has_more` and `next_cursor`, MCP list methods reject a cursor the
server never issued, and `GET /tools` shows the last AI request time
only to administrators. Rotate asks for confirmation without
JavaScript, and a webhook save that both sets and removes the secret is
refused. Read **Upgrade notes** before updating.

### Upgrade notes

- No routes or tools are removed.
- OAuth Bearer AI clients: on a site with an OAuth authorization server
  configured, a signed-in request with `Authorization: Bearer` and no
  Application Password or cookie session is treated as an AI request on
  `/wp/v2/*` and `/batch/v1`. The kill switch (503), read-only mode (403
  on writes) and the rate limits now apply to it, and it can no longer
  create, change or delete Application Passwords or set a login
  password, email or roles. A site whose OAuth or JWT plugin has no
  issuer configured here can opt in with the new
  `ai_site_connector_is_bearer_ai_request` filter. Refusal messages
  still say "Application Passwords cannot …" for these clients; the
  error code and status are correct (#412).
- Diagnostics: the sign-in check (connection-pack pre-flight,
  Connection Test, `wp ai-connector self-test`) no longer follows
  redirects while sending an Application Password. Any 3xx answer is
  reported as a fail naming the redirect host; a site whose REST URL
  redirects (for example http to https, or to another host) now fails
  this check instead of passing (#413).
- Recent changes: `/export/recent-changes`, MCP `wp_recent_changes` and
  `wp ai-connector recent-changes` are ordered newest first by modified
  time, then by ID, and return `has_more` and `next_cursor`. Pass
  `cursor` (`--cursor` in WP-CLI) to fetch the next page. Rows the
  caller cannot edit still count toward the page, so use `has_more`,
  not `count < limit`, to tell whether more rows exist. An invalid,
  expired or other user's cursor is a 400 `rest_invalid_param` (#414).
- MCP: `tools/list`, `resources/list`, `resources/templates/list` and
  `prompts/list` answer -32602 `Invalid params: unknown cursor` for any
  `params.cursor` other than an empty string, instead of returning the
  first page (#414).
- `GET /tools` returns `last_successful_request` only to users with
  `manage_options` (#414).
- Rotate: with JavaScript off, Rotate shows a server-side confirmation
  page instead of replacing the password at once. Scripts that POST the
  Rotate form directly must add `ai_site_connector_confirmed=1` (#410).
- Webhooks: saving a new secret with "Remove the stored secret" ticked
  is refused and nothing is saved (#410).

### Added

- R21SEC-01: `AI_Site_Connector_Permissions::is_bearer_ai_request()` and `is_ai_request()`, the `ai_site_connector_is_bearer_ai_request` filter, and an `auth` field (`oauth2_bearer` or `application_password`) on `ai_credential_blocked` audit rows (#412).
- R21API-01: `cursor` input and `has_more` / `next_cursor` output on `/export/recent-changes`, MCP `wp_recent_changes` and `wp ai-connector recent-changes --cursor`; the WP-CLI table footer says how to continue (#414).

### Changed

- R21UX-03: Diagnostics no longer calls the site capability report safe to paste publicly; it names the admin email, username, roles and server paths it contains (#413).
- R21UX-04: Help text for the webhook secret and format, digest recipients, API Explorer query and body, and Access preview route and post fields is linked with `aria-describedby` (#410).
- R21UX-05: The API Explorer body label names DELETE, which also sends the body (#410).
- R21UX-06: The no-JS Reset to defaults confirmation page no longer mentions unsaved changes (#410).
- R21SEC-03 / R21API-01: OpenAPI documents the `GET /tools` response (with `last_successful_request` marked admin-only) and the recent-changes paging fields; docs/FEATURES.md and docs/DISCOVERY.md are updated (#412, #414).
- Internal: `bin/ci-local-wp.sh` runs the integration suite, the admin HTML snapshots and Official Plugin Check locally against a throwaway MySQL; `tests/runtime-smoke.sh` honours `TMPDIR`, `bin/build-release-zip.sh` takes `ASC_BUILD_DIR`, and `composer lint` skips `.tmp/` (#415).
- Internal: the release workflow waits up to 30 minutes for CI instead of 20 (R21QA-03, #411).
- Internal: unit and integration tests for the OAuth Bearer guards, the redirect-free sign-in probe, recent-changes paging, MCP list cursors and the admin fixes; admin snapshots, the route snapshot and the POT are updated (#410, #412–#414).

### Fixed

- R21UX-02: A webhook save with a new secret and "Remove the stored secret" both set silently dropped the new secret; it is now refused, and Generate secret unticks Remove (#410).
- R21API-01: Recent changes could not be fetched past the limit, and ties on modified time had no stable order (#414).
- R21API-02: MCP list methods ignored an unknown cursor and returned the first page; a list call rejected for its cursor is no longer counted as a list fetch, so it cannot swallow a pending `list_changed` (#414).
- R21QA-02: The R20UX-02 default-name tests failed when a run crossed UTC midnight (#411).

### Security

- R21SEC-01: OAuth Bearer AI clients skipped the kill switch, read-only mode and rate limits on core REST routes and `/batch/v1`, and could mint Application Passwords or change the login password or email (#412).
- R21SEC-02: The diagnostics sign-in probe followed redirects while sending the Application Password, so a redirect could hand it to another host and end in a false pass (#413).
- R21SEC-03: `GET /tools` showed the last successful AI request time to any signed-in caller (#414).
- R21API-01: A recent-changes cursor never reveals the ID or modified time of a post the caller cannot edit; such a page gets a user-bound server-side token instead (#414).
- R21UX-01 / R21QA-01: Rotate replaced an Application Password without confirmation when JavaScript was blocked (#410).

## [0.32.0] - 2026-12-22

Minor: the round 20 release after v0.31.0 (#401–#406). A route scope
with a mistyped method or an empty route is refused instead of being
widened to every method, and an IP allowlist, site guard or
`WP_TRUSTED_PROXIES` entry with a missing or non-numeric prefix no
longer matches every address. `content_published` now also records
posts an AI credential schedules or publishes privately. Onboarding
step 5 and the last request count only Application Password or OAuth
Bearer sign-ins. REST rotate-password answers client errors with 4xx,
the default App Password name gets a counter instead of colliding, and
Revoke, Reset, Prune and Rollback confirm even with JavaScript off.
Per-tool usage counts every call in an MCP batch, and OpenAPI documents
more 409s. Read **Upgrade notes** before updating.

### Upgrade notes

- No routes or tools are removed.
- Route scopes: an entry with an unknown method (`GTE`, `READ`,
  `GET,POST`, empty) or an empty route is refused by the Credentials
  form (`invalid_scopes`, marked on the scopes field) and by `wp
  ai-connector generate-password --scopes`, which then mints nothing.
  Code that saves scopes directly has bad entries dropped; a list with
  no valid entry is stored as a deny-all marker (`{method: NONE, route:
  /}`) instead of `[]`, which meant "no restriction". `GET:/` is still
  accepted. Passwords saved before this release with a mistyped method
  were already stored as `*` and are not repaired: review and re-save
  their scopes (#403).
- IP allowlists, the site guard and `WP_TRUSTED_PROXIES`: an entry whose
  prefix is missing or not 1 to 3 digits (`203.0.113.9/`, `1.2.3.4/x`,
  `1.2.3.4/ 0`, `1.2.3.4/+0`, `/`) never matches. Such an entry used to
  be read as `/0` and match every address; an allowlist with only
  malformed entries now denies every IP (#403).
- Audit and webhooks: `content_published` is also written when an AI
  request schedules a post (`post_status: future`, `scheduled_for`),
  again when WP-Cron publishes it (`scheduled_by_ai: true`), and when an
  AI request publishes a post as private. Hiding a public post (publish
  to private) is not recorded. Webhook receivers that treat every
  `content_published` as a live public post must check `post.status`.
  No new event type is added (#404).
- Onboarding step 5 and the Connection tab's last request are stamped
  only for requests that signed in with an Application Password or an
  OAuth Bearer token. The admin's API Explorer Try it, cookie REST calls
  from wp-admin and `wp ai-connector … --user=` no longer complete step
  5 or refresh the last request (#405).
- `POST /credentials/rotate-password` returns 400 (`invalid_input`,
  `invalid_name`), 403 (`https_required`, `app_passwords_unavailable`)
  or 404 (`invalid_user`, `password_not_found`) instead of 500 (#401).
- Revoke, Reset to defaults, Prune now and Rollback now show a
  server-side "Confirm …" page when JavaScript is off instead of running
  at once. With JavaScript on, the browser dialog stays the only prompt.
  Scripts that POST these admin-post forms directly must add
  `ai_site_connector_confirmed=1` (#406).
- Usage: buffer rows carry a `tools` map instead of a single `tool` key,
  and tools/call messages rejected by the protocol-version check are no
  longer counted (#404).
- The Export tab disables Download export while the Export manifest
  switch or the kill switch is off (#405).

### Added

- R20UX-02: `AI_Site_Connector_Application_Passwords::suggested_name( $user_id )`, `unique_name()` and `default_name_for()` (#401).
- R20QA-03: help paragraphs `ai_user_id_help` and `ai_app_name_help` on the Generate form, linked with `aria-describedby` (#401).
- R20QA-01: `ERROR_STATUS` map for the rotate-password refusals (#401).
- R20SEC-01: `AI_Site_Connector_App_Password_Meta::validate_scopes()` and the `DENY_ALL_SCOPE` marker; `invalid_scopes` error (#403).
- R20API-01: `AI_Site_Connector_MCP_Server::take_tool_calls( $request )` (#404).
- R20SEC-03: `_ai_site_connector_ai_scheduled` post meta, removed on uninstall (#404).
- R20UX-05: `AI_Site_Connector_Admin_Confirm::require_confirmation()` and the no-JS confirmation page (#406).

### Changed

- R20SEC-03: `content_published` also records AI-scheduled posts (when scheduled and when WP-Cron publishes them) and AI private publishes; docs/WEBHOOKS.md is updated (#404).
- R20UX-01: Onboarding step 5 and the last request count only Application Password or OAuth Bearer sign-ins, with WordPress 5.6 detected through `wp_rest_application_password_status` (#405).
- R20QA-02: OpenAPI documents 409 on `POST /redirects`, `POST /redirects/delete` and `POST /credentials/rotate-password`; the shared Conflict description names `asc_redirect_exists` and `password_expired` (#401).
- R20UX-02: The Credentials form suggests a unique default name for the preselected user (only when the admin may manage that user); a submitted default name moves to a free counter, a typed name is never changed (#401).
- R20-01: Rotate is disabled, with a note naming the blocking plugin when known, for a user whose Application Passwords are off; Revoke still works (#401).
- R20UX-04: The Export tab explains that Download export follows the Export manifest and kill switches, links to Permissions, disables the button while blocked and flashes admin wording if a refused POST still arrives (#405).
- R20UX-03: Connection tab "Check for an AI credential" links name their tool in `aria-label` (#405).
- R20UX-06: The Docs quick start intro says which steps happen in the plugin and which in the AI client (#405).
- R20UX-05: Revoke, Reset, Prune and Rollback confirm server-side when JavaScript is off; `assets/admin.js` adds the confirmed flag after the dialog (#406).
- Internal: integration tests for rotate-password statuses, OpenAPI 409s, batched usage, AI-scheduled audits, the last-request gate and the no-JS reset; a coverage floor for the new confirm class; admin snapshots and the POT are updated (#401, #403–#406).

### Fixed

- R20UX-02: A second Generate on the same day was refused as a duplicate name; core's duplicate-name refusal now marks the name field (#401).
- R20QA-03: A refused Generate refilled an emptied name with the suggestion, and name and user refusals were not marked on their fields (#401).
- R20QA-01: REST rotate-password answered client errors with 500 (#401).
- R20-01: Rotate was offered for users whose Application Passwords were turned off by a per-user filter or a security plugin (#401).
- R20API-01: Per-tool usage counted only one tools/call per MCP JSON-RPC batch (#404).
- R20API-02: The usage tracker rebuilt the MCP tool catalog after each tools/call over an Application Password (#404).
- R20UX-01: The admin's own Try it, wp-admin and WP-CLI calls completed onboarding step 5 (#405).

### Security

- R20SEC-01: A route scope with a mistyped method was stored as `*` and allowed every method; one with an empty route was kept. Both are now refused or dropped, and a list with no valid entry denies every route instead of allowing all (#403).
- R20SEC-02: An IP allowlist, site guard or `WP_TRUSTED_PROXIES` entry with a missing or non-numeric prefix was cast to `/0` and matched every address (#403).
- R20SEC-03: AI-scheduled and AI private publications were missing from the audit log and webhooks (#404).
- R20UX-05: Destructive admin actions ran without confirmation when JavaScript was blocked (#406).

## [0.31.0] - 2026-12-21

Minor: the round 19 release after v0.30.0 (#393–#397). WP-CLI
`--format=csv` output is now RFC 4180-quoted and formula-neutralised on
every list command. Rotating an expired Application Password is refused
with `password_expired` instead of minting a password that is already
expired, and a refused Generate submission marks the rejected field. The
discovery file and `GET /tools` stop advertising MCP when
`AI_SITE_CONNECTOR_MCP_DISABLE` is set, OpenAPI documents the 409, 413
and 422 replies of content writes and media uploads, and mixed-case REST
paths get paging and the last-request stamp. A failed update check says
why and when automatic checks resume, Setup Wizard refusals stay on their
fields, and WP-CLI list commands gain the paging options of their MCP
tools. Read **Upgrade notes** before updating.

### Upgrade notes

- No routes or tools are removed.
- WP-CLI `--format=csv` (audit-log, media-audit, broken-links,
  recent-changes, terms, redirects, routes, taxonomies, list-snapshots,
  stuck snapshots, connection packs and saved scopes) is written by the
  plugin instead of WP-CLI: every header and cell is double-quoted,
  quotes are doubled, and a cell starting with `=`, `+`, `-` or `@`
  (also after leading whitespace or control characters) or with a tab,
  CR or LF gets a leading apostrophe. Scripts that parse the old
  unquoted CSV, or compare cell values such as negative numbers, must
  accept the quoting and the apostrophe. Table, JSON and YAML output is
  unchanged (#396).
- Rotating an expired Application Password (admin Rotate, `POST
  /credentials/rotate-password`, `wp ai-connector rotate-password`)
  returns 409 `password_expired` and mints nothing; the expired password
  is kept. Generate a new password with a future expiry, then revoke the
  expired one. On Expired rows the Rotate button is disabled (#393).
- With `AI_SITE_CONNECTOR_MCP_DISABLE` set, the discovery file's `mcp`
  object reports `enabled: false`, `http: null`, `protocol_version:
  null` and `protocol_versions: []`, and `GET /tools` lists every tool as
  `surface: "rest"` without `mcp_tool`. The `mcp.enabled` key is new and
  additive; `spec_version` stays `"1"` (#394).
- OpenAPI: content writes list 409 and media uploads list 409, 413 and
  422. `SPEC_REVISION` goes to 7, so cached documents are rebuilt (#394).
- Mixed-case plugin REST paths (such as `/AI-Site-Connector/v1/...`) now
  get the paging aliases and pagination block and update
  `last_successful_request` (#394).
- WP-CLI: `list-block-parts` takes `--page`; `list-comments` and
  `list-users` take `--limit`/`--offset`; `list-revisions` takes
  `--limit` (#396).
- Updates: the "Check for updates" flash no longer says "Try again in
  ~30 minutes"; it explains the failure. When the rollout settings hold
  back every release (`no_valid_release`), the result is a neutral info
  notice instead of an error (#395).

### Added

- R19API-01: `wp ai-connector list-block-parts --page`, `--limit`/`--offset` on `list-comments` and `list-users`, and `--limit` on `list-revisions`, matching their MCP tools (#396).
- R19API-02: OpenAPI shared responses `Conflict` (409), `PayloadTooLarge` (413) and `UnprocessableEntity` (422), attached through `EXTRA_ERROR_CODES` (#394).
- R19API-03: Discovery `mcp.enabled` (#394).
- R19SEC-01: Public `AI_Site_Connector_Content_Inventory::csv_safe_cell()` and `csv_line()`; `AI_Site_Connector_CLI::output_items()` (#396).
- R19UX-01: `rotate_button_state()` and `render_rotate_expired_note()` on the Credentials table (#393).
- R19UX-02: `generate_error_field()` and `generate_field_error()`; the Generate Form_State keeps the error code and text (#393).
- R19UX-03: `AI_Site_Connector_Updater::describe_error()`; failed checks cache the transport error text and `retry_at` (#395).
- R19UX-04: Setup Wizard `username_error()` and `admin_confirm_error()` (#395).

### Changed

- R19SEC-01: WP-CLI `--format=csv` output is RFC 4180-quoted and formula-neutralised on every list command (#396).
- R19UX-01: Rotating an expired Application Password returns 409 `password_expired` before anything is minted; the Rotate button is disabled on Expired rows with a note pointing to Generate (#393).
- R19API-02: OpenAPI documents 409/413/422 on the writes that return them; `SPEC_REVISION` 6 → 7 (#394).
- R19API-03: With `AI_SITE_CONNECTOR_MCP_DISABLE`, discovery withdraws the MCP URL and `GET /tools` lists every tool as REST-only (#394).
- R19UX-03: The Overview Updates card shows a "Check failed" or neutral "No release to offer" badge with the reason, retry time and code; the Installed Plugins row and the "Check for updates" flash use the same sentence; `plugins_screen_notice()` keeps info and warning notices (#395).
- R19UX-02: A refused Generate submission sets `aria-invalid` on the rejected field (expiry, IP allowlist, sites or scopes) and puts the error first in its description; the descriptions are linked with `aria-describedby` (#393).
- R19UX-04: An invalid Wizard username is kept as typed and marked on the Username field; a refused Administrator confirmation is marked on its own field (#395).
- Internal (R19QA-01): usage-counter and rotated-name tests no longer fail when a run crosses UTC midnight or the Kiritimati day rollover; no production code changed (#397).
- Internal: integration tests for the expired rotation, Generate field errors, OpenAPI error codes against registered routes, CLI/MCP option parity, the Plugins-screen row and the cached `retry_at`; the POT is regenerated (#393–#396).

### Fixed

- R19UX-01: Rotating an expired Application Password minted a new password that was already expired (#393).
- R19UX-02: Generate form errors appeared only as a page flash (#393).
- R19API-03: Discovery and `GET /tools` advertised an MCP endpoint that answered 404 when MCP was disabled (#394).
- R19API-04: Mixed-case plugin REST paths missed the paging aliases, the pagination block and the last-successful-request stamp (#394).
- R19UX-03: A failed update check gave no reason, and a rollout hold-back was shown as a failure (#395).
- R19UX-04: Wizard username and Administrator confirmation refusals were shown only at the top of the page, and an emptied username was refilled with the suggestion (#395).
- R19API-01: Some WP-CLI list commands lacked paging options their MCP tools accept (#396).

### Security

- R19SEC-01: WP-CLI `--format=csv` output was not formula-neutralised, so a post title, term, redirect or audit value starting with `=`, `+`, `-` or `@` could run as a formula when the file was opened in a spreadsheet. WP-CLI's own writer also let a backslash-quote close a cell early. CSV is now written with the plugin's RFC 4180 writer and the audit-log neutralisation rule (#396).

## [0.30.0] - 2026-12-21

Minor: the round 18 release after v0.29.0 (#383–#390). The single-post
export and the ACF fields reader now honour the content inventory's
post-type allowlist, the Setup Wizard and `create_user()` require
`create_users`, and setting a featured image from a media upload needs the
update content switch and records the previous thumbnail. Where the
connector is inactive, the site guard's own refusal codes now reach
clients, and a refusal inside `/batch/v1` on WordPress 5.6 is a 403
instead of a fatal error. `recent-changes` rejects an unparseable `since`,
OpenAPI documents `GET`/`DELETE /mcp` as 405, MCP audit rows name the
object a tool acted on and the tool catalog is built once per MCP request.
wp-admin shows when the connector is disabled with WP-CLI, and the
Permissions intro, Audit retention form, API Explorer live region and
Wizard email errors are fixed. Read **Upgrade notes** before updating.

### Upgrade notes

- No routes or tools are removed.
- `export_page_content` (REST `GET /export/page/<id>`, MCP
  `wp_export_page`, the `wp://post/{id}` resource, WP-CLI `export-page`)
  and `acf_fields` (REST, MCP and WP-CLI) refuse a post whose type is not
  in `AI_Site_Connector_Content_Inventory::allowed_post_types()`, such as
  a privacy request (`user_request`) or a hidden plugin type, with the
  same 404 `rest_post_invalid_id` as an unknown id. Clients that read
  those types through these tools must stop (#389).
- Setup Wizard: creating a user needs the `create_users` capability. On
  multisite a site administrator without it (the network has "Add New
  Users" off) no longer gets the create form and sees a notice instead;
  `AI_Site_Connector_User_Manager::create_user()` returns
  `forbidden_create_users` for such callers. Single-site administrators
  and WP-CLI `wp ai-connector create-user` are unaffected (#390).
- Media upload: `set_featured_image` on `wp_upload_media`,
  `wp_upload_media_inline` and WP-CLI uploads needs the `write_content`
  (update content) tool switch, the same switch `wp_update_content`
  checks for `featured_image`. Without it the upload still succeeds, the
  thumbnail is left alone and the result carries a `Featured image not
  set: ...` warning. The `media_uploaded` audit row records
  `previous_thumbnail` and `featured_image_set`, readable through the
  audit-log tool, so the old image can be restored by hand with
  `wp_update_content featured_image`; no content snapshot is taken (#384).
- `recent-changes` (REST, MCP `wp_recent_changes`, WP-CLI) returns 400
  `rest_invalid_param` (`param: since`) for a `since` value `strtotime()`
  cannot parse, instead of dropping the filter and listing everything
  (#389).
- Site guard: where the connector is inactive, clients now get the
  guard's own codes (`rest_application_password_expired`,
  `rest_forbidden_scope`, `rest_forbidden_ip`, `rest_forbidden_site`)
  instead of 401 `rest_not_logged_in`. This closes the known gap noted in
  0.28.0 and 0.29.0. The guard file keeps `Version: 3` and is reinstalled
  on the first request after the update (#388).
- MCP audit rows: `target_type`/`target_id` now name the object a tool
  acted on (the created attachment for uploads, `redirect` for redirect
  create and delete, the single updated attachment for media metadata);
  tools whose arguments do not name a post no longer get a post target.
  `requested_id` on a failed upload is 0 instead of the parent post id.
  Audit consumers that relied on the old post target must update (#385).
- OpenAPI: `GET` and `DELETE /mcp` are documented as 405
  `asc_mcp_method_not_allowed` with an `Allow` header instead of 200, and
  the `POST /mcp` 200 also lists `text/event-stream`. `SPEC_REVISION` goes
  to 6, so cached documents are rebuilt (#383).
- Kill switch: while `wp ai-connector disable` is in effect, every
  wp-admin tab shows an error notice with who turned it off and when, and
  Overview and Connection Test show a red row. The Diagnostics report
  gains `rest_mcp.disabled`. The switch is still changed only with WP-CLI
  (#387).

### Added

- R18UX-01: `AI_Site_Connector_Admin_Page::kill_switch_notice_html()` and `kill_switch_state()`; `AI_Site_Connector_Admin_Connection::kill_switch_check()`; a "Connector" row on Overview, a "Connector switch" row on Connection Test, the switch state on the Permissions tab and `rest_mcp.disabled` in Diagnostics (#387).
- R18SEC-02: `AI_Site_Connector_User_Manager::current_user_may_create()` and the `forbidden_create_users` error (#390).
- R18UX-04: A permanent `#asc-try-it-status` live region (`role="status"`) outside the hidden API Explorer response panel; `setStatus()` in `assets/admin.js` (#386).
- R18UX-03: `AI_Site_Connector_Admin_Audit::retention_form_state()` (#386).
- R18-01 / R18QA-02: Site guard `ai_site_connector_site_guard_resolve_user()` on `rest_authentication_errors` (priority 85) and `ai_site_connector_site_guard_error_response()` (#388).
- R18SEC-03: `previous_thumbnail` and `featured_image_set` in the `media_uploaded` audit meta, both in `public_meta_keys()` (#384).
- R18API-02: Per-tool MCP audit target maps (`AUDIT_RESULT_TARGETS`, `AUDIT_ITEM_TARGETS`, `AUDIT_ARG_TARGETS`, `AUDIT_UNTARGETED_ARGS`) with a drift-guard test (#385).

### Changed

- R18API-01: `recent-changes` returns 400 `rest_invalid_param` for an unparseable `since` on REST, MCP and WP-CLI (#389).
- R18API-03: OpenAPI `GET`/`DELETE /mcp` are 405 with an `Allow` header; `POST /mcp` 200 lists `text/event-stream`; `SPEC_REVISION` 5 → 6 (#383).
- R18API-02: MCP `audit_target()` and `requested_id` follow the per-tool maps instead of treating any `id`/`post_id` argument as a post (#385).
- R18QA-04: An MCP request (including a batch) builds the tool catalog once instead of up to three times; nothing is memoized across requests (#385).
- R18QA-03: The glued `?rest_route=` query split matches the namespace case-insensitively, like core's routing (#383).
- R18UX-02: The Permissions intro says a tool switch cannot grant more than the user's WordPress capabilities allow; it said the reverse (#387).
- R18UX-03: When a filter locks the audit retention window, the number input is disabled too and shows the effective window (#386).
- R18UX-04: The visible `#asc-try-it-meta` is no longer a live region; the response wrapper is described by it (#386).
- R18UX-06: Setup Wizard `invalid_email` / `email_exists` refusals set `aria-invalid="true"` on the Email field and put the error first in its help text (#390).
- R18SEC-02: The Setup Wizard shows a notice instead of the create form without `create_users` (#390).
- Internal (R18QA-01): `tests/runtime-smoke.sh` and `tests/multisite/site-guard.sh` check over real HTTP that the guard refuses AI credential management (including through `/batch/v1`) while a human password still works; the `site-guard-shim.php` test shim is removed (#388).
- Internal (R18QA-03): `tests/runtime-smoke.sh` checks glued `?rest_route=` queries over real HTTP (#383).
- Internal: integration tests for the export allowlist, `recent-changes`, MCP audit targets and catalog builds, and the kill switch; two new admin snapshot screens (`overview-disabled`, `connection-disabled`); the a11y run checks the Try it live region; the POT is regenerated (#383–#390).
- Internal (CI): `softprops/action-gh-release` 3.0.5 → 3.0.6 in the release workflow (#381).

### Fixed

- R18-01: Where the connector was inactive, every refused Application Password reached clients as 401 `rest_not_logged_in` instead of the guard's own code (#388).
- R18QA-02: On WordPress 5.6, a site guard refusal inside `/batch/v1` returned a raw `WP_Error` and caused a fatal error (#388).
- R18API-01: `recent-changes` silently ignored an unparseable `since` and echoed it back (#389).
- R18API-02: MCP audit rows logged a redirect id or an upload's parent post as the target post (#385).
- R18API-03: OpenAPI listed `GET`/`DELETE /mcp` as 200 and omitted the event-stream reply (#383).
- R18QA-03: Glued `?rest_route=` queries were not split for a mixed-case namespace (#383).
- R18UX-01: With the kill switch on, wp-admin showed every tool as Denied and the Overview checks green with nothing saying why (#387).
- R18UX-03: The audit retention form re-ran the retention filter, applied a transforming filter twice and treated a stored 0 as locked (#386).
- R18UX-04: The API Explorer's first Try it status was not announced, because the live region was inside the hidden response panel (#386).
- R18UX-06: Setup Wizard email errors were not tied to the Email field (#390).

### Security

- R18SEC-01: `export_page_content` and `acf_fields` skipped the post-type allowlist, so a user with `edit_post` could read privacy requests (`user_request`, including the requester's email) and hidden plugin types through REST, MCP, the `wp://post/{id}` resource and WP-CLI. They now refuse them with the same 404 as an unknown id, before the `edit_post` check (#389).
- R18SEC-02: On multisite, a site administrator without `create_users` could create network user accounts through the Setup Wizard. The wizard handler and `create_user()` now require `create_users`; WP-CLI stays trusted (#390).
- R18SEC-03: `set_featured_image` on a media upload changed a post's thumbnail without the update content switch and left no record of the old image. It now needs `write_content`, and the previous thumbnail is recorded in the audit log (#384).

## [0.29.0] - 2026-12-18

Minor: the round 17 release after v0.28.0 (#371–#373, #375–#378). The
must-use site guard (now Version 3) also stops AI and restricted
Application Passwords from managing Application Passwords or setting a
login password, email or roles where the connector is not running, and it
is refreshed after WP-CLI, cron and automatic updates and written
atomically. On plain-permalink sites the OpenAPI document and discovery say
how to join query parameters, and the plugin accepts the glued form. MCP
clients get `list_changed` after an upgrade changes the tools, and
`resources/read` refusals are no longer reported as internal errors. User
pickers reach users beyond the first 200 logins, the Credentials table
shows every scope, IP and (on multisite) site, the API Explorer response is
a named region, the release ZIP drops the operator guides, and the site
guard is covered by every CI gate. Read **Upgrade notes** before updating.

### Upgrade notes

- No routes or tools are removed.
- Site guard (Version 3): wherever the connector is not running, an AI
  credential (app_id `ai-site-connector`, the `ai_site_operator` role or a
  stored operator grant) or a password with an expiry, scopes, an IP
  allowlist or a site allowlist gets 403 `rest_forbidden_app_password_auth`
  for non-read requests to `/wp/v2/users/<id>/application-passwords` and
  for `password`, `email` or `roles` on `/wp/v2/users`, `/wp/v2/users/me`
  and `/wp/v2/users/<id>`. Before, such a password could mint an
  unrestricted Application Password there. Unrestricted human passwords,
  reads and other fields keep working. The
  `ai_site_connector_is_ai_credential` and
  `ai_site_connector_block_app_password_management` filters apply (#377).
- Site guard refresh: the guard is reinstalled on the first request after
  the connector version changes, so updates by WP-CLI, cron or
  auto-update no longer leave a missing or stale guard until someone opens
  wp-admin. The version is kept in the network option
  `ai_site_connector_site_guard_version`. The guard file is written
  through a unique temporary file that is checked before it is renamed
  into place (#377).
- Known gap (unchanged from 0.28.0): on a site where the connector is
  inactive, current WordPress core answers every refused Application
  Password with 401 `rest_not_logged_in`, so clients may not see the
  guard's own error codes there. The request is still refused (#378).
- Plain-permalink sites: OpenAPI `servers[0]` gains
  `x-rest-route-style: "query"` with a note to join query parameters with
  `&`, discovery gains `rest_route_style: "query"`, and the OpenAPI
  `SPEC_REVISION` goes to 5, so cached documents are rebuilt. A query glued
  onto `rest_route` with a second `?` is split back into parameters for
  this plugin's namespace. Output on pretty-permalink sites is unchanged
  (#375).
- MCP: after an upgrade that changes the tools, or when a plugin registers
  a post status or REST post type, each credential gets one
  `notifications/tools/list_changed` / `notifications/resources/list_changed`
  per list it fetched (#373).
- MCP `resources/read` refusals now use `-32001` (401/403), `-32003`
  (429/503, retry later), `-32002` (404) or `-32602` (other 4xx) instead
  of `-32603`; only other 5xx stay `-32603`. `error.data` still carries
  `uri`, `status` and the WordPress `code`. Clients that matched `-32603`
  for a denied read must update (#373).
- Credentials and Connection tabs: user pickers list AI users, users
  holding connector passwords, the preselected user and the current admin,
  with a "Find another user" search for anyone else, instead of the first
  200 logins. The Existing Application Passwords list no longer shows a
  non-AI user's personal passwords just because their login was among the
  first 200 (#376).
- Credentials table: the 4th and later scopes and IPs are in a "+N more"
  disclosure instead of a hover title; on multisite a new Sites column
  shows each password's site allowlist (#376).
- API Explorer: the Try it response container is a named region (#371).
- Release ZIP: the GitHub ZIP no longer ships the operator guides under
  `docs/`; the Docs tab links them on GitHub. `docs/RECOVERY.md` still
  ships (#372).

### Added

- R17SEC-01: Site guard Version 3: `rest_pre_dispatch` refusal of credential management by AI or restricted passwords where `AI_Site_Connector_App_Password_Meta` is not loaded, returned as a 403 response through `rest_convert_error_to_response()` where core has it, so `/batch/v1` refuses with 403 too (#377).
- R17QA-02: `AI_Site_Connector_App_Password_Meta::maybe_refresh_site_guard()` on `init` (#377).
- R17QA-04: `AI_Site_Connector_App_Password_Meta::write_site_guard()` (#377).
- R17API-01: `AI_Site_Connector_OpenAPI::split_glued_rest_query()` on the `request` filter; OpenAPI `servers[0].x-rest-route-style` and discovery `rest_route_style` on plain-permalink sites (#375).
- R17API-02: `AI_Site_Connector_MCP_Server::list_signature()`; `AI_Site_Connector_MCP_List_Changed::state()` is public (#373).
- R17API-03: `AI_Site_Connector_MCP_Server::resource_error_code()`, `JSONRPC_ACCESS_DENIED` (-32001) and `JSONRPC_RETRY_LATER` (-32003) (#373).
- R17UX-01: `AI_Site_Connector_User_Manager::list_candidate_users()`, `credential_holder_ids()`, `is_pickable()` and `has_connector_password()`; a "Find another user" GET search form on the Credentials and Connection tabs (#376).
- R17UX-03: Sites column on the multisite Credentials table; `credential_restrictions()` returns `sites` (#376).

### Changed

- R17API-02: The MCP list fingerprint also hashes `AI_SITE_CONNECTOR_VERSION` and the tool, post type and resource definitions (#373).
- R17API-03: MCP `resources/read` error codes follow the REST status; audit rows are still `mcp_resource_denied` (#373).
- R17API-01: OpenAPI `SPEC_REVISION` 4 → 5; `docs/DISCOVERY.md` documents `rest_route_style` (#375).
- R17UX-01: The Live sign-in check allowlist is `is_pickable()`; `authorize_target()` still applies (#376).
- R17UX-02: `render_short_list()` puts overflow items in a `<details class="asc-short-list-more">` (#376).
- R17UX-04: The audit pager, onboarding progress, "+%d more" and the partial-export warning use `_n()` (#376).
- R17UX-05: `#asc-try-it-result` has `role="region"` (#371).
- R17SEC-01 / R17QA-02: `docs/SECURITY_MODEL.md` describes the credential-management refusal and the refresh after updates (#377).
- R17-01: `bin/build-release-zip.sh` keeps only `docs/RECOVERY.md` from `docs/` in the GitHub release ZIP (GitHub ZIP 635,570 → 597,753 bytes on the v0.28.0 tree); the WordPress.org ZIP is unchanged (#372).
- Internal (R17QA-01): `tests/runtime-smoke.sh` checks over HTTP that the installed guard matches the template and refuses expired (401), scoped and IP-limited (403) passwords after deactivation; `tests/multisite/site-guard.sh` checks the same on a subsite without the connector, plus `rest_forbidden_site` (#378).
- Internal (R17QA-03): The site guard is analysed by PHPStan (level 5), has a 55% coverage floor, and is checked by the PHP server log gate, the integration error recorder and the release ZIP smoke test (#378).
- Internal: `tests/zip-upgrade-smoke.sh` checks the guard is reinstalled by `wp plugin update` alone (#377); `tests/wporg-package.sh` requires the GitHub ZIP's `docs/` to hold only `RECOVERY.md` and every file a runtime message names to ship (#372); the a11y run checks the shown Try it response (#371); admin snapshots and the POT are updated (#371, #376).

### Fixed

- R17QA-02: After an update by WP-CLI, cron or auto-update, the site guard stayed missing or stale until someone opened wp-admin (#377).
- R17QA-04: Concurrent guard installs shared one `.tmp` name and could publish a partial must-use plugin (#377).
- R17API-01: On plain-permalink sites, OpenAPI and GPT Actions clients appended queries with a second `?` and got `rest_no_route` (#375).
- R17API-02: MCP clients were not told the tool list changed after a plugin upgrade, a new post status or a new REST post type (#373).
- R17API-03: MCP `resources/read` reported a denied or missing resource as `-32603` internal error (#373).
- R17UX-01: User pickers stopped at the first 200 logins, so later AI users could not be picked (#376).
- R17UX-02: Overflow scopes and IPs were only in a hover title, out of reach for keyboard and screen-reader users (#376).
- R17UX-03: The multisite site allowlist was not shown on the Credentials table (#376).
- R17UX-04: Four count strings had no plural forms (#376).
- R17UX-05: The API Explorer response that gets focus after Try it was a generic element with a prohibited name, so screen readers announced nothing useful (#371).

### Security

- R17SEC-01: Where the connector was not running, an AI or restricted Application Password could create, change or delete Application Passwords, including an unrestricted one, or set a login password, email or roles, through core's `/wp/v2/users` routes. The site guard now refuses these with 403 `rest_forbidden_app_password_auth` (#377).

## [0.28.0] - 2026-12-18

Minor: the round 16 release after v0.27.0 (#361–#368). Expired, scoped and
IP-limited Application Passwords are now restricted outside the connector
too, through the must-use site guard (now installed on single sites as
well), MCP `tools/call`, `GET /tools` and the WordPress abilities refuse
arguments a tool does not declare, MCP accepts integer enums sent as digit
strings and declares `resources.listChanged`, every WP-CLI boolean flag
reads `--flag=false` as off, a refused webhook save keeps the form input,
the one-time pack link shows a friendly expired page, Rotate is disabled on
plain HTTP and the rotated-name suffix no longer grows, each admin tab has
its own document title, Copy buttons stay hidden without JavaScript, and
the JS tests and runtime smoke cover more. Read **Upgrade notes** before
updating.

### Upgrade notes

- No routes or tools are removed.
- Site guard: `wp-content/mu-plugins/ai-site-connector-site-guard.php`
  (guard v2) is now installed on single-site installs too, and stays after
  deactivation or deletion. Wherever the connector is not running (plugin
  deactivated, or a multisite site that does not run it), the guard refuses
  an expired Application Password (401
  `rest_application_password_expired`), one whose IP allowlist does not
  contain the client (403 `rest_forbidden_ip`) and any password with route
  scopes (403 `rest_forbidden_scope`; scopes fail closed there). Behind
  `WP_TRUSTED_PROXIES` with `X-Forwarded-For`, IP-limited passwords are
  refused unless the `ai_site_connector_request_ip` filter maps the client
  IP. If the guard cannot be installed, every restricted password hash
  (expiry, scopes, IP or site allowlist) is wrapped so it fails closed until
  the connector runs again. On multisite with per-site activation, a scoped
  password that used to work unrestricted on sites without the connector is
  now refused there (#368).
- MCP `tools/call`: an argument a tool does not declare is now an error
  (`isError`, code `asc_invalid_arguments`, "<key> is not a known
  argument") instead of being ignored, e.g. `excerpt` on `wp_update_post`
  or a mistyped `expected_modified`. Such keys never had any effect.
  Declared aliases such as `limit` and `offset` still work (#367).
- Tool schemas: the tools catalog, `GET /tools`, MCP `tools/list` and the
  WordPress abilities now advertise `additionalProperties: false` on every
  input schema with properties, and the abilities refuse undeclared
  arguments too (#367).
- MCP: integer and boolean enums compare the coerced value, so
  `wp_create_redirect` `status_code` `"302"` or `302.0` is accepted like
  the REST route (#367).
- MCP `initialize` declares `resources: {subscribe: false, listChanged:
  true}`; clients that listed resources or resource templates get
  `notifications/resources/list_changed` after an access change. The tools
  notification fingerprint is unchanged, so clients are neither re-notified
  nor missed on upgrade (#367).
- WP-CLI: every boolean flag now reads `false`, `0`, `no`, `off` and an
  empty value as off, not only `--apply`. Before, `--restore=false`,
  `--discard-all=false`, `--dry-run=false`, `--text-diff=false`,
  `--case-insensitive=false` and the other flags listed under Fixed were
  read as on. Scripts that passed `--flag=false` and relied on it being on
  must drop the value (#366).
- Audit tab: a refused webhook save (short secret or rejected URL) keeps
  the URL, format, events and V2-only input; the secret is never kept and
  must be entered again. The notice now starts "Webhook settings not saved"
  (#361).
- One-time connection-pack link: a browser POST after the download or
  after expiry gets the HTML "expired or already used" page (410) instead
  of raw JSON. API clients that do not ask for `text/html` still get the
  JSON `pack_token_invalid` error. The landing page sets `lang` and `dir`
  (#363).
- Credentials tab: on plain HTTP without `AI_SITE_CONNECTOR_ALLOW_HTTP`,
  Rotate is disabled with a note (Revoke still works). Rotated passwords
  are named with one translatable `(rotated YYYY-MM-DD)` suffix in the site
  timezone, replacing earlier suffixes instead of adding one per rotation
  (#364).
- Admin: each tab sets its own document title, e.g. "Audit Log ‹ AI Site
  Connector"; Copy buttons are hidden until admin.js runs, and the text
  above them stays selectable (#362).

### Added

- R16SEC-01: `ai_site_connector_site_guard_refusal()` in the must-use site guard (v2), with a self-contained CIDR matcher; `AI_Site_Connector_App_Password_Meta::is_restricted()` and a versioned guard state (`WRAP_RULES_VERSION`, `'2:0'` / `'2:1'`) that re-syncs once on upgrade (#368).
- R16API-01: `AI_Site_Connector_REST_Controller::closed_input_schema()`, applied by `tools_catalog()` to `input_schema` and `mcp.input_schema` (#367).
- R16API-04: MCP `resources.listChanged` and `notifications/resources/list_changed`; `AI_Site_Connector_MCP_List_Changed::observe()` keeps one fingerprint per list (tools, resources, resource templates) (#367).
- R16UX-01: `AI_Site_Connector_Audit_Webhook::take_form_input()` and `AI_Site_Connector_Admin_Audit::webhook_form_values()` (#361).
- R16UX-06: `AI_Site_Connector_Admin_Audit::clamp_audit_page()` (#361).
- R16UX-05: `AI_Site_Connector_Admin_Page::filter_admin_title()` on `admin_title`, and `title_with_tab()` (#362).
- R16UX-03: `AI_Site_Connector_Admin_App_Passwords::render_rotate_blocked_note()` (#364).
- R16UX-04: `AI_Site_Connector_Application_Passwords::rotated_name()` (#364).

### Changed

- R16API-01: `core_tools()` closes the five core proxy schemas, and the MCP server uses the catalog schema verbatim, so the catalog, `GET /tools`, `tools/list` and the abilities advertise one schema (#367).
- R16API-02: `validate_value()` checks integer enums on the `(int)` value and boolean enums on the coerced bool (#367).
- R16API-04: a JSON-RPC batch records every list it fetches (#367).
- R16UX-01: Webhook refusal notices start "Webhook settings not saved: …"; a rejected URL with a typed secret adds that the secret was not saved either (#361).
- R16UX-02: Landing-page responses are built by one helper for GET and failed browser POST; HTML is chosen only when `Accept` names `text/html` with q > 0 (#363).
- R16UX-07: Copy download URL, Copy connection-pack format, Copy prompt and Copy JSON render `data-asc-js-only hidden`, with a CSS rule that beats WP's `.button` display (#362).
- R16SEC-01: `docs/SECURITY_MODEL.md` describes what the guard enforces where the connector is not running (#368).
- R16API-03 / R16QA-01: `flag_true()` is the only boolean parser for WP-CLI flags (#366).
- Internal (R16UX-09): JS tests for the webhook Generate secret button, the destructive-form confirm gate and the Administrator row toggle (`tests/js/admin-secret-confirm-role.test.mjs`) (#365).
- Internal (R16QA-02): `tests/runtime-smoke.sh` logs `php -S` errors and fails on any PHP deprecation, warning, notice or fatal error from plugin code (`tests/php-server-log-check.sh`, allowlist `tests/runtime-smoke-log-allowlist.txt`) (#365).
- Internal: integration list_changed tests clear every list fingerprint and assert exactly one tools notification (#367); admin snapshots updated for the Copy buttons (#362); the POT is regenerated for the new strings (#361, #362, #364).

### Fixed

- R16API-03 / R16QA-01: WP-CLI boolean flags read `--flag=false` as on: `stuck-snapshots --discard-all` (with `--yes` discarded every stuck snapshot), `trash-content --restore`, `search-replace --case-insensitive` / `--text-diff`, `update-content`, `batch-update-content` and `edit-block --text-diff`, `refresh-mcp-preset --dry-run`, `terms --hide_empty`, `content-inventory --all`, `media-audit --all-items` / `--include-context`, `link-scan --all-links` / `--all`, `cache-purge --object-global`, `media-sideload --set-featured-image` / `--seo-social-image`, `access-preview --dry-run`, and `acf-fields --raw` (#366).
- R16API-01: MCP `tools/call` silently ignored undeclared arguments, so a mistyped concurrency guard key gave no protection (#367).
- R16API-02: MCP refused integer enum values sent as digit strings, e.g. `wp_create_redirect` `status_code` `"302"`, which REST accepts (#367).
- R16UX-04: Rotating an Application Password twice in one day failed on WordPress 5.7–6.7, which refuse a duplicate password name; `rotate()` now mints under a placeholder and renames after deleting the old password (#364).
- R16UX-04: Each rotation appended another `(rotated …)` suffix, dated in UTC and not translatable (#364).
- R16UX-03: Rotate was offered on plain HTTP, where it always fails (#364).
- R16UX-01: A refused webhook save lost every field the admin had typed (#361).
- R16UX-06: An audit log page past the end (stale bookmark, after a prune) showed "No events match the current filter" (#361).
- R16UX-02: Clicking the one-time pack Download button again, or after expiry, showed raw REST JSON (#363).
- R16UX-08: The one-time pack landing page had no `lang` or `dir` on its `html` element (#363).
- R16UX-05: Every admin tab had the same document title (WCAG 2.4.2) (#362).
- R16UX-07: Copy buttons were shown without JavaScript and did nothing (#362).

### Security

- R16SEC-01: An expired, scoped or IP-limited Application Password kept working without its limits wherever the connector was not running, such as a single site after deactivation or a multisite site without the connector. The must-use guard now enforces expiry, IP allowlists and scopes there, and restricted hashes fail closed when the guard cannot be installed (#368).

## [0.27.0] - 2026-12-17

Minor: the round 15 release after v0.26.0 (#349–#357). AI and restricted
Application Passwords can no longer set a login password, email or roles
through core's `/wp/v2/users` routes, the audit webhook forwards
credential-change refusals by default, MCP `wp_update_post` no longer
publishes a draft given `status` `future`, media tools that overwrite data
advertise `destructiveHint`, a non-string JSON-RPC `method` is `-32600`,
WP-CLI `--apply=false` is a dry run, the Credentials tab says plainly that
plain HTTP blocks generation, partial media-manifest downloads warn, the
Wizard no longer calls a taken username free, API Explorer Try it controls
wait for JavaScript, more audit rows are stored in English, and CI fails on
PHP deprecations. Read **Upgrade notes** before updating.

### Upgrade notes

- No routes or tools are removed.
- Users routes: a request authenticated with an AI credential (app id
  `ai-site-connector` or the AI Site Operator user), or with any Application
  Password that has an expiry, scopes, an IP allowlist or a site allowlist,
  can no longer set `password`, `email` or `roles` through a non-read
  request to core's `/wp/v2/users`, `/wp/v2/users/me` or `/wp/v2/users/<id>`.
  This includes creating a user with `POST /wp/v2/users`. It gets HTTP 403
  `rest_forbidden_app_password_auth` and an
  `application_password_management_refused` audit row with `meta.fields`.
  Reads and profile edits without those fields still work; the
  `ai_site_connector_block_app_password_management` filter still overrides
  (#356).
- Audit webhook: `application_password_management_refused` and
  `application_password_rotation_refused` are now in the default event
  filter. This only affects sites that never saved a custom event filter;
  a saved filter keeps its list until an admin ticks the new events (#353).
- MCP `wp_update_post`: `status` `future` is refused unless the new `date`
  argument (site timezone, ISO 8601), or the post's existing fixed date, is
  at least 2 minutes ahead; `date` is also sent as `date_gmt`.
  `wp_create_post` now needs the same 2-minute lead, and the error reads
  "status future needs a date at least 2 minutes in the future" (#355).
- MCP annotations: `wp_upload_media`, `wp_upload_media_inline` and
  `wp_update_media_metadata` now advertise `destructiveHint` true. Their
  `risk_level` stays `medium`. Clients that confirm destructive tools may
  now ask before calling them (#355).
- MCP: a request whose `method` is not a string gets `-32600` "Invalid
  Request: method must be a string" instead of a PHP warning and `-32601`
  (#355).
- WP-CLI: `--apply=false`, `--apply=no`, `--apply=0`, `--apply=off` and
  `--apply=` now run dry on every write command. Before, any non-empty
  value applied the write. Scripts that passed `--apply=false` and expected
  a write must pass `--apply` (#349).
- Credentials tab: on plain HTTP without `AI_SITE_CONNECTOR_ALLOW_HTTP`,
  Generate Connection Pack is disabled with an error and the fix (it already
  failed there); it is also disabled when Application Passwords are
  unavailable (#352).
- Export: the `X-ASC-Export-Partial` header is now ASCII only
  (`count=N; total=N; bytes=N; next_after_id=N`) and no longer carries
  translated text (#354).
- Audit log: rollback, pre-update backup, incompatible-update and
  package-verification failure rows are stored in English, with `WP_Error`
  codes instead of translated reasons. Older rows keep their stored text
  (#353).

### Added

- R15SEC-01: `AI_Site_Connector_Permissions::account_credential_fields()`; `check_app_password_management()` and `require_no_app_password_management()` take an optional `$params` argument (#356).
- R15API-01: `date` argument for MCP `wp_update_post`; `AI_Site_Connector_MCP_Server::update_post_body()`, `is_future_date()` and `FUTURE_MIN_LEAD` (120 s) (#355).
- R15API-03: catalog `mcp` entries may set `destructive`, which `tool_definitions()` reads before falling back to `risk_level` (#355).
- R15API-02: `flag_true()` and `flag_value_true()` in the WP-CLI tool-commands trait (#349).
- R15UX-01: `AI_Site_Connector_Admin_App_Passwords::render_https_notice()` and `plain_http_label()` (#352).
- R15UX-02: `AI_Site_Connector_Admin_Export::note_partial_export()` and `PARTIAL_FLASH_TTL`; `flash()` / `flash_public()` take an optional TTL (default 60 s) (#354).
- R15UX-03: `AI_Site_Connector_Admin_Wizard::username_help()` (#351).

### Changed

- R15UX-01: Overview and Connection Test HTTPS badges read "Plain HTTP — Application Passwords cannot be generated" or "Plain HTTP — allowed by AI_SITE_CONNECTOR_ALLOW_HTTP (local development only)" instead of "not recommended"; with the constant, Credentials shows a warning (#352).
- R15UX-07: Overview next steps link each step to its tab, and the Revoke step says it is on the Credentials tab (#352).
- R15UX-02: The Export tab explains the item and time limit, `complete: false` and resuming with `after_id` (#354).
- R15UX-05: The Export tab's export-type radios sit in a fieldset with an "Export type" legend (#354).
- R15UX-04: API Explorer Try it controls and query/body fields stay hidden until admin.js runs, with a noscript note (#350).
- R15UX-06: The default "AI Agent" display name in the Wizard and `User_Manager::create_user()` is translatable (#351).
- R15UX-08: The Get Started "done with a warning" marker uses `#8a4b00` (6.11:1), meeting WCAG AA text contrast (#351).
- R15-02: `Backup_Manager::rollback_failed()` and `backup_failed()` take an English log message, `Updater::incompatibility()` returns a message and a log text, and `checksum_failed()` logs the error code (#353).
- Internal (R15QA-01): PHPUnit converts deprecations to exceptions with `error_reporting` -1, so the PHP 8.4/8.5 rows fail on a deprecation (#357).
- Internal (R15QA-02): integration cases fail on deprecations and warnings raised from plugin or test files (`asc_it_run_case()`); two unguarded `setAccessible()` calls are fixed (#357).
- Internal (R15QA-03): the stdio MCP bridge contract test installs `@modelcontextprotocol/sdk` from a committed lock (`tests/bridge/`, `npm ci`); a weekly `bridge-latest` drift job tests the newest SDK (#357).
- Internal (R15QA-04): CI runs every `tests/js/*.test.mjs` by glob (#357).
- Internal (R15-02): `AdminConventionsTest` follows helpers that pass a parameter to `::record()` and flags translated text handed to them (#353).
- Internal: Admin snapshots updated for the API, Credentials, Overview, Connection, Export and Audit screens (#350, #352, #353, #354); the POT is regenerated for the new strings (#350, #351, #352, #354, #356).

### Fixed

- R15API-01: MCP `wp_update_post` with `status` `future` published the post at once; a date less than a minute ahead also published at once (#355).
- R15API-04: A non-string JSON-RPC `method` raised "Array to string conversion" or got `-32601` (#355).
- R15API-02: WP-CLI write commands applied the change when given `--apply=false` or `--apply=no` (#349).
- R15UX-01: The Credentials tab offered Generate on plain HTTP, where generation is always refused, and badges called plain HTTP only "not recommended" (#352).
- R15UX-02: A partial media-manifest download gave no visible warning (#354).
- R15UX-03: The Wizard refilled a taken username under help text saying it was not taken (#351).
- R15UX-04: Try it controls were shown without JavaScript and did nothing (#350).
- R15UX-07: The Overview Revoke step pointed at the wrong tab (#352).
- R15-02: Rollback, backup, incompatible-update and checksum failure audit rows were stored in the admin's locale (#353).

### Security

- R15SEC-01: An AI or restricted Application Password could change the account's login password, email or roles, or create a user with a chosen password, through core's `/wp/v2/users` routes, keeping access after the password is revoked. These writes are now refused with 403 and audited (#356).
- R15-01: The audit webhook forwards `application_password_management_refused` and `application_password_rotation_refused` by default (#353).
- R15API-03: Tools that can overwrite featured images, social images or media metadata no longer claim `destructiveHint` false (#355).

## [0.26.0] - 2026-12-17

Minor: the round 14 release after v0.25.0 (#338–#345). Restricted and AI
Application Passwords can no longer manage Application Passwords through
core's `/wp/v2` routes, per-credential usage counters are bounded,
`/health` keeps version details for users who can edit posts, MCP turns
every thrown error into a JSON-RPC error and separates parse errors from
invalid requests, `wp_list_posts` lists attachments without a status, WP-CLI
`broken-links` can page, the API Explorer refuses invalid JSON bodies and
explains expired sessions, audit rows are stored in English, admin times
use the site timezone, code blocks are keyboard-reachable, completion
loads candidate posts in one query, and the coverage gate fails on
unlisted files. Read **Upgrade notes** before updating.

### Upgrade notes

- No routes or tools are removed and no tool arguments change.
- Application Passwords: a request authenticated with an AI credential
  (app id `ai-site-connector` or the AI Site Operator user), or with any
  Application Password that has an expiry, scopes, an IP allowlist or a
  site allowlist, can no longer POST, PUT, PATCH or DELETE core's
  `/wp/v2/users/<id>/application-passwords` routes. It gets HTTP 403
  `rest_forbidden_app_password_auth` and an
  `application_password_management_refused` audit row. GET, HEAD and
  OPTIONS still work, and unrestricted ordinary Application Passwords are
  unaffected unless the new `ai_site_connector_block_app_password_management`
  filter returns true. Agents that minted their own replacement password
  through core must now have an administrator do it (#344).
- Usage counters: per-credential usage now counts the registered route
  pattern (`/wp/v2/types/{type}`) instead of the raw path, and keeps at
  most 50 routes per day; extra routes and keys over 200 characters are
  counted under `(other)`. Existing counters are not rewritten (#344).
- `/health`: `wp_version`, `php_version`, `is_multisite`, `active_theme`
  and `active_plugin_count` are returned only to users who can
  `edit_posts`. Other signed-in users still get `authenticated`,
  `app_passwords` and their own `user` block, and the authenticated
  health audit row is unchanged (#344).
- MCP errors: an exception or PHP error thrown in any method now returns
  `-32603` with only an `error_id`, and is audited as `mcp_tool_failed`,
  `mcp_resource_failed`, `mcp_prompt_failed`, `mcp_completion_failed` or
  `mcp_request_failed`; in a batch only that element fails. Valid JSON that
  is not an object or array (`5`, `"x"`, `true`, `null`) now gets `-32600`
  with id null instead of `-32700`; `-32700` is kept for invalid JSON.
  A `resources/read` result that cannot be JSON-encoded is a `-32603`
  error (`data.code` `ai_site_connector_result_not_encodable`) instead of
  a successful empty resource (#340).
- MCP `wp_list_posts`: with `post_type` `attachment` or `media` and no
  `status`, the status defaults to `inherit` instead of `publish`, which
  core's media route refused with HTTP 400. An explicit status still wins
  (#340).
- WP-CLI: `wp ai-connector broken-links` accepts `--offset` and
  `--after_id` (not both). The table summary line now ends with
  `next_offset=… next_after_id=…` (`none` on the last page or with
  `--all`); scripts that parse that line should allow the extra fields.
  JSON and CSV output are unchanged (#339).
- API Explorer: for a non-GET Try it, a non-empty body that is not a JSON
  object (malformed JSON, a bare value, a list, or `body[]`) gets HTTP 400
  `asc_explorer_invalid_body` and is not dispatched; before, it was
  dropped and the write ran without it. The browser checks the body before
  the confirmation (#341).
- Audit log: onboarding, API Explorer, MCP, abilities, diagnostics, backup,
  updater and credentials pre-flight rows are now stored in English, like
  every other audit row, instead of in the admin's locale. Older rows keep
  their stored text (#342).
- Admin text: Get Started step 5, the access preview and the expiry
  reminder email show site-local times with the timezone name instead of
  UTC or ISO 8601. The Rotate and Revoke confirmations now name the
  password and its user (#342, #343).

### Added

- R14SEC-01: `AI_Site_Connector_Permissions::check_app_password_management()` and `require_no_app_password_management()`, called from `rest_pre_dispatch`; the `ai_site_connector_block_app_password_management` filter and the `application_password_management_refused` audit action (#344).
- R14SEC-02: `AI_Site_Connector_App_Password_Meta::MAX_ROUTES_PER_DAY` (50), `OTHER_ROUTE_KEY` and `bounded_route_key()` (#344).
- R14API-02: `AI_Site_Connector_MCP_Server::METHODS` and `FAILURE_ACTIONS`, and the `mcp_resource_failed`, `mcp_prompt_failed`, `mcp_completion_failed` and `mcp_request_failed` audit actions (#340).
- R14API-04: `--offset` and `--after_id` flags for `wp ai-connector broken-links`, with `next_offset` / `next_after_id` in the table summary (#339).
- R14UX-01: `AI_Site_Connector_API_Explorer::decode_body()` and error code `asc_explorer_invalid_body` in docs/ERROR_CODES.md (#341).
- R14UX-05: `AI_Site_Connector_Onboarding::local_time()` (#342).
- R14UX-06: `AI_Site_Connector_Admin_Audit::next_run_time()`: "Next send" and "Next scheduled prune" read "in X (date)" or "overdue since date" (#342).
- R14UX-03: `AI_Site_Connector_Admin_App_Passwords::credential_action_text()` (#343).

### Changed

- R14API-03: The OpenAPI `/mcp` POST request body is `oneOf` a message or a batch array (`maxItems` 20, protocol versions 2024-11-05 and 2025-03-26), the 200 reply may be an array, the description lists every method including `prompts/*` and `completion/complete`, and the 403 response documents `asc_mcp_origin_forbidden` (#340).
- R14API-01: The `wp_list_posts` description states the attachment status default (#340).
- R14UX-07: Try it reports an expired session (`-1`), a signed-out admin (`0`) or a non-JSON server answer by its HTTP status, with the first 2000 characters of the body, instead of "network error" (#341).
- R14UX-02: The Try it response, agent prompt, diagnostics JSON preview and audit detail `<pre>` blocks have `tabindex="0"`, `role="group"`, an accessible name and a focus ring (#343).
- R14UX-03: Try it buttons are named "Try it: <route>"; Rotate and Revoke buttons are named "Rotate|Revoke <name> (<user login>)" (#343).
- R14UX-04 / R14QA-02: Audit `record()` messages are untranslated English (#342).
- R14UX-06: Admin counts use `_n()` plurals instead of "(s)", "REST test failed" and "Live sign-in check skipped" are whole translatable sentences, and the plural stale-preset notice is grammatical (#342).
- R14QA-01: MCP `completion/complete` primes the post cache for all candidates in one call instead of one `get_post()` query per candidate (up to 300); results are unchanged (#345).
- Internal (R14QA-03): `bin/check-coverage.py` fails when a reported file has neither a floor nor an `unfloored` entry, or has both. New floors for MCP completions, paging, the CLI tool-commands trait, network, audit digest and content inventory; six low-coverage files are listed as unfloored. No existing floor was lowered (#338).
- Internal (R14QA-02): `AdminConventionsTest::test_audit_messages_are_stored_in_english` fails on a gettext call inside, or assigned to a variable passed to, an audit `record()` call (#342).
- Internal (R14UX-08): `tests/js/admin-try-it.test.mjs` covers the Try it write confirmation, the one-request lock, tab keyboard handling and the copy fallback; the CI admin JavaScript step runs it (#341).
- Internal: Admin snapshots updated for the API, App Passwords, Connection, Diagnostics and Audit screens (#341, #342, #343); the POT is regenerated for the new strings (#340, #341, #342, #343, #344).

### Fixed

- R14API-01: `wp_list_posts` with `post_type` `attachment` or `media` and no status failed with HTTP 400 because it sent `status=publish` (#340).
- R14API-02: An exception in `resources/read`, `prompts/get` or `completion/complete` escaped the JSON-RPC envelope (#340).
- R14API-05: Valid JSON that was not a message was reported as a `-32700` parse error (#340).
- R14API-06: `resources/read` content that could not be JSON-encoded was recorded as a successful read with empty text (#340).
- R14API-04: `wp ai-connector broken-links` returned only the first page unless `--all` was used (#339).
- R14UX-01: A Try it body that was not valid JSON was silently dropped and the write ran without it (#341).
- R14UX-05: Get Started, the access preview and the expiry reminder email showed raw UTC or ISO 8601 times; the email said "day(s)" (#342).
- R14QA-02 / R14UX-04: Onboarding, API Explorer, credentials pre-flight, updater and other audit rows were stored in the admin's locale (#342).
- R14UX-02: Scrollable code blocks could not be reached or scrolled with the keyboard (#343).

### Security

- R14SEC-01: A restricted or AI Application Password could mint an unrestricted replacement (or revoke others) through core's `/wp/v2/users/<id>/application-passwords` routes. Writes there are now refused with 403 for AI credentials and for passwords with an expiry, scopes or IP/site allowlist, and audited (#344).
- R14SEC-02: Usage counters stored attacker-chosen raw paths as keys, so a caller could grow its user meta without limit. Keys are now the matched route pattern (dispatched handler first, then method), capped at 50 per day (#344).
- R14SEC-03: Any signed-in user could read WordPress and PHP versions, theme, plugin count and multisite from `/health`; these now need `edit_posts` (#344).
- R14API-02 / R14API-06: Exception details from failed MCP calls stay in the local audit meta and are never sent to the client (#340).

## [0.25.0] - 2026-12-17

Minor: the round 13 release after v0.24.0 (#328–#335). It adds MCP
`completion/complete` for prompt and resource-template arguments, bulk
Enable all / Disable all buttons and a Reset to defaults action on the
Permissions tab, a Query arguments field in the API Explorer, a way to
reopen the Get Started checklist, new-tab cues on admin links, a Wizard
Administrator confirmation that works without JavaScript, MCP tool
descriptions that match behaviour, and English digest audit rows. Read
**Upgrade notes** before updating.

### Upgrade notes

- No routes or tools are removed and no tool arguments change.
- MCP: `initialize` now declares `capabilities.completions` (`{}`) and the
  server answers `completion/complete`. It suggests post ids for the
  `seo_audit` / `safe_content_edit` `target` arguments and for
  `wp://post/{id}`, and public REST post types for
  `fix_broken_links.post_type`. Only posts the caller may read or edit are
  suggested, and route-scoped Application Passwords see only ids in scope.
  Unknown refs, arguments, or values that are not strings or exceed 200
  bytes get `-32602`. Completion calls are not audited, like the other list
  methods. Clients that used `completion/complete` to probe for an
  unknown method now get a result instead of `-32601` (#333).
- Permissions tab: new Enable all / Disable all buttons (JavaScript only;
  they change the checkboxes and you still click Save) and a Reset to
  defaults form with its own nonce and a confirm prompt. Reset writes the
  catalog defaults for the tool switches and records a
  `permissions_updated` audit row with `meta.reset = true`; global
  read-only mode and the core-routes switch are left unchanged (#328).
- Overview: once the Get Started checklist was completed or skipped,
  administrators see a **Reopen Get Started checklist** button. It sets the
  onboarding flag back and records an `onboarding_reopened` audit event
  (#331).
- Admin links that open in a new tab now carry `rel="noopener noreferrer"`,
  a screen-reader "(opens in a new tab)" cue and an external-link icon
  (#331).
- Setup Wizard: the Administrator confirmation row is no longer rendered
  `hidden`, so it is visible when JavaScript is off; `admin.js` still hides
  it unless Administrator is selected. Server-side validation is
  unchanged (#331).
- API Explorer: a new "Query arguments (optional)" field sends query
  arguments with any method, GET included. A query over 4096 characters
  gets HTTP 400 `asc_explorer_query_too_long`. Only argument names, never
  values, go into the audit row (#334).
- Audit digest: the `digest_settings_saved` and `digest_sent` audit rows
  are now stored in English, like every other audit row, instead of in the
  admin's locale at the time. Older rows keep their stored text (#335).

### Added

- R5API-29: `AI_Site_Connector_MCP_Completions` (`includes/mcp/class-mcp-completions.php`) and the `completion/complete` method: id-prefix, title or recent-post matching, at most 100 values, `hasMore`, and `total` omitted when the 300-candidate scan is cut short. README lists the method (#333).
- R5UX-25: `AI_Site_Connector_Permissions::default_switches()`, `reset_to_defaults()` and the `ai_site_connector_reset_permissions` admin-post handler (capability check, then its own nonce); the Enable all / Disable all bar with a polite status announcement (#328).
- R5UX-20: `AI_Site_Connector_Onboarding::reopen()` and the `ai_site_connector_reopen_onboarding` admin-post handler, with the Overview button (#331).
- R5UX-22: `AI_Site_Connector_Admin_Page::new_tab_cue()` and `render_new_tab_cue()` (#331).
- R5UX-24: API Explorer Query arguments field and `AI_Site_Connector_API_Explorer::parse_query()`; new error code `asc_explorer_query_too_long` in docs/ERROR_CODES.md (#334).

### Changed

- R5API-26: MCP and catalog tool descriptions match behaviour: `wp_purge_cache` names every cache layer flag and says `object_global` defaults to false; `wp_health` and `wp_site_info` list their real fields; `wp_list_plugins` / `wp_list_themes` list their fields and say admin only; previously unnamed arguments (`post_id`, `dry_run`, `text_diff`, the `wp_list_pages` paging and filter arguments) are named. docs/FEATURES.md is regenerated (#330).
- R5UX-26: The Wizard's Administrator confirmation row is not server-hidden and its input is not `required` server-side; a description says it is needed only for Administrator (#331).
- R5UX-27: The test-digest flash uses `_n()` plural forms for recipients and events (#335).
- Internal (R5API-30): Tests cap the `tools/list` descriptor JSON at 80,000 bytes (unit, about 57 KB today) and 90,000 bytes live, and allow `tools/list` at most two more route-map reads than `ping` (#330).
- Internal (R5UX-30): The dev-site admin audit (`bin/dev-site.sh audit`) runs axe-core on all 11 tabs at both widths with the CI gate's policy (WCAG A/AA serious or critical fail, best-practice report-only); `--no-axe` or `ASC_DEV_AUDIT_AXE=0` skips it and `ASC_DEV_AUDIT_AXE_FAIL_ON` sets the failing impacts. New `tests/a11y/dev-site-audit.test.mjs` in CI (#329).
- Internal (R5UX-29): The release-notes footer in `release-zip.yml` leads its Rollback line with the one-click rollback on the Overview Updates card, keeps reinstalling the previous ZIP as the fallback, and explains what a withdrawn release shows. `tests/ci/test_release_notes.py` checks the wording and that the footer never contains the withdraw marker (#329).
- Internal: `tests/js/admin-perm-bulk.test.mjs` runs the bulk buttons against a fake DOM in CI (#328).
- Internal: The health audit throttle tests wait past a fixed-window edge before polling, so a run that straddles the hour no longer fails (the plugin code is unchanged) (#332).
- Internal: Admin snapshots updated for the Permissions, API, Connection, Docs, Overview, Wizard and onboarding screens; the POT is regenerated for the new strings (#328, #330, #331, #334, #335).

### Fixed

- R5UX-24: The API Explorer could not send query arguments, so GET reads could not be paged or filtered (#334).
- R5UX-26: With JavaScript off, the Administrator role could not be chosen in the Wizard because its confirmation row stayed hidden (#331).
- R5UX-20: A completed or skipped Get Started checklist could not be brought back (#331).
- R5API-26: `wp_purge_cache` claimed every layer defaults to true although `object_global` defaults to false; `wp_health` claimed to return a role (#330).
- R5UX-27: Digest audit rows were stored in the admin's locale, and the test-send flash said "recipient(s)" / "event(s)" (#335).

### Security

- R5API-29: Completion suggests a post only if it is a public REST post type and the caller can `edit_post` it, or (prompt targets) it is published, not password-protected and readable. Prompt targets also need the `wp_get_post` tool; `wp://post/{id}` needs the export template readable and `edit_post`; route-scoped passwords get only ids whose own route is in scope. The kill switch returns the same 503 error as `resources/read` (#333).
- R5UX-25: Reset to defaults checks `manage_options` before its own nonce, refuses the Save form's nonce, and never relaxes global read-only mode (#328).
- R5UX-24: Explorer query keys are limited to `[A-Za-z0-9_.-]`, `_wpnonce`, `_method` and `rest_route` are dropped, the path allowlist still sees only the path, and the audit row stores argument names only (#334).
- R5UX-22: Every `target="_blank"` admin link has `rel="noopener noreferrer"` (#331).

## [0.24.0] - 2026-12-17

Minor: the round 12 release after v0.23.0 (#319–#325). It gives every
listing tool and plugin route one paging vocabulary (`limit`/`offset`,
with `per_page`/`page` as aliases) and a shared `pagination` block,
declares the bounds and status enums the core-proxy tools already
enforced, lists the MCP-only tools in `GET /tools`, rebuilds the OpenAPI
cache when plugins or routes change, puts the audit log above its
settings with a per-row details view, shows Connection and Credentials
dates in the site timezone and format, fixes Overview heading levels and
adds a Settings link on the Plugins screen. Read **Upgrade notes** before
updating.

### Upgrade notes

- No routes are removed. Some outputs gain fields, two core-proxy tools
  refuse values they used to clamp or pass through, and two admin screens
  change layout.
- Core-proxy schemas: `wp_list_posts` and `wp_list_pages` declare
  `per_page` (and its new `limit` alias) as 1–100 and `status` as an enum
  of the registered post statuses plus `any`; `wp_update_post` declares
  the non-internal statuses. `per_page=500` and unknown statuses now get
  `asc_invalid_arguments` instead of being silently cut to 100 rows or
  passed to core and returned as an opaque error (#325).
- Paging: every listing route and MCP tool accepts `limit` + `offset`,
  with `per_page` as an alias of `limit` and `page` as an alias of
  `offset` (`offset = (page - 1) * limit`). When both forms are sent the
  tool's native argument wins. Results gain a `pagination` block
  (`limit`, `offset`, `total` or `null`, `has_more`, `next_offset` or
  `null`); paged core-proxy results also gain `limit`, `offset` and
  `next_offset`. Existing arguments and fields are unchanged.
  `wp_woocommerce_products` accepts `offset` only as a multiple of
  `limit`; `wp_list_block_parts` still pages per type (#325).
- `GET /tools` now lists the 11 MCP-only tools (the core `/wp/v2` proxies
  and the in-process read tools) after the catalog, with
  `surface: "mcp"`, `mcp_tool`, `method`, `core_route` and `core_routes`
  and no `route` key. Every catalog entry gains `surface: "both"` or
  `"rest"`. Clients that assume every entry has a `route` must skip
  `surface: "mcp"` entries. Their allow verdict matches MCP `tools/list`,
  and they show `scope_off` when the credential cannot call `POST /mcp`
  (#323).
- `/openapi.json` is rebuilt when a plugin is activated, deactivated or
  updated, or when the plugin's route list changes (for example ACF or
  WooCommerce appearing), instead of serving a stale cached spec for up to
  an hour. Caches written by earlier versions are rebuilt on first
  request (#321).
- Audit tab: the Filter & export card and the Recent audit events table
  now come first; the Email digest, Webhook forwarder, Retention and
  Plugin removal cards move to an "Audit settings" section below, linked
  from the top of the tab. Forms, nonces and field names are unchanged.
  Each log row has a Details disclosure (#324).
- Dates: the Connection tab "Last successful request" and the Credentials
  "Expires" column use the site timezone and `date_format` /
  `time_format`, like Created and Last used, inside a `<time>` element
  with the UTC value (#322).
- Overview tab card titles are `<h2>` instead of `<h3>`; the look is
  unchanged. The Installed Plugins row gains a Settings link to Tools →
  AI Site Connector for users with `manage_options`, in both the GitHub
  and WordPress.org builds (#319).

### Added

- R5API-17: `AI_Site_Connector_Paging` (`normalize()`, `block()`, `block_from_result()`) with `rest_request_before_callbacks` / `rest_request_after_callbacks` hooks that map the `per_page`/`page` aliases onto `limit`/`offset` and add the `pagination` block on the plugin's listing routes; `paging_args()` declares the aliases with the same bounds as `limit` (#325).
- R5API-17: `limit` on the core proxies, `wp_list_comments`, `wp_list_users` and `wp_list_revisions`; `offset` on `wp_list_comments` and `wp_list_users`; `per_page`/`page` on `wp_network_sites`, the audit-log route and `wp_audit_log`; `per_page` and page-aligned `offset` on `wp_woocommerce_products` (#325).
- R5API-25: `GET /tools` entries for the MCP-only tools, a `surface` field on every entry, and `core_route` / `core_routes` on the MCP-only entries (#323).
- R5API-24: `AI_Site_Connector_OpenAPI::fingerprint()` and `cached_spec()`, and `invalidate_cache()` on `activated_plugin`, `deactivated_plugin` and `upgrader_process_complete` (#321).
- R5UX-23: Audit log Details column with the event ID, UTC time, full summary and message, credential name and UUID, IP hash, user agent and pretty-printed, redacted meta (#324).
- R5UX-21: `AI_Site_Connector_Admin_Page::plugin_action_links()` adds a Settings link on the Installed Plugins row (#319).
- R5UX-16: `AI_Site_Connector_Admin_Connection::last_request_html()`; R5UX-17: `expires_html()` on the Credentials table (#322).

### Changed

- R5API-15: `wp_list_posts` / `wp_list_pages` `per_page` declares `minimum` 1 and `maximum` 100, and `status` an enum from `get_post_stati()` plus `any`; `wp_update_post` `status` declares the non-internal statuses. Both fall back to WordPress's default statuses when `get_post_stati()` is unavailable (#325).
- R5API-25: `GET /tools` evaluates MCP-only tools with the same access check as MCP `tools/list`; `AI_SITE_CONNECTOR_MCP_DISABLE` hides them. README, docs/DISCOVERY.md and docs/FEATURES.md describe `surface` and `core_route` (#323).
- R5API-24: The cached OpenAPI document is served only when the version, generator revision, server URL and route fingerprint all match; the transient name is unchanged (#321).
- R5UX-19: The Audit tab renders the filter and log before an "Audit settings" section holding the digest, webhook, retention and removal cards (#324).
- R5UX-16, R5UX-17: Connection "Last successful request" and Credentials "Expires" use `format_local_time()` (#322).
- R5UX-13: Overview card titles (Site, Connectivity checks, Recommended next steps, Updates) are `<h2>` (#319).
- Internal (R5UX-13): The admin a11y check also runs axe `best-practice` rules, report-only; the blocking WCAG set is unchanged. New `tests/a11y/axe-rules.mjs` with unit tests wired into CI (#319).
- Internal: Admin snapshots updated for the Overview headings, Credentials dates, Audit tab layout and audit-log tool description; `render.php` normalises 64-hex hashes and the WP-CLI user agent (#319, #322, #324, #325).
- Internal: The POT is regenerated for the Settings link and Audit tab strings (#319, #324).
- Docs (R5API-17): docs/COOKBOOK.md documents the paging contract (#325).
- Docs (R5SEC-25): docs/SECURITY_MODEL.md documents multisite reach (site allowlist, MU site guard, `/network/sites`), Abilities exposure and which gates apply, and rate-limit coverage (#320).

### Fixed

- R5API-17: Listing tools used different paging names (`limit`/`offset`, `per_page`/`page`, cursors) with no shared result block; the audit-log route ignored `per_page`/`page` and returned the default 50 rows from offset 0 (#325).
- R5API-15: `per_page` above 100 was silently clamped and unknown statuses reached core as opaque errors (#325).
- R5API-25: `GET /tools` omitted the 11 tools available only through MCP (#323).
- R5API-24: `/openapi.json` served a stale spec for up to an hour after ACF or WooCommerce routes appeared or disappeared (#321).
- R5UX-16: The Connection tab showed "Last successful request" as raw ISO-8601 UTC (#322).
- R5UX-17: Credentials "Expires" used a hard-coded `Y-m-d H:i T` format (#322).
- R5UX-13: Overview card headings skipped from `<h1>` to `<h3>` (#319).

### Security

- R5UX-23: The audit row details view never shows the raw IP column; meta values under secret-looking keys and strings shaped like an Authorization header or Application Password are shown as `[redacted]`, non-JSON meta is withheld, and the preview is capped at 8 KiB on a UTF-8 boundary. It is shown only to users who can already read the log (#324).
- R5API-25: MCP-only tools in `GET /tools` report `scope_off` unless the credential may call `POST /mcp`, so the catalog does not overstate access (#323).

## [0.23.0] - 2026-12-16

Minor: the round 11 release after v0.22.0 (#308–#315). It requires
webhook secrets of at least 32 bytes and adds a Generate secret button,
audits authenticated `/health` polls at most once per actor per hour,
makes the self-update and audit digest notices say what went wrong, clears
the audit-log Plugin Check SQL warnings, makes `wp_list_block_parts` and
`wp_list_menus` report totals and truncation and `wp_list_users`
`post_count` count every REST post type, rejects invalid JSON-RPC ids,
audits failed MCP resource reads and dedupes repeated tool errors, and cuts
long ACF and WooCommerce text on UTF-8 character boundaries. Read
**Upgrade notes** before updating.

### Upgrade notes

- No routes are removed, but some outputs, audit rows and error codes
  change.
- Webhook secrets: saving a new secret shorter than 32 bytes is refused
  with `asc_webhook_secret_invalid` and the previous secret is kept (a
  blank field still means "keep"). An existing shorter secret, from the
  option or the `AI_SITE_CONNECTOR_WEBHOOK_SECRET` constant, keeps signing
  deliveries but the Audit tab shows a warning. The new Generate secret
  button fills the field with a random 64-character secret: copy it to the
  receiver before saving (#308).
- `GET /health`: authenticated polls write the
  `health_accessed_authenticated` audit row at most once per user and
  Application Password per hour, not on every poll. Change the window with
  the new `ai_site_connector_health_audit_interval` filter (`$interval,
  $user_id, $uuid`); `0` records every poll (#309).
- MCP JSON-RPC ids: a request whose `id` is null, a float (including
  `2.0`), a boolean, an array or an object is answered with `-32600`
  Invalid Request and `id: null`, inside batches too. Before, a null id was
  executed as a request. Notifications (no `id`) still get 202 (#313).
- MCP audit log: refused or failed `resources/read` calls are now audited
  as `mcp_resource_denied` / `mcp_resource_error`. Identical repeated
  `mcp_tool_error` / `mcp_resource_error` rows within the denial dedupe
  window (`ai_site_connector_audit_denial_limits` filter) are written once;
  the first occurrence is always kept and different errors are never
  merged (#313).
- MCP tool output that cannot be JSON-encoded now returns an `isError`
  result with code `ai_site_connector_result_not_encodable` (audited as
  `mcp_tool_error`) instead of an empty text block (#313).
- `wp_list_block_parts` takes a `page` argument (per type) and returns
  `page`, `per_type`, `totals`, `truncated` and `next_page`;
  `wp_list_menus` returns `navigation_total` and `navigation_truncated`.
  Lists are still capped at 100 rows per type, but a capped list no longer
  looks complete (#312).
- `wp_list_users` `post_count` counts posts of every `show_in_rest` post
  type, not only `post`, so authors of pages or custom post types no
  longer show 0 (#312).
- Admin notices: an incomplete self-update shows the reason the upgrader
  reported and links to the `update_failed` audit entries; saving audit
  digest recipients with an invalid address shows a warning naming the
  rejected entries (the valid ones are still saved) (#310).
- ACF field values and WooCommerce descriptions longer than the output
  limit are cut on a UTF-8 character boundary, so the truncated text can
  be a few bytes shorter than before and is always valid UTF-8 (#314).

### Added

- R5SEC-13: Webhook secret Generate secret button (Web Crypto, 64 random alphanumeric characters, no modulo bias), a weak-secret warning on the Audit tab, `AI_Site_Connector_Audit_Webhook::SECRET_MIN_LENGTH` and `is_weak_secret()`, and a `weak` flag in `secret_field_state()` (#308).
- R5API-22: Filter `ai_site_connector_health_audit_interval` (`$interval, $user_id, $uuid`) (#309).
- R5API-18: `wp_list_block_parts` `page` argument and `page`, `per_type`, `totals` (per type: `total`, `total_exact`, `returned`, `truncated`), `truncated` and `next_page` output; `wp_list_menus` `navigation_total` and `navigation_truncated` (#312).
- R5API-23: Audit actions `mcp_resource_denied` and `mcp_resource_error` (#313).
- R5UX-08: `AI_Site_Connector_Updater::update_audit_url()` and an `audit_url` flash extra rendered on the plugin page and the Installed Plugins notice (#310).
- R5UX-12: `AI_Site_Connector_Audit_Digest::parse_recipients()` returns `valid` and `rejected` recipients (#310).

### Changed

- R5API-22: Authenticated `/health` audit rows are throttled per user and Application Password with the atomic rate-limiter counter (`health-audit|<user>|<uuid>`); the counter rows are `asc_rl_*`, which the limiter sweep and uninstall already remove (#309).
- R5API-28: MCP request ids must be strings or integers; invalid ids are never echoed back in any error reply. A client error response with `id: null` is still accepted (#313).
- R5API-21: `AI_Site_Connector_Audit_Log::record()` dedupes `failure` rows whose action is in `DEDUPED_FAILURE_ACTIONS` like denials; the SEC-18 code is shared as `repeat_signature()` and `denial_limits()` (#313).
- R5API-20: `wp_list_users` `post_count` uses `count_many_users_posts()` over the same post types as `has_published_posts` (#312).
- R5API-18: `wp_block` parts are read in chunks of 200, ordered by title then ID, and counted up to 2000 posts read; past that `total` is a lower bound (`total_exact` false) (#312).
- R5SEC-24: Audit-log `recent()` and filtered `count()` pass the SQL template to `$wpdb->prepare()` inline with reviewed ignores, and an unfiltered `count()` runs one fixed `SELECT COUNT(*)` query (#311).
- R5UX-08: The self-update handler uses `WP_Ajax_Upgrader_Skin` so upgrader errors are collected (#310).
- Internal (R5SEC-24): The Plugin Check baseline drops the two audit-log UnescapedDBParameter rows and lowers the audit-log DirectQuery and NoCaching counts (#311).
- Internal (R5UX-08): One PHPStan baseline entry removed (#310).
- Internal: The release ZIP size budget is raised from 576 KiB to 640 KiB (#315).

### Fixed

- R5UX-08: The "Update did not complete" notice always showed the generic "Check the server error log" text because the upgrader skin never collected errors; it now shows the real reason (#310).
- R5UX-12: Invalid audit digest recipients were dropped silently with a plain "saved" notice (#310).
- R5API-18: `wp_list_block_parts` and the `wp_navigation` list in `wp_list_menus` stopped at 100 rows with no sign that more existed (#312).
- R5API-20: `wp_list_users` `post_count` was 0 for authors who publish only pages or custom post types (#312).
- R5API-27: ACF field values and WooCommerce short and long descriptions were cut with a byte `substr()`, which could split a multibyte character and break JSON encoding (#314).
- MCP tool output that `wp_json_encode()` rejects (INF/NAN, nesting too deep) returned an empty text block and was audited as a success (#313).

### Security

- R5SEC-13: Webhook secrets shorter than 32 bytes can no longer be saved, so signatures are not keyed with guessable secrets; existing short secrets are flagged (#308).
- R5API-22: Authenticated monitors can no longer grow the audit table and webhook queue without bound through `/health` polls (#309).
- R5API-28: Invalid JSON-RPC ids are refused and never echoed back (#313).
- R5API-23: Refused and failed MCP resource reads are now in the audit log; only `uri`, `code`, `http`, `reason` and `requested_id` are stored (#313).
- R5SEC-24: Audit-log queries clear Plugin Check's UnescapedDBParameter warnings; every caller value is bound (#311).

## [0.22.0] - 2026-12-16

Minor: the round 10 release after v0.21.0 (#299–#305). It limits outbound
sideload and webhook URLs to web ports, adds an option to send only the v2
webhook signature, gives the block outline route the same post-type and
scope rules as `wp_get_blocks`, hides deleted, spam and archived sites from
network members, makes WooCommerce product totals count only readable
products, makes MCP `tools.listChanged` follow credential expiry and
allowlist edits, adds WP-CLI commands for the remaining agent tools and the
MCP read tools, and improves API Explorer accessibility and audit prune
error reporting. Read **Upgrade notes** before updating.

### Upgrade notes

- No routes are removed, but some outputs and error codes change.
- Outbound URL ports: media sideload, webhook save and webhook delivery
  (including each redirect hop) now refuse ports other than 80, 443, 8080
  and 8443 with 400 `asc_url_port_not_allowed` (`port` in the error data).
  A URL without a port uses its scheme default. A saved webhook receiver on
  another port stops receiving deliveries after the upgrade: add the port
  with the new `ai_site_connector_allowed_ports` filter (`$ports, $host,
  $context`), or trust the host through
  `ai_site_connector_url_guard_allow_host`, which also skips the port check
  (#302).
- Webhook signatures: the new Audit tab setting "Send only
  X-AISC-Signature-V2" (option `ai_site_connector_webhook_v2_only`) or the
  `AI_SITE_CONNECTOR_WEBHOOK_V2_ONLY` constant stops sending the replayable
  v1 `X-AISC-Signature` header. The default is unchanged: both headers are
  sent. The v1 header is now deprecated; `docs/WEBHOOKS.md` has the
  timeline (#302).
- `GET /content/blocks/<id>` (`wp_list_blocks`) now refuses post types
  without `show_in_rest` (such as `customize_changeset` and private
  non-REST post types) with 400 `asc_unsupported_post_type`, returns 404
  for revisions, and applies the Application Password route scope of the
  core item route (403 `rest_forbidden_scope` when out of scope), matching
  `wp_get_blocks` (#300).
- Multisite: for callers who cannot see the whole network, the network
  sites list no longer includes deleted, spam or archived sites (totals,
  paging and search count live sites only), and looking up such a site
  returns 404 `asc_site_not_found`, the same as an unknown site. Super
  admins and `manage_sites` holders still see them with their status flags
  (#301).
- WooCommerce: product listings count only products the caller can read,
  so `total`, `total_pages` and `has_more` can be lower than before and
  now match the pages returned (#303).
- MCP: `notifications/tools/list_changed` is now also sent when an admin
  edits the calling Application Password's expiry, IP allowlist or site
  allowlist, not only its scopes (#299).
- WP-CLI: 16 new `wp ai-connector` subcommands. `GET /tools` now reports a
  `cli_command` for the catalog tools that gained one (#305).

### Added

- R5API-11: WP-CLI commands `batch-update-content`, `edit-block`, `list-blocks`, `network-sites`, `network-site`, `site-manifest`, `media-manifest`, `export-page`, `acf-fields`, `woocommerce-products` and, for the MCP read tools, `list-menus`, `list-revisions`, `get-blocks`, `list-comments`, `list-users` and `list-block-parts`. They run the same REST route (through `rest_do_request()`) or MCP read-tool code as the `--user`, with the same permission checks, tool gate, kill switch, read-only mode, dry-run default, plan token and audit entries. `batch-update-content` exits 1 when a batch is blocked or rolled back (#305).
- R5SEC-11: Filter `ai_site_connector_allowed_ports` (`$ports, $host, $context`) and error code `asc_url_port_not_allowed` (400) (#302).
- R5SEC-12: Option `ai_site_connector_webhook_v2_only` (Audit tab, Signature) and constant `AI_SITE_CONNECTOR_WEBHOOK_V2_ONLY` to send only the v2 webhook signature; `signature_headers()` gains an optional `$include_v1` argument (#302).
- R5UX-15: The Docs tab links the Cookbook, Error codes, Hosting limits, Webhooks and Recovery guides (#304).
- R5SEC-22: Multisite CI tests check that a credential minted on one site obeys another site's kill switch, read-only mode and tool permissions (#301).

### Changed

- R5SEC-19: The MCP tools/list fingerprint covers the calling Application Password's route scopes, expiry, IP allowlist (normalised) and site allowlist; usage counters and reminder flags are left out (#299).
- R5SEC-08: `GET /content/blocks/<id>` checks, in order, post exists and is not a revision, `show_in_rest`, route scope, then `edit_post`. The REST-route lookup is shared as `AI_Site_Connector_Block_Edit::rest_route_of()` (#300).
- R5API-19: WooCommerce product reads are scoped in the query (a `posts_where` filter limited to the marked query) following `map_meta_cap` for `read_post`; the per-row check stays as a backstop (#303).
- R5UX-14: API Explorer announces results to screen readers and moves focus to them, disables Try it while a request runs, and times a request out after 30 seconds (#304).
- R5SEC-12: The settings-saved audit row records `v2_only`, the uninstall wipe deletes the new option, and `docs/WEBHOOKS.md` documents receiver URL ports (#302).
- Internal (R5API-11): `docs/FEATURES.md` gains an MCP read tools table, and the surface-parity integration test now requires a CLI command for every MCP read tool (#305).

### Fixed

- R5API-19: WooCommerce `total`, `total_pages` and `has_more` counted products the caller could not read, and pages came back short (#303).
- R5UX-07: A failed audit log prune writes the database error to the PHP error log and shows it in the admin notice (#304).
- R5API-19: The WooCommerce products docblock no longer lists the unsupported `after_id` argument (#303).

### Security

- R5SEC-11: Sideload and webhook URLs can no longer reach non-web ports (mail, Redis, Elasticsearch, SSH, database) on public hosts (#302).
- R5SEC-12: Sites can stop sending the replayable v1 webhook signature (#302).
- R5SEC-08: The block outline route no longer reads `customize_changeset`, non-REST post types or posts outside an Application Password's route scope (#300).
- R5SEC-21: Network members can no longer list or look up deleted, spam or archived sites (#301).
- R5SEC-19: MCP clients are told to refresh their tool list when a credential's expiry or allowlists change (#299).

## [0.21.0] - 2026-12-16

Minor: the round 9 release after v0.20.0 (#288–#295). It expires batch
update plan tokens and binds them to the credential and blog, makes
idempotent replays re-check access instead of returning a stored copy,
keeps security alerts when the webhook queue overflows, accepts JSON-RPC
batches on older MCP protocol versions with stricter argument validation,
closes an email/IP oracle in `wp_list_comments` search and checks
per-comment readability, makes rate-limit counters atomic without a
persistent object cache, widens the opt-in uninstall wipe, and puts a
timeout on every CI job. Read **Upgrade notes** before updating.

### Upgrade notes

- No routes are removed, but some outputs, defaults and error codes change.
- Batch updates: a `plan_token` from a `wp_batch_update_content` (or
  REST) dry run now has the form `v2.<issued_at>.<hmac>`, expires
  after 1 hour (410 `asc_plan_expired`; change it with the
  `ai_site_connector_batch_plan_ttl` filter) and is bound to the
  Application Password and blog that ran the dry run (409
  `asc_plan_changed` otherwise). Tokens issued before upgrading are refused
  with 409 `asc_plan_changed`: run the dry run again (#289).
- Idempotency keys (`wp_create_post`, media sideload and inline upload) now
  store only the created object's id, status, type and code. A retry
  re-reads the object with the caller's current permissions and returns
  403 `asc_idempotency_replay_forbidden` if access was lost or 404
  `asc_idempotency_replay_missing` if the object was deleted, instead of the
  stored result. Entries written by 0.20.0 are replayed the same way.
  Developers: `AI_Site_Connector_Idempotency::run()` gained a required
  fifth `$replay` callable (#290).
- MCP: a JSON array body is now accepted as a JSON-RPC batch (at most 20
  messages) when `MCP-Protocol-Version` is `2025-03-26`, `2024-11-05` or
  absent; `2025-06-18` and newer still get `-32600`. Each batched message
  costs one unit of the per-credential `requests` rate-limit bucket and is
  audited as if sent alone; `initialize` may not be batched (#292).
- MCP argument validation now enforces `minItems`, `minLength`,
  `maxLength` and `pattern`, and checks nested object fields, required
  keys and `additionalProperties: false` (for example
  `wp_batch_update_content` items), so some malformed calls that were
  passed through before are now refused by the MCP validator (#292).
- Refused or failed MCP calls (`mcp_tool_denied`, `mcp_tool_error`) no
  longer set the audit row's `target_type` / `target_id` from caller
  arguments; the requested id is in `meta.requested_id`. Webhooks attach
  post title and permalink only to `content_*` events (#292).
- `wp_list_comments`: `search` matches comment text and author name only,
  no longer author email, URL or IP. A new `type` argument defaults to
  `comment`, so pingbacks and trackbacks need `type=pingback`,
  `trackback` or `all`; internal types such as `note` are refused.
  Comments the caller could not read through the REST comments endpoint
  are dropped, totals count readable comments only, and pagination adds
  `total_exact` (`false` when the scan stopped early and the total is a
  lower bound) (#295).
- Without a persistent object cache, rate-limit counters are stored as
  non-autoloaded option rows named `asc_rl_<window end>_<hash>` instead
  of transients. Rows are swept 10 minutes after their window ends and
  removed by the opt-in uninstall wipe. Sites with a persistent object
  cache are unchanged (#294).
- When the webhook queue (500 entries) is full, routine rows are dropped
  before security alerts, and a `webhook_queue_overflow` audit row is
  written at most once an hour. Dropped counts between notices are kept in
  the new non-autoloaded option `ai_site_connector_webhook_overflow`,
  removed on uninstall (#291).
- The opt-in uninstall wipe also removes rate-limit counters, MCP
  tools/list fingerprints (`asc_mcp_tools_seen_*`), the cache purge
  cooldown and the updater health token. The default uninstall still keeps
  everything (#288, #294).

### Added

- R5API-09: MCP accepts JSON-RPC batches of up to 20 messages for protocol versions `2025-03-26` and `2024-11-05` (or no version header). Each element runs through the same permission checks, validation and audit as a single message; notifications get no entry, and a batch of only notifications gets 202 with no body. `AI_Site_Connector_MCP_Server::request_weight()` weights the rate-limit hit by message count (#292).
- R5SEC-09: Filter `ai_site_connector_batch_plan_ttl` sets the batch `plan_token` lifetime in seconds (default 3600; values below 1 fall back to 3600), and the canonical error `asc_plan_expired` (410) (#289).
- R5SEC-17: Error codes `asc_idempotency_replay_forbidden` (403) and `asc_idempotency_replay_missing` (404) (#290).
- R5SEC-16: `wp_list_comments` accepts `type` (`comment`, `pingback`, `trackback` or `all`), and its pagination reports `total_exact` (#295).
- Internal (R5UX-28): `tests/ci-timeouts.sh`, run in the `security-grep` CI job, fails if any workflow job lacks `timeout-minutes` (#293).

### Changed

- R5API-16: MCP argument validation enforces `minItems`, `minLength` / `maxLength` (counted in characters, as WordPress does) and `pattern` (matched as `rest_validate_json_schema_pattern` does; a pattern that does not compile is left to REST), and recurses into object `properties`, list-form `required` and `additionalProperties: false`, with nested error labels such as `items[0].changes is required` (#292).
- R5SEC-09: The batch `plan_token` is `v2.<issued_at>.<hmac>`, keyed with `wp_salt( 'auth' )` and covering the user, Application Password uuid, blog id, items, versions and reviewed diffs (#289).
- R5SEC-17: Idempotency entries hold a minimal `{id, status, type, code}` envelope; `wp_create_post` replays re-read the post through the core REST route in the edit context, and media replays rebuild the upload result (including the featured-image warning) from the current attachment (#290).
- R5SEC-14: Webhook queue entries carry a priority (alert or routine); entries queued by older versions count as alerts, and retries keep their priority (#291).
- R5SEC-18: Without a persistent object cache, rate-limit counters use `INSERT IGNORE` plus a compare-and-swap `UPDATE` on an option row per window (up to 8 attempts, then a single increment that only errs towards refusing), falling back to transients when no usable `$wpdb` is available (#294).
- R5SEC-16: `wp_list_comments` reads in chunks of 200 and stops after 2000 comments once the page is full (never past 2000 plus the requested depth), reporting `has_more`, `next_page` and `total_exact: false` when it stops early (#295).
- R5SEC-20: The opt-in uninstall wipe sweeps `ai_site_connector_flash_`, `asc_rl_` and `asc_mcp_tools_seen_` transients in one prepared lookup per site, deletes the purge cooldown per site, and deletes the updater health token on a global wipe (#288).
- Internal (R5UX-28): Every job in `ci.yml` and `dependency-drift.yml` has a job-level `timeout-minutes` (5–20 minutes) (#293).

### Fixed

- R5SEC-18: Parallel requests could read the same rate-limit count and go over the per-credential limit when there is no persistent object cache; the same race affected audit denial dedupe (#294).
- R5SEC-14: A flood of low-value audit rows could push queued security alerts out of a full webhook queue before they were delivered (#291).
- R5SEC-20: The opt-in uninstall wipe left rate-limit counters, tools/list fingerprints, the purge cooldown and the health token behind (#288).
- R5API-09: The list_changed check runs once per batch, and rejected batch messages do not record the tools/list fingerprint (#292).

### Security

- R5SEC-09: A batch `plan_token` can no longer be replayed indefinitely or by another Application Password or blog (#289).
- R5SEC-17: An idempotent retry no longer returns a stored copy of a post or attachment the caller can no longer read, and no post content is kept in the idempotency store (#290).
- R5SEC-10: Refused or failed MCP calls no longer record caller-chosen targets in the audit log or attach those posts' details to webhooks (#292).
- R5SEC-15: `wp_list_comments` search no longer confirms whether an email address or IP has commented (#295).
- R5SEC-16: `wp_list_comments` no longer lists internal comment types or comments on posts the caller cannot read (#295).
- R5SEC-18: Rate limits hold under concurrent requests without a persistent object cache (#294).
- R5SEC-14: Security alerts survive webhook queue overflow (#291).

## [0.20.0] - 2026-12-15

Minor: the round 8 release after v0.19.0 (#278–#284). It stops publishing
write tools to the official WordPress MCP adapter by default and audits
every Abilities API execution, shows webhook delivery health on the Audit
tab, adds an `idempotency_key` to inline base64 uploads, keeps form input
after a validation error, pages `wp_list_revisions` with a keyset cursor,
adds `fields` / `compact` to `wp_get_post`, returns compact JSON in MCP text
blocks, and attaches build-provenance attestations to the release ZIPs.
Read **Upgrade notes** before updating.

### Upgrade notes

- No routes are removed, but some outputs and defaults change.
- Abilities API: only read-only abilities are published to the official
  WordPress MCP adapter (`meta.mcp.public` follows the tool's `read_only`
  flag). Sites that use the adapter lose the write tools (including
  `update-content`, `trash-content`, `delete-redirect`,
  `search-replace-content` and batch updates) from its tool list after
  upgrading. Restore them all with
  `add_filter( 'ai_site_connector_ability_mcp_public', '__return_true' );`
  or opt in per tool (README). Abilities over REST `/wp-abilities/v1` and
  `wp_get_ability()->execute()` are unchanged, and a value already set
  through `ai_site_connector_ability_args` still wins (#278).
- The audit log gains `ability_executed`, `ability_denied` and
  `ability_error` rows for Abilities API runs (#278).
- MCP tool results, error results, paged results and `resources/read` text
  blocks are compact JSON instead of pretty-printed. The text decodes to the
  same value and `structuredContent` is unchanged; clients that matched on
  the pretty-printed layout (line breaks, indentation) must parse the JSON
  instead. WP-CLI output stays pretty-printed (#284).
- `wp_list_revisions` results add `next_cursor`, `has_more` and `per_page`,
  and a malformed `cursor` returns 400 `rest_invalid_param` (#284).
- A new non-autoloaded option `ai_site_connector_webhook_health` stores
  webhook delivery health; it is reset when the receiver URL changes and
  removed on uninstall (#279).

### Added

- R5SEC-07: Filter `ai_site_connector_ability_mcp_public( bool $public, array $tool )` decides whether an ability is published to the WordPress MCP adapter (default: the tool's `read_only` flag), and `AI_Site_Connector_Abilities::mcp_public()` exposes the default (#278).
- R5UX-09: The Audit tab webhook card has a **Delivery health** table: status (Failing / Healthy / Waiting / No deliveries yet), queued events, last success, last failure and last failure message. A failing receiver shows on its first failed attempt instead of after retries run out (#279).
- R5API-10: `POST /media/upload` and MCP `wp_upload_media_inline` accept an `idempotency_key` (or `Idempotency-Key` header). A retry with the same key and arguments returns the first attachment with `Idempotent-Replayed: true`; the same key with other bytes gets 422 and a key still running gets 409. The stored fingerprint holds a SHA-256 of the data, never the file bytes (#281).
- R5API-07: `wp_list_revisions` takes an optional keyset `cursor` and returns `next_cursor` / `has_more` / `per_page`, so pages stay stable when revisions are added or an autosave is updated (#284).
- R5API-14: `wp_get_post` accepts `fields` (top-level REST fields, passed to core as `_fields`) and `compact` (core `{raw, rendered}` fields become one string: raw in the edit context, otherwise rendered) (#284).
- R5UX-18: Release ZIPs (plugin and WordPress.org variant) carry a GitHub build-provenance attestation, made before publishing and verified against the published assets. Check a download with `gh attestation verify ai-site-connector-vX.Y.Z.zip --repo tyhallcsu/ai-site-connector --source-ref refs/tags/vX.Y.Z` (gh 2.68+); see docs/RELEASE_CHECKLIST.md. The `.sha256` files and optional Ed25519 signing are unchanged (#282).

### Changed

- R5SEC-07: Every Abilities API execution is audited (`source=abilities_api`, ability name, HTTP status, argument names only, error code, tool-access reason); argument values and route error messages are never stored (#278).
- R5UX-11: The Setup Wizard and Generate Application Password forms keep the submitted input after a validation error (user, name, expiry, IP list, sites, scopes; username, email, role, display name) for one render, in a per-user 5-minute transient. Passwords and the Administrator confirmation phrase are never kept (#283).
- R5API-07: `wp_list_revisions` counts revisions with one `COUNT(*)` query instead of loading every revision ID (#284).
- R5API-13: MCP text blocks are compact JSON (no `JSON_PRETTY_PRINT`) (#284).
- Internal (R5UX-06): The `admin-a11y` CI job installs lockfile-pinned axe-core 4.14.1 and Playwright 1.66.0 with `npm ci` on Node 22.12, caches Chromium per Playwright version, has job and step timeouts, and its WordPress login waits 60 s, retries once and reports diagnostics (#282).
- Internal (R5SEC-23): Tests lock in that the "MCP (all tools)" preset's stored scopes hold no POST on templates, global styles, font families, navigation, blocks or media, and that `wp_update_post` refuses a real `wp_template`. Tests only (#280).

### Fixed

- R5UX-11: A validation error on the Wizard or Generate form no longer empties the form (#283).
- R5UX-09: Transient webhook failures (5xx, 429, timeout) were invisible until retries ran out about 7 minutes later (#279).
- R5API-10: A retried inline base64 upload created a duplicate attachment (#281).

### Security

- R5SEC-07: The Abilities API no longer publishes write and destructive tools to the official WordPress MCP adapter unless the site opts in with `ai_site_connector_ability_mcp_public`, and ability executions and refusals (including permission-callback refusals) are recorded in the audit log (#278).
- R5UX-18: Build-provenance attestations let users check that a release ZIP was built by this repository's `release-zip.yml` from the tagged commit (#282).

## [0.19.0] - 2026-12-15

Minor: the round 7 release after v0.18.0 (#269–#274). It rate-limits AI
credentials on WordPress core REST routes, lets a multisite Application
Password be limited to listed sites, adds a request correlation ID to every
REST and MCP response and audit row, makes the audit CSV export complete,
returns WP-CLI errors as JSON on request, and trims queries in
`wp_list_comments` and `wp_network_sites`. Read **Upgrade notes** before
updating.

### Upgrade notes

- No routes are removed, but some responses and limits change.
- AI credentials (plugin-minted Application Passwords, or any Application
  Password owned by an AI Site Operator) now count against the
  per-credential `requests` rate-limit bucket on WordPress core REST routes
  too, not only on `ai-site-connector/v1`. A core `/batch/v1` call costs one
  request per sub-request. Cookie sessions and ordinary non-AI Application
  Passwords are still unlimited outside the plugin namespace (#269).
- The audit log table moves to schema version 4: a `request_id` column and
  index are added through the usual `dbDelta` upgrade on first load. The
  audit CSV gains a `request_id` column, appended last so existing column
  positions are unchanged (#272).
- Every REST response sends an `X-Request-Id` header (exposed to CORS).
  Plugin error bodies add `data.request_id`; MCP JSON-RPC errors add
  `error.data.request_id` and `isError` tool results add `request_id`. A
  well-formed incoming `X-Request-Id` is reused; turn that off with the
  `ai_site_connector_honour_incoming_request_id` filter (#272).
- The audit CSV download now contains every matching row instead of
  stopping at 500, and the download is streamed (#272).
- Multisite: when a password has a site allowlist and the connector is not
  network-active, the connector installs a must-use plugin
  (`wp-content/mu-plugins/ai-site-connector-site-guard.php`). If it cannot
  write that file, site-limited passwords are stored so that core alone
  cannot verify them, and they stop working on any site where the connector
  is not running. Passwords without an allowlist are unchanged (#271).
- WP-CLI commands run with an explicit `--format=json` now report errors as
  one JSON line on stderr (`code`, `canonical_code`, `message`, `data`) and
  exit 1. Other formats keep the plain-text message (#270).
- `wp_list_comments` links point at the post permalink plus `#comment-ID`.
  When comments are paged, the link opens the post's default comment page
  rather than the comment's own page (#270).

### Added

- R5SEC-05: Multisite per-credential site allowlist. The Credentials form has a "Sites (optional)" field (multisite only) and `wp ai-connector generate-password --sites=1,3` does the same; unknown blog IDs are refused before a password is minted (`invalid_site_allowlist`). Other sites refuse the password with 403 `rest_forbidden_site` (reason `site_off`) and log `site_allowlist_denied`. Access preview shows a "Site allowlist" check. An empty list keeps every site (#271).
- R5UX-10: Request correlation ID (`AI_Site_Connector_Request_Id`) for every REST and MCP request, returned as `X-Request-Id`, in plugin error data and MCP error payloads, and stored in the new audit-log `request_id` column. The Audit tab shows a "Request ID" column, and the audit search (admin, REST, MCP, WP-CLI) matches an exact request ID (#272).
- R5API-12: WP-CLI `--format=json` errors are a JSON document `{code, canonical_code, message, data}` on stderr with exit 1, across every command that can fail with a `WP_Error`, the tool permission gate and content results (#270).

### Changed

- R5SEC-05: The site guard must-use plugin template lives in a new top-level `mu-plugin/` folder (`mu-plugin/site-guard.php`), not under `includes/`. The release and WordPress.org ZIPs ship it, and the connector copies it into `wp-content/mu-plugins` on multisite when needed (#271).
- R5API-08: `wp_network_sites` / `GET /network/sites` loads each page of sites in one cached `get_sites()` query and switches to each blog once per row instead of about five times (#271).
- R5API-06: `wp_list_comments` primes parent posts in one query and builds comment links without a per-row comment-page COUNT query (#270).
- R5UX-02: The audit CSV export streams every matching row in keyset-paged batches of 500, and the button reads "Download all N filtered rows as CSV" (#272).
- R5UX-05: The connection-pack format code blocks, the one-time download URL and the cache-report warnings are keyboard-focusable scroll regions (`tabindex="0"`) (#274).
- Internal (R5UX-04, R5UX-05): The admin axe gate checks all eleven tabs, including Overview, Connection, Diagnostics and Onboarding (`php -S` now runs with workers so their loopback request no longer deadlocks), plus post-action states: the connection pack and each format tab, preflight result, cache report and each notice type. Flash fixtures are shared with the admin HTML snapshots (#274).
- Internal: CI removes the Microsoft apt source before `apt-get update`, because packages.microsoft.com intermittently returned 403 and failed jobs (#273).

### Fixed

- R5UX-02: The audit CSV export no longer stops silently at 500 rows (#272).
- R5UX-05: Scrollable connection-pack code blocks could not be reached by keyboard (axe `scrollable-region-focusable`, serious) (#274).

### Security

- R5SEC-03: Per-credential rate limits apply to AI credentials on WordPress core REST routes; a `/batch/v1` call counts once per sub-request, and inner dispatches (batch sub-requests, MCP proxy calls) are not double-counted (#269).
- R5SEC-05: A network-wide Application Password can be limited to listed sites. The limit holds on sites where the connector is not active, through a must-use site guard or, failing that, a stored hash core cannot verify on its own (fail closed) (#271).

## [0.18.0] - 2026-12-10

Minor: the round 4–6 release after v0.17.0 (#247–#253, #255–#259,
#261–#265). It tightens the MCP write proxies and the "MCP (all tools)"
preset, makes `tools/list`, `wp_whoami` and `GET /tools` honour Application
Password route scopes, adds a one-click refresh for passwords saved with an
older preset, strips internal detail from the audit-log read tool, and moves
CI to a committed `composer.lock` and WordPress 7.2. Read **Upgrade notes**
before updating.

### Upgrade notes

- No routes are removed, but some responses and defaults change.
- `wp_create_post`, `wp_update_post` and the "MCP (all tools)" preset now
  write only public, REST-enabled content types (the set `wp_update_content`
  accepts). Templates, template parts, global styles, navigation, fonts,
  reusable blocks and attachments get 400 `asc_unsupported_post_type` from
  the tools and 403 from a preset password. Passwords saved with an older
  preset keep their old write scopes until refreshed (#262).
- Passwords saved with the 0.16.1 or 0.17.0 "MCP (all tools)" preset are
  flagged on the Credentials tab. **Update MCP preset scopes** or
  `wp ai-connector refresh-mcp-preset [--dry-run]` brings them to the
  current tool routes and drops the structural write scopes
  (`scopes_removed`). Passwords whose scopes were edited by hand are never
  touched (#251, #262).
- MCP `tools/list`, `resources/list` and `wp_whoami` now hide or mark
  unavailable (`reason=scope_off`) the tools a scoped password cannot reach,
  and apply read-only mode and the disable switch to core-route tools for AI
  credentials. `wp_whoami` adds `route_scoped` and a per-tool `tools` map
  (#261).
- `GET /tools` reports `allowed`, `reason` and `dry_run_only` with the MCP
  rules: dry-run tools whose write permission is off now show
  `allowed=true, dry_run_only=true`, and admin-only tools show
  `allowed=false, reason=wp_cap` (#261).
- REST `/diagnostics/audit-log` and MCP `wp_audit_log` return only
  allow-listed meta keys; the rest are named under `meta.redacted`. The
  admin screen and CSV export still show full rows. Extend the list with
  `ai_site_connector_audit_public_meta_keys` (#264).
- Batch update, search-replace, media audit, media sideload and the
  content-inventory export now count against the expensive rate-limit
  bucket. The `ai_site_connector_rate_limits` filter still overrides it
  (#264).
- The `ai_site_connector_diagnostic_report` redaction filter now applies to
  REST, MCP, WP-CLI and the Diagnostics tab preview, not only the JSON
  download (#265).
- The webhook settings and "Send test event" forms each verify their own
  nonce; a page opened before the update must be reloaded (#247).

### Added

- R4-06: Credentials tab notice and **Update MCP preset scopes** action, plus `wp ai-connector refresh-mcp-preset [--dry-run] [--format=...]`, that update Application Passwords saved with an older "MCP (all tools)" preset to the current tool routes. Hand-edited passwords are never widened; each refresh writes an `app_password_preset_refreshed` audit row (#251).
- R5API-01: `wp_whoami` returns `route_scoped` and a per-tool `tools` map (`allowed`, `reason`, `dry_run_only`) (#261).
- R5API-05: Every emitted `asc_*` error code has a canonical `ai_site_connector_*` alias (54 added), listed in `docs/ERROR_CODES.md` and OpenAPI `x-error-code-aliases`, and enforced by a test (#263).

### Changed

- R5API-01: MCP `tools/list`, `resources/list`, `wp_whoami`, `GET /tools` and the Abilities permission callback share one access check that applies Application Password route scopes and the core-route switches (#261).
- R5API-02: `tools/list` and `resources/list` read the REST route map once per request instead of once per tool; permission callbacks still run on every check (#261).
- R5API-03: `GET /tools` reports `allowed`, `reason` and `dry_run_only` with the same rules as MCP `tools/list` (#261).
- R5API-04: `tools.listChanged` also fires when the credential's route scopes change or ACF/WooCommerce is activated or deactivated (#261).
- R4-05: `wp_list_blocks` is the canonical block reader for `wp_edit_block`; `wp_get_blocks` returns the same paths and row fields (`path`, `name`, `depth`, `inner_blocks`, `text`) nested as a tree, so a path from either tool works in `wp_edit_block` (#249).
- R4-10: The webhook settings card's last inline styles moved to `assets/admin.css` (#247).
- R5UX-01: The diagnostic report redaction filter runs once, inside report generation, for every entry point (#265).
- R5UX-03: The Connection tab agent prompt's Basic-auth snippet names the AI user, or an `AI_USERNAME` placeholder, instead of the signed-in administrator (#265).
- R5SEC-04: The default expensive-route list is built from an `expensive` flag in the tools catalog instead of a hand-kept list (#264).
- R5-09: The GitHub release ZIP no longer ships `README.md` or the developer runtime-testing notes, and its `CHANGELOG.md` holds only the latest release with a link to the full history (about 595 KB to 538 KB). The package budget is now 576 KiB (#256).
- R5-10: Reduced Plugin Check and PHPStan baseline debt: keyset listings force `suppress_filters` in one place, SQL identifiers go through `esc_sql()`, and snapshot and duplicate-scan options pass a boolean autoload flag. No behaviour change (#258).
- HOTFIX-72a: Tested up to WordPress 7.2 (#253).
- Internal: CI runtime matrix covers WordPress 7.2 on PHP 8.0 and 8.5; PHPStan passes with `php-stubs/wordpress-stubs` 7.2; 7 resolved Plugin Check baseline entries removed (#253).
- Internal (R5-04): CI installs a committed `composer.lock` resolved for PHP 7.4, so upstream dev-tool releases no longer break PRs; a weekly dependency-drift workflow runs PHPStan, PHPCS and Plugin Check with the latest dependencies and WordPress and files an issue on failure (#255).
- Internal: CI runners are pinned to `ubuntu-24.04` (Ubuntu 26.04 lacks `default-mysql-client`) (#259).
- Internal (R4-02, R4-03): The admin axe-core check now fails on serious and critical violations, and CI compares admin HTML snapshots rendered on a fresh, version-independent site (#248).
- Internal (R4-07): Per-class coverage floors reset from measured main coverage, including the split REST and admin classes; total floor raised to 38% (#250).
- Internal (R4-15, R4-16): PHPCS excludes are anchored to the repo root, and smoke tests hide WP-CLI's own PHP deprecation notices from JSON output (#252).
- Internal (R5-05): The local development stack defaults to WordPress 7.2 (#257).

### Fixed

- HOTFIX-72b: When a filter drops `basedir` from the uploads dir, the link scanner rejects upload links (`bad_upload_path`) instead of treating the working directory as the uploads base; filtered uploads dir and REST route data are validated defensively (#253).

### Security

- R5SEC-01: `wp_create_post` / `wp_update_post` and the "MCP (all tools)" preset write only to public REST-enabled post types (the `wp_update_content` set), never templates, global styles, navigation, fonts, reusable blocks or attachments. Passwords saved with an older preset are flagged on the Credentials tab and by `wp ai-connector refresh-mcp-preset`; refreshing them drops those write scopes (`scopes_removed`) (#262).
- R5SEC-02: The audit-log read tool (REST `/diagnostics/audit-log`, MCP `wp_audit_log`) returns only allow-listed meta keys; exception text, file:line, credential UUIDs and IP hashes stay in the admin view (#264).
- R5SEC-04: Batch update, search-replace, media audit, content-inventory export and media sideload count against the expensive rate-limit bucket (#264).
- R4-01: The webhook settings and "Send test event" forms each use their own nonce instead of the shared admin nonce (SEC-25 follow-up) (#247).
- R5API-01: Scoped Application Passwords no longer see out-of-scope tools listed as available (#261).

## [0.17.0] - 2026-12-08

Minor: the round-3 release after v0.16.1 (#226–#237, #239, #241, #242). It
adds MCP tools and prompts, WP-CLI commands and content-change webhook
events, hardens security and the admin page, and splits the REST controller
and admin page into smaller classes. Read **Upgrade notes** before updating.

### Upgrade notes

- No breaking changes to existing routes are intended, but some defaults
  change.
- The audit log stores only the salted IP hash. Opt back in to raw IPs with
  `add_filter( 'ai_site_connector_store_raw_ip', '__return_true' );` (#230).
- Agent cache purges (REST and MCP) inside 30 seconds of the last one get
  429 with `Retry-After` (#230).
- REST and MCP export bundles may return `complete: false` after 45 seconds;
  pass `time_budget=0` for the old behaviour (#228).
- Passwords already created with the "MCP (all tools)" preset keep their
  stored scopes and are not widened; create a new one to use the new tools
  (#231, #232).

### Added

- FEAT-12: MCP prompts `seo_audit`, `fix_broken_links` and `safe_content_edit` (`prompts/list`, `prompts/get`) encode the dry-run, review, apply and rollback flow (#231).
- FEAT-30: MCP declares `tools.listChanged` and sends `notifications/tools/list_changed` (SSE) on the next request after tool permissions, read-only mode or the caller's capabilities change (#231).
- API-25: Read-only MCP tools `wp_list_menus`, `wp_list_revisions` and `wp_get_blocks` (#231).
- API-27: Read-only MCP tools `wp_list_comments` and `wp_list_users`; they return no emails or IPs (#231).
- FEAT-29: Read-only MCP tool `wp_list_block_parts`: synced patterns, template parts, templates and registered patterns (#231).
- FEAT-25: `wp_batch_update_content` / `POST /content/batch-update` applies up to 50 reviewed changes in one call, with a mandatory dry run and `plan_token`; a failed write rolls back the earlier items (#232).
- FEAT-28: `wp_list_blocks` / `wp_edit_block` list a post's blocks by path and replace, insert or remove one block, dry run by default, with snapshot and rollback (#232).
- API-26: `wp_acf_fields` and `wp_woocommerce_products`, only while those plugins are active; password fields and user emails are never returned (#232).
- FEAT-27: `wp_network_sites` / `wp_network_site` list the multisite sites a credential can reach, with each site's REST base and MCP URL (#232).
- API-23: `wp ai-connector cache-purge`, `media-sideload`, `recent-changes` and `site-report`, with the same permission gates and audit rows as REST and MCP (#235).
- CLI-PRESET: `wp ai-connector generate-password --scopes=preset:mcp_all_tools`; an unknown preset is refused and no password is created (#235).
- SEC2-19: `wp ai-connector stuck-snapshots` lists and discards stuck rollback snapshots, and Site Health warns at 80% of the snapshot quota (#233).
- FEAT-22: Optional webhook events `content_published`, `content_updated`, `content_rolled_back`, `content_trashed`, `content_restored` and `content_search_replace`, with post id, type, status, title and URL (#229).
- FEAT-16: `noindex` is writable on Rank Math, Yoast and SEOPress, keeping other robots directives; still read-only on AIOSEO (#236).
- PERF-14: Export bundle `time_budget` parameter (REST/MCP default 45 s); sections not started in time are returned in `pending` (#228).
- API-38: The feature reference has a generated REST, MCP and WP-CLI parity matrix (#234).
- DIST-06: `readme.txt` has a Screenshots section (#234).

### Changed

- API-30: `wp_create_post` validates `status` and accepts `date`, `excerpt`, `categories`, `tags` and `featured_media` (#231).
- API-33: A tool call or resource read that reaches a disabled connector returns a JSON-RPC error with HTTP 200 instead of 503 (#231).
- API-16: OpenAPI describes the MCP JSON-RPC request and responses and includes length and minimum-item limits (#234).
- API-36: The snapshots route declares its id as an integer (#234).
- UX-20: Admin notices can be dismissed and keep their warning or info type (#233).
- UX-24: The admin page has no inline scripts or handlers (works under a strict CSP), and API Explorer text is translatable (#233).
- UX-25: Inline styles moved to `admin.css` (the webhook card keeps a few), so admin colour schemes and high-contrast mode apply (#233).
- UX-29: The API Explorer shows each route's real summary (#233).
- UX-32: The Setup Wizard suggests a free username and explains why an email is required (#233).
- UX-33: Webhook event checkbox groups have fieldset legends (#229).
- UX-34: Docs tab links match the installed version, and a Quick start has an offline checklist per AI client (#233).
- PERF-13: The link scanner builds site context once per scan (#236).
- QAL-10: The REST controller is split into route-group classes under `includes/rest/`; routes, args, permissions and hooks are unchanged (#241).
- QAL-11: The admin page is split into per-tab classes under `includes/admin/`; hooks, public methods and HTML are unchanged (#242).
- QAL-13: Removed a dead weekly-schedule branch from the audit digest (#228).
- QAL-14: Corrected the translator comment for the digest-sent log message (#228).
- QAL-26: Export bundle 400 errors are translatable (#228).
- DOCS-01: The feature reference is generated from the code (#234).
- QAL-21: The PHPStan baseline count is computed rather than written down (#234).
- QAL-27: Testing checklist and README documentation list updated (#234).
- QA-11: PHPCS enforces the WordPress-Extra DB, AlternativeFunctions and naming sniffs; media cleanup uses `wp_delete_file()` (#237).
- QA-29: CI audits Composer and MCP bridge npm dependencies (#237).
- QA-30: CI enforces per-class PHPUnit coverage floors (#237).
- QA-31: The PHPUnit bootstrap reads the plugin version (#237).
- QA-33: CI cancels superseded pull-request runs (#237).
- QA-35: The package smoke test checks the versions inside the built ZIP (#237).
- QA-36: `bin/ci-local.sh` runs every service-free CI gate (#237).
- UX-36: CI runs a report-only axe-core accessibility check of the admin tabs (#233).
- UX-15: Regression test for the onboarding step marker status text (#233).
- QA-17: Unit and runtime-smoke tests for the WP-CLI commands (#235).
- QA-19: Unit tests for User_Manager, App_Password_Resolver, Onboarding and API_Explorer (#236).
- SEC2-27: Integration tests for hidden taxonomy and recent-changes post type limits (#236).
- QA-26: Regression test for the plugin-info "Tested up to" fallback (#226).
- QA-32: Integration test for the updater's package folder rename (#226).
- SEC2-26: Tests lock in Slack, Discord and Datadog payload shape and escaping (#229).
- Release ZIP size budget raised from 512 KiB to 640 KiB (#239).

### Fixed

- OPS-18: The WordPress.org build removes the GitHub build's orphaned update-check event and cached release (#226).
- OPS-20: "Update now" no longer re-checks every installed plugin inside the request (#226).
- QA-24: GitHub secondary rate limits and HTTP 429 are reported as rate limits and cached until GitHub allows requests again (#226).
- QA-25: Release notes and withdrawal reasons are never truncated mid-character (#226).
- QAL-25: Deactivation unschedules the webhook drain event (#227).
- SEC2-21: Deactivation also clears the legacy webhook delivery event (#227).
- COMPAT-08: Uninstall clears flash notices with one query (#227).
- COMPAT-09: An opted-in uninstall wipe removes per-password usage counters; password restrictions and expiry are kept (#227).
- QAL-15: The audit digest reports the true total when events are omitted and no longer forces a From header (#228).
- UX-27: An unknown or retired `?tab=` opens Overview (#233).
- UX-30: curl, Python and Node.js snippets quote usernames containing quotes correctly (#233).
- SEC2-22: A WP Rocket purge exception no longer aborts the other cache layers or the audit row (#230).
- API-34: Discovery documents send consistent cache headers and list the MCP protocol versions and capabilities URL (#234).

### Security

- SEC-27: Webhook deliveries add `X-AISC-Timestamp`, `X-AISC-Nonce` and `X-AISC-Signature-V2` so receivers can reject replays; `X-AISC-Signature` is unchanged (#229).
- SEC2-13: Webhook delivery reads at most 64 KB of the response and resolves the receiver once per batch (#229).
- SEC-25: Admin forms use their own nonces; the two webhook forms still use the shared one (#233).
- SEC2-24: The API Explorer allowlist stops at a path boundary (#233).
- SEC-29: The audit log no longer stores raw client IPs by default (#230).
- SEC2-14: The URL guard blocks 6to4, Teredo and local-use NAT64 addresses that embed private IPv4, and `2001:db8::/32` (#230).
- SEC2-17: Agent cache purges are limited to one per 30 seconds per site (#230).
- SEC2-18: IPv4 allowlists match IPv4-mapped client addresses (#230).
- SEC2-23: The unknown-taxonomy error lists only taxonomies the caller may read (#230).
- OPS-22: Backup and rollback audit rows and webhooks no longer include absolute server paths (#230).
- SEC2-16: Internal MCP tool errors return only an error id (#231).
- SEC2-20: An opted-in uninstall wipe removes export JSON files left in uploads by 0.16.0 and earlier (#227).
- SEC-32: The security model documents scope semantics, XML-RPC, multisite and URL guard limits (#234).

## [0.16.1] - 2026-12-06

Patch: adds the "MCP (all tools)" REST scope preset (SEC-24, #222) and
updates build and CI dependencies (#212–#217). No database changes.

### Added

- Credentials tab: an "MCP (all tools)" REST scope preset. It stores the
  MCP endpoint (`POST /ai-site-connector/v1/mcp`) plus the method and route
  of every route the MCP tools and resources call (`GET`/`POST` on each
  REST-enabled post type for the `/wp/v2` proxies), so an MCP-only
  password works. The list comes from
  `AI_Site_Connector_MCP_Server::dispatched_scopes()`; a unit test fails
  when a tool's route is not covered. Presets passed through
  `ai_site_connector_scope_presets` may now carry `id` and `scopes` to
  store several scopes from one checkbox; single method/route presets are
  unchanged (SEC-24).

### Security

- Existing Application Passwords are not widened. Inner MCP tool requests
  are still checked against the password's route scopes, so a password
  scoped only to `POST /ai-site-connector/v1/mcp` is still refused on every
  tool call; generate a new password with the "MCP (all tools)" preset
  instead. An unknown preset in the form is refused rather than saving an
  unrestricted password (SEC-24).
- Correction: the 0.16.0 entry "Scoped MCP-only passwords work through the
  inner REST dispatch (SEC-24, #205)" was wrong. SEC-24 was not shipped in
  0.16.0; this preset is its fix.

### Dependencies

- Development: `php-stubs/wp-cli-stubs` ^2.12 to ^3.0; removed a `return`
  after `WP_CLI::error()` that can never run (#212).
- CI: `actions/upload-artifact` 4.6.2 to 7.0.2 (#213).
- CI: `actions/checkout` 4.4.0 to 7.0.1 (#214).
- CI: `actions/cache` 4.3.0 to 6.1.0 (#215).
- CI: `actions/setup-python` 5.6.0 to 7.1.0 (#216).
- Release workflow: `softprops/action-gh-release` 2.6.2 to 3.0.5 (#217).

## [0.16.0] - 2026-12-06

Minor: the round-2 release after v0.15.0 (#199–#211, #218, plus #208). It
adds MCP read tools and resources, richer content and media writes, SEO and
redirect writes, an Abilities API bridge, updater rollout controls with
automatic rollback, and a second pass of security hardening. New MCP tools,
REST routes, WP-CLI commands and one audit-table column (audit schema v3,
upgraded automatically); nothing else in the database changes. Read
**Upgrade notes** before updating.

### Upgrade notes

- The disable switch and read-only mode now also apply to AI credentials
  (plugin-minted Application Passwords and AI Site Operator users) on
  WordPress core REST routes and XML-RPC. This is on by default; turn it off
  with the new Permissions tab setting (#204).
- Plugin REST and MCP routes are rate-limited per credential: 429 with
  `Retry-After` above 120 requests a minute, or 10 a minute for expensive
  scans and exports (#204).
- The URL guard refuses hostname fetches it cannot pin to the checked IP
  (no cURL, an HTTP proxy, or the pin hook not firing) instead of fetching
  unpinned (#204).
- `update_options` and `destructive_operations` show as reserved, read-only
  switches until a tool uses them. `destructive_operations` now gates
  `wp_trash_content` (#204, #201).
- `GET` and `DELETE` on the MCP endpoint return 405, and a request with a
  foreign browser `Origin` gets 403. Add origins with the
  `ai_site_connector_mcp_allowed_origins` filter (#205).
- Refused and failed MCP tool calls are now written to the audit log, and
  every audit row records the Application Password uuid (audit schema v3)
  (#205).
- The admin Export tab downloads JSON directly. It no longer writes files to
  `wp-content/uploads/ai-site-connector/exports/` (#211).
- Connection packs and the admin notice that shows a new password are stored
  encrypted. If encryption is unavailable, no download link is shown and the
  notice tells you to rotate the password. Pack links issued before the
  upgrade return 410 and must be generated again (#203).
- The updater now reads the release list and offers the highest eligible
  version. `AI_SITE_CONNECTOR_UPDATE_PIN`, `AI_SITE_CONNECTOR_UPDATE_MIN_AGE_HOURS`
  and withdrawn releases can hold a site back. "Update now" checks the site
  afterwards and rolls back on failure; opt out with
  `AI_SITE_CONNECTOR_UPDATE_HEALTH_CHECK` (#206).
- Redirect writes need the new `manage_redirects` permission, off by default
  (#208).
- The release ZIP no longer contains `docs/RELEASE_NOTES_*.md`; they stay on
  GitHub (#208).

### Added

- MCP `wp_list_posts` / `wp_list_pages`: `compact` and `fields`, plus
  `categories`, `tags`, `author`, `after`, `before`, `slug`, `orderby` and
  `order` filters (FEAT-07, FEAT-08, #200).
- `wp_resolve_url` MCP tool, `GET /resolve-url` and `wp ai-connector
  resolve-url` (FEAT-09, #200).
- Create and update results include `edit_link` and, for unpublished posts,
  `preview_link` (FEAT-10, #200).
- MCP resources `wp://site/manifest`, `wp://media/manifest` and
  `wp://post/{id}`, and MCP tools `wp_media_manifest`, `wp_export_page` and
  `wp_site_manifest` (FEAT-11, FEAT-13, #200).
- `wp_update_content` can schedule, publish-now and reschedule posts
  (`status: future` + `date_gmt`) and writes `show_in_rest` post meta, with
  snapshots and rollback (FEAT-02, FEAT-14, #201).
- `wp_trash_content` / `POST /content/trash` / `wp ai-connector
  trash-content`: dry-run-first trash and restore (FEAT-03, #201).
- `wp_search_replace_content` / `POST /content/search-replace` / `wp
  ai-connector search-replace`: site-wide find and replace with a mandatory
  dry run and per-post rollback (FEAT-06, #201).
- `redirect_suggestion` in `wp_update_content` results when a published
  post's slug changes (FEAT-18, #201).
- `POST /media/metadata`, `wp_update_media_metadata` and `wp ai-connector
  update-media` edit alt text, title, caption and description of existing
  media; dry run by default (FEAT-04, #202).
- Media audit `include_context` and `issue` filter for a bulk alt-text
  workflow (FEAT-05, #202).
- `POST /media/upload` and `wp_upload_media_inline` upload a base64 file
  (FEAT-24, #202).
- Idempotency-Key for `wp_create_post`, `wp_upload_media` and `POST
  /media/sideload` (FEAT-23, #205).
- Richer MCP `initialize` instructions: site name, read-only state and the
  dry-run, apply and rollback flow (API-35, #205).
- Every audit row records the Application Password uuid; shown in the Audit
  tab, CSV and webhook payload (SEC-30, #205).
- Per-tool MCP usage counters per credential, per-call latency and status
  counts, and an average-latency and slowest-route view on the Credentials
  tab (FEAT-19, FEAT-20, #210, #207).
- WordPress Site Health tests and debug information; diagnostics report
  overdue plugin cron events (OPS-11, OPS-12, #210).
- `wp_audit_log` read tool: `GET /diagnostics/audit-log`, MCP and `wp
  ai-connector audit-log`. Admin only; never returns IPs or user agents
  (FEAT-21, #207).
- SEO: `focus_keyword` and Twitter fields for Rank Math, Yoast and SEOPress;
  AIOSEO 4 writes (FEAT-15, #208).
- Redirects: create and delete in Redirection or Rank Math via REST, MCP
  (`wp_create_redirect`, `wp_delete_redirect`) and WP-CLI; dry run by
  default (FEAT-17, #208).
- `WWW-Authenticate` on MCP 401s, and optional RFC 9728 protected-resource
  metadata when an OAuth issuer is configured
  (`AI_SITE_CONNECTOR_OAUTH_AUTHORIZATION_SERVERS`) (API-29, #208).
- WordPress 6.9+: every tool is registered as an ability
  (`ai-site-connector/<tool>`) for the Abilities API and the official MCP
  adapter (FEAT-26, #208).
- REST `/posts` and `/pages` accept `page`, `per_page` and `post_type` and
  report `X-WP-Total` / `X-WP-TotalPages` (API-32, #200).
- Updater rollout controls, withdrawn-release marker, post-update health
  check with automatic rollback, optional Ed25519 release signing, and
  `docs/RECOVERY.md` (OPS-01, OPS-03, OPS-04, OPS-13, OPS-14, #206).
- Canonical `asc_*` error-code aliases and `docs/ERROR_CODES.md`
  (QAL-09, #211).

### Changed

- Refused and failed MCP tool calls are audit-logged as `mcp_tool_denied`
  and `mcp_tool_error` (API-31, #205).
- Admin tabs are grouped (Set up, Control, Tools) in a nav landmark with
  `aria-current`; times use the site timezone and formats (UX-26, UX-22,
  #203).
- The updater picks the highest eligible release instead of the first tag,
  skips drafts, and avoids synchronous GitHub calls on ordinary admin page
  loads; `Update URI` is declared (omitted from the WordPress.org build);
  backups are skipped when disk space is short and capped at 3 backups and
  50 MB (OPS-02, OPS-19, OPS-21, QA-22, #206).
- The REST loopback check is cached and treats auth errors and WAF
  challenges as not reachable; redirect listings use cursor pagination
  (OPS-07, OPS-17, #210).
- Shared parameter validation and paging helpers; REST and MCP schemas
  advertise real bounds (QAL-07, QAL-08, #211).
- `update_options` and `destructive_operations` are shown as reserved
  (FEAT-01, #204).
- The release ZIP leaves out `docs/RELEASE_NOTES_*.md` (#208).

### Fixed

- MCP tool errors keep the REST error detail (`param`, `params`, `details`,
  `reason`) (QAL-03, #205).
- Scoped MCP-only passwords work through the inner REST dispatch (SEC-24,
  #205).
- Content updates and rollbacks no longer fail with `asc_snapshot_busy` on
  SQLite/Playground or when two updates overlap (SEC2-11, #201).
- The media audit no longer flags offloaded media (S3, CDN, WP Offload) as
  `missing_file`; new `ai_site_connector_media_is_offloaded` filter
  (OPS-08, #202).
- Admin "Export to disk" writes the whole media manifest, not the first 1000
  items (QAL-04, #202).
- Webhook secrets are stored as entered, "Send test webhook" delivers with
  the default event filter, queued alerts survive concurrent requests, and
  the audit table install runs once per update (SEC2-06, SEC2-07, SEC2-08,
  OPS-16, #207).
- Onboarding step 1 can complete, with a warning, on local HTTP sites that
  define `AI_SITE_CONNECTOR_ALLOW_HTTP` (UX-14, #203).
- WP-CLI JSON output is no longer swallowed by `--quiet` (QAL-02, #211).
- Multisite network activation sets up every site, and new sites are set up
  when created (COMPAT-06, #208).

### Security

- The disable switch and read-only mode apply to AI credentials on core REST
  routes and XML-RPC (SEC2-01, #204).
- Per-credential rate limiting, and deduplicated denial audit rows
  (SEC-19, SEC-18, #204).
- The URL guard fails closed when it cannot pin the checked IP (SEC2-04,
  SEC2-25, #204).
- The self-test warns when `WP_TRUSTED_PROXIES` is `true` (SEC2-09, #204).
- `export/recent-changes` refuses internal post types (SEC2-12, #204).
- GET/DELETE on `/mcp` return 405 and foreign `Origin` headers are refused,
  against DNS rebinding (API-28, #205).
- Connection packs and the new-password admin notice are stored encrypted
  (SEC-11, UX-19, #203).
- The Export tab no longer writes guessable files to public uploads
  (SEC2-03, #211).
- Slack and Discord alerts escape audit text, so routes cannot trigger
  `@everyone` or disguised links (SEC2-05, #207).
- Backups get `index.php` and an Apache deny rule; release download URLs
  must be exactly `<tag>/<asset>` under this repository (OPS-06, QA-23,
  #206).

### Developer

- CI: blocking Plugin Check on the WordPress.org build, PHP 8.5, WordPress
  7.x and MariaDB rows, WP-CLI pinned, actions pinned to SHAs with
  Dependabot, cached dependencies, and a post-publish job that re-downloads
  and compares the release assets (#209).
- The WordPress.org build drops the textdomain loader, `scripts/` and dev
  docs; `bin/check-version.sh` checks Requires at least / Requires PHP
  parity (#209).
- Large-library (10k posts and attachments) query-budget tests (#199).
- Tests for usage sampling, cache purge and the audit digest; a static test
  that every `admin_post_*` handler checks capability then nonce; a route
  parity test for OpenAPI, README and docblocks; PHPStan level 6 for new
  classes; `docs/HOSTING_LIMITS.md` per-host notes and `dev-site` PHP, WP and
  MariaDB options (#210, #207, #203, #211, #218).

## [0.15.0] - 2026-12-05

Minor: a security and protocol-compliance release from the v0.14.0 review
(2 P0, 32 P1 and about 65 P2 findings fixed in #180–#193). New MCP tools,
REST routes and WP-CLI commands; no database schema changes. Read
**Upgrade notes** before updating.

### Upgrade notes

- The self-updater installs a release only when its ZIP matches the
  published `<zip>.sha256` asset. A release without that checksum is not
  installed (#188).
- With **Read content** off, `/posts`, `/pages`, `/site-info`, `/plugins`,
  `/themes` and the MCP read tools now return 403. Before, the setting did
  nothing (#182).
- Scoped Application Passwords sign in over XML-RPC only with a bare `/*`
  scope. An IP allowlist with an invalid entry is refused instead of being
  silently trimmed (#182).
- One-time connection-pack links show a download page on GET; only POST
  releases the pack. Scripts must use `curl -X POST` (#184).
- `WP_DEBUG` no longer allows minting Application Passwords over plain HTTP;
  define `AI_SITE_CONNECTOR_ALLOW_HTTP` instead (#184).
- REST `POST /credentials/rotate-password` refuses Application Password
  auth and read-only mode; use wp-admin or WP-CLI (#184).
- Object-cache purges no longer flush a shared persistent cache unless
  the new global-flush option is on (#187).
- Duplicate scans started before the upgrade return 410 and must be
  restarted (#189).
- Re-generate Claude Desktop / Cursor connection packs to get the
  Windows-safe `AUTH_HEADER` form; old packs keep working on macOS and
  Linux (#190).

### Security

- Media sideload re-checks every redirect hop against the SSRF guard, so a redirect to the cloud metadata endpoint is refused (SEC-02, #180).
- Outbound fetches (sideload, audit webhook) are pinned to the IP the guard approved, blocking DNS rebinding (SEC-03, #180).
- Media sideload needs `edit_post` on `post_id` before attaching, setting the featured image or writing SEO image meta (SEC-06, #180).
- Sideload downloads are capped at the site upload limit; filter `ai_site_connector_sideload_max_bytes` (SEC-22, #180).
- The URL guard blocks IPv4-mapped / NAT64 IPv6, CGNAT, `0.0.0.0/8` and other reserved ranges on every PHP version (SEC-23, #180).
- Audit webhook delivery no longer follows redirects; a 3xx is logged as a failure (QA-04, #181).
- The audit webhook secret is write-only in wp-admin and is never copied to the database when the constant is set (UX-03, #181).
- `GET /posts` lists drafts, pending and private posts only to users who can edit them (API-01, #182).
- The **Read content** permission is enforced on the read routes and MCP read tools (SEC-04, #182).
- Application Password expiry, route scopes and IP allowlist apply to XML-RPC sign-ins (SEC-07, #182).
- Wildcard route scopes match only on a path boundary (SEC-09, #182).
- The IP allowlist uses the right-most untrusted `X-Forwarded-For` hop; `WP_TRUSTED_PROXIES` accepts a list of IPs/CIDRs (SEC-16, #182).
- Managing another user's Application Passwords needs `edit_user` on that user; multisite site admins can no longer mint a super admin's password (SEC-01, #184).
- `POST /credentials/rotate-password` is refused with Application Password auth and in read-only mode (SEC-08, #184).
- Connection-pack links survive chat link previews: GET shows a page, POST downloads (SEC-05, #184).
- Connection-pack tokens are strictly single-use under concurrent requests (QA-13, #184).
- Uninstall with wipe enabled removes unused connection-pack site transients, on single site and multisite (SEC-10, #184).
- Only `AI_SITE_CONNECTOR_ALLOW_HTTP` allows minting passwords over plain HTTP, not `WP_DEBUG` (SEC-15, #184).
- Diagnostic loopback requests verify TLS by default and never retry insecurely (SEC-14, #187).
- Self-updates install only the built release ZIP, never the source zipball, and only after it matches the published SHA-256 (QA-01, QA-02, #188).
- Update checks and downloads no longer send the site URL to GitHub (COMPAT-11, #188).
- Audit CSV exports neutralise spreadsheet formulas in every column (SEC-17, #189).
- `/site-info` and `wp_site_info` return `admin_email` only to administrators (API-18, #193).

### Added

- MCP tools `wp_whoami`, `wp_purge_cache`, `wp_upload_media`, `wp_recent_changes`, `wp_site_report`, `wp_list_taxonomies` and `wp_list_terms` (API-20, API-21, API-24, #193).
- REST `GET /taxonomies` and `GET /terms`; WP-CLI `taxonomies`, `terms` and `list-snapshots` (API-22, API-24, #193).
- Keyset pagination (`after_id` / `next_after_id`) on content inventory, media audit, broken links and media manifest; WP-CLI `--after_id` (PERF-10, #193).
- `/me/capabilities` returns `connector_enabled`, `read_only_mode` and `tool_permissions` (API-21, #193).
- MCP `tools/list` flags tools the caller cannot use; filter `ai_site_connector_mcp_list_unavailable_tools` hides them (API-19, #193).
- MCP `page`/`offset` and totals for `wp_list_posts` and `wp_list_pages` (API-11, #186).
- MCP tool titles, annotations, `outputSchema` and `structuredContent` (API-07, API-08, #186).
- Cache purge adapters for SiteGround, WP Super Cache, Breeze, Nginx Helper, Kinsta and WP Engine (COMPAT-04, #187).
- Host security diagnosis for AIOS, Solid Security and SiteGround Security, with the exact setting to change (COMPAT-05, #187).
- Claude Code (CLI) connection-pack tab using `claude mcp add --transport http` (UX-10, #190).
- Translation support: `Domain Path`, text-domain loading and `languages/ai-site-connector.pot` (UX-06, #190).
- Connection guides for Claude Code, Windows clients and ChatGPT / claude.ai web connectors (UX-11, UX-31, #190).
- `bin/build-release-zip.sh --wporg` builds a WordPress.org variant without the self-updater and rollback manager (DIST-03, #188).
- readme.txt External services disclosure, current description and FAQ (DIST-01, DIST-02, #188).
- `docs/HOSTING_LIMITS.md`: timeouts, budgets and filters for large sites and proxies (DOCS-02, #193).
- Credentials table shows route scopes, IP allowlist and expiry for each password (UX-18, #185).

### Changed

- Audit webhook delivery is batched through one WP-Cron drain event with retry and backoff (PERF-05, #181).
- `last_request_at` is written at most once a minute (PERF-02, #182).
- Setup Wizard opens Credentials with the new user preselected (UX-16, #185).
- Onboarding step 5 is "Connect your AI tool" and completes on the first agent request (UX-13, #185).
- Object caching keeps shared persistent caches by default; a global flush is opt-in (COMPAT-03, #187).
- Opt-in uninstall cleanup walks every site on multisite and honours each site's setting (COMPAT-07, #187).
- The audit table is probed only on admin and cron requests, and role caps are synced only when they change (PERF-01, PERF-03, #189).
- Audit pruning deletes in batches of 5,000 (PERF-12, #189).
- Content snapshots have a 100-row site quota and a 30-day TTL, preserving interrupted-update recovery (PERF-06, #189).
- Duplicate scans store progress in bounded chunks; SHA-256 work is time-limited and resumable (PERF-07, PERF-08, #189).
- Media-manifest hashing is opt-in and paginated; inventory primes thumbnail caches (PERF-09, PERF-11, #189).
- Claude Desktop / Cursor snippets put the Authorization value in `env` (`AUTH_HEADER`) (UX-31, #190).
- The format picker is an accessible tab list with keyboard support and visible focus (UX-08, UX-09, #190).
- MCP tools are generated from the REST tools catalog; `GET /tools` lists `mcp_tool` and `cli_command` (API-09, #193).
- OpenAPI uses a JSON `requestBody` for writes, adds `operationId`, summaries, response schemas and shared error responses (API-14, API-15, #193).
- Usage counters are written once per request under a database lock (PERF-04, #193).

### Fixed

- MCP notifications get `202 Accepted` with no body (API-02, #186).
- MCP `initialize` negotiates `protocolVersion`; an unsupported `MCP-Protocol-Version` header gets 400 (API-03, #186).
- MCP unknown tool is `-32602`; invalid arguments return an `isError` result (API-04, #186).
- MCP `tools/call` arguments are validated against `inputSchema` (API-05, #186).
- MCP PHP Errors inside a tool return `-32603` and are audit-logged; `ping` no longer crashes; bad JSON is `-32700` (API-06, #186).
- MCP `wp_get_post` returns raw content to editors (API-12, #186).
- Password expiry is read in the site timezone (UX-02, #185).
- API Explorer defaults to GET and confirms other methods, enforced on the server (UX-04, #185).
- API Explorer dispatches routes with path parameters (UX-05, #185).
- Onboarding counts every wizard-created AI user (UX-12, #185).
- Rotate runs the same pre-flight check and offers the same one-time URL as Generate (UX-17, #185).
- The Overview no longer blocks on GitHub; the first update check runs in the background (UX-23, #185).
- Connection Test and API Explorer say they reflect the signed-in admin and link to Effective access preview (UX-28, #185).
- The IP allowlist rejects and names invalid entries (UX-01, #182).
- WordPress is told each release's own Requires PHP / Requires at least / Tested up to; View details shows them (QA-03, #188).
- Audit CSV export passes an explicit escape for PHP 8.4+ (COMPAT-02, #189).
- A REST batch (`/batch/v1`) in which a check refuses one sub-request now returns that denial instead of a fatal HTTP 500; batch calls get the same scope, IP, expiry and permission checks as direct calls (SEC-31, #196).
- PHPStan level 5 passes on the tool-catalog and usage-tracker code (#195).
- Copy buttons report failures and announce results to screen readers (UX-21, #190).
- Untranslatable admin and JS strings now use the text domain (UX-07, #190).
- No-argument tools declare `input_schema` as a JSON object, not `[]` (API-13, #193).

### Developer

These are not shipped in the plugin ZIP.

- Regression tests for redirect SSRF, size cap and sideload authorisation (SEC-31, #180).
- Integration suite for the audit webhook (QA-14, #181).
- Integration and multisite coverage for connection-pack tokens and App Password authorisation (QA-12, #184).
- CI runtime matrix covers PHP 7.4 + WP 5.6 through PHP 8.4 + latest WP and WP 7.1 (COMPAT-01, QA-09, QA-10, #183).
- PHPUnit runs on PHP 7.4, 8.1 and 8.4 (QA-08, #183).
- Required PHPStan level 5 job with WordPress stubs (QA-07, #183).
- Report-only Plugin Check scan of the release build (DIST-05, #183).
- Offline OpenAPI 3.0 validation of the generated spec (API-17, #183).
- MCP conformance suite and `tools/call` error-path tests (API-37, QA-16, #186).
- Updater unit/integration tests and ZIP upgrade smoke for Update now and the WordPress.org ZIP (QA-05, QA-06, #188).
- readme.txt rules: at most 5 tags and a short changelog (DIST-04, #188).
- CI checks that the committed POT is current (UX-06, #190).
- REST/MCP/CLI surface parity test (API-10, #193).
- Fixed main CI: updater test isolation and API-12 reader case (#191).
- The release workflow also publishes the WordPress.org ZIP and its `.sha256`.

## [0.14.0] - 2026-10-09

Minor: a WP-CLI command for the effective-access preview. No REST, MCP or
database changes.

### Added

- `wp ai-connector access-preview` (#167): the Credentials tab's
  effective-access preview (#124) on the command line. It explains whether
  a user, optionally through one Application Password, could run an MCP
  tool, a REST tool or any REST route, and which check would refuse it.
  - It needs an administrator `--user`.
  - `--format=table|json|yaml`.
  - Exit codes: 0 allowed, 1 denied, 2 depends on the request.
  - Read-only: nothing is minted, sent, written or run, and no password is
    printed.

### Development

These are not shipped in the plugin ZIP.

- `main` requires one `CI gate` check (#99). It passes only when every CI
  job succeeded, including each WordPress compatibility row (#170).
- CI downloads (WP-CLI, WordPress, release ZIPs) retry with backoff and
  fail with a clear message, instead of saving an error page as the
  download (#170).
- `bin/dev-site.sh` gives up after a bounded wait when Docker hangs,
  instead of blocking forever (#166). `status` warns when the dev site's
  plugin differs from the deploy record, and `rollback` then refuses.

### Testing

- The runtime smoke covers `access-preview`: the administrator
  requirement, all three exit codes, JSON output equal to the preview
  service, and no audit writes.

## [0.13.1] - 2026-10-06

Patch: a 73% smaller plugin download. No REST, MCP or database changes.

### Changed

- Packaging (#125): the release ZIP shrinks from 1.15 MB to about 313 KB.
  The brand source images in `assets/brand/` stay in the repository and are
  no longer shipped; nothing at runtime used them, and the updater's icons
  are served from GitHub.
- Admin header (#131): shows the approved mint/cyan mark as a 7.6 KB,
  128px PNG (sharp at 64px on 2x screens) instead of a 373 KB SVG. The
  image URL carries the plugin version, so upgraded sites never show a
  cached old image.

### Testing

- The package smoke enforces a 400 KiB ZIP budget and a 20 KiB header
  mark; an integration test checks the header uses the versioned 128px
  mark.

## [0.13.0] - 2026-10-06

Minor: tools for operators and agents around safe content changes,
connection troubleshooting and updates. Adds one MCP tool
(`wp_list_content_snapshots`) and one optional request field
(`text_diff`). No breaking REST, MCP or database changes.

### Added

- Effective-access preview (#124): Credentials → "Effective access
  preview" explains, check by check, whether a credential can run an MCP
  tool, a REST tool or any REST route, and names the check that refuses
  it: expiry, route scopes (the MCP endpoint and the route the tool calls),
  role and post access, tool permissions, read-only mode or the connector
  switch. Plugin settings are shown as not applying to WordPress core
  routes. Read-only: nothing is minted, sent, written or run.
- Live sign-in check (#106): the Connection Test tab mints a temporary
  Application Password, signs in over HTTP with it, revokes it, and
  explains failures (stripped Authorization header, WAF or capability
  block, REST disabled, blocked loopback).
- `wp_list_content_snapshots` MCP tool (#123): lists a post's rollback
  snapshots (ids, state, names of touched fields; never stored values), so
  a new session can recover with `wp_rollback_content`.
- Readable content diffs (#122): opt-in `text_diff` on REST
  `/content/update`, MCP `wp_update_content` and
  `wp ai-connector update-content --text-diff` adds a bounded unified diff
  of the content that would be stored to dry-run previews.
- WP-CLI safe content commands (#108): `wp ai-connector update-content`
  and `wp ai-connector rollback-content`. Dry run unless `--apply`; same
  permissions and checks as REST and MCP.
- Installed Plugins row (#127): "Update to vX.Y.Z" through WordPress's own
  upgrader, or "Check for updates", plus an update status line, a
  Changelog link and a link to the GitHub release.

### Changed

- Wordfence (#133): when Wordfence's "Disable WordPress application
  passwords" option is what blocks Application Passwords, the Credentials,
  Overview and Connection Test tabs, onboarding, credential errors and the
  diagnostics report name it and the one setting to change.
- Agent guidance (#109): MCP tool descriptions and generated agent
  instructions steer agents to `wp_update_content` (dry run, snapshot,
  rollback). `wp_update_post` is marked legacy; no tool was removed.
- Release ZIPs are byte-reproducible (#101): rebuilding a tag gives the
  same sha256 as the published asset.

### Testing

- Integration tests for each item above. The MCP catalog contract test
  freezes the 21 tool names.
- CI's "Reproducible ZIP" step rebuilds the package after touching every
  file and requires identical bytes.

## [0.12.5] - 2026-10-06

Patch: Multisite fixes and a complete tool catalog in the bundled stdio
bridge. No REST, MCP or database contract changes.

### Fixed

- Multisite (#130): a network-activated plugin stays network-activated
  through a self-update or a rollback started from any site's Tools page.
  It used to come back active on only that one site.
- Multisite (#129): each site's `openapi.json` names its own REST endpoint.
  The cached document used to be shared network-wide, so a site could
  advertise another site's URL for up to an hour.
- Stdio bridge (#112): `examples/mcp-server` now lists the tools the site
  actually offers (all 20, including safe content update and rollback)
  instead of a hard-coded 9. It also honours a pack's `mcp_endpoint`.
- Docs tab (#132): the Features link no longer carries a stale "(v0.2.0)"
  label.

### Testing

- New CI job "Multisite activation": a two-site network checks
  update/rollback activation scope and per-site OpenAPI documents.
- The bridge contract test runs the real bridge against a mock MCP
  endpoint.

## [0.12.4] - 2026-10-06

Patch: seven fixes from an independent code audit. **Behaviour changes:**
legacy MCP post tools now refuse unknown post types and report failed REST
calls as tool errors.

### Fixed

- Content updates (#117): an SEO value that is an array, object, null or
  (outside `noindex`) a boolean is refused with a 400 naming the field. Such
  values used to be coerced to an empty string, which deleted the existing
  metadata. An explicit `""` still clears a field.
- MCP legacy tools (#111): `wp_get_post`, `wp_create_post`,
  `wp_update_post`, `wp_list_posts` / `wp_list_pages` and the
  site/plugin/theme info tools return `isError: true` with status, code and
  message when the underlying REST call fails. They used to report success.
- MCP legacy tools (#118): `post_type` must be registered with
  `show_in_rest`. Custom types use their own REST route; unknown types and
  typos (e.g. `pages`) are refused instead of silently creating a blog post.
- Credentials (#113): the "Create/update posts" and "Create/update pages"
  scope presets now allow updating existing items (`POST /wp/v2/posts/{id}`).
  DELETE, reads and other collections stay denied. Credentials created
  earlier keep their stored scope: to allow updates, regenerate them or add
  `POST /wp/v2/posts/*`.
- Uninstall (#116): an opted-in wipe also removes tool permissions,
  read-only mode, webhook and digest settings (including the webhook
  secret), onboarding state, Cloudflare settings, plugin transients and
  unused pack tokens. The default preserve-everything path is unchanged.
- OpenAPI (#120): templated routes such as `/content/snapshots/{id}` declare
  their variables as required path parameters, so generated clients
  substitute them.
- Connection Test (#121): the timestamp is recorded only for requests that
  actually succeeded. Denied, missing and failed MCP calls no longer refresh
  it. The label now reads "Last successful plugin API request (REST or MCP)".

### Compatibility and upgrade

- CI: integration suite (104 cases) on WordPress 5.6, 6.5, 6.8, 6.9, 7.0
  (PHP 8.0) and current stable (PHP 8.3); syntax checks on PHP 7.4–8.4.
  Requirements unchanged.
- MCP clients that relied on `wp_create_post` falling back to posts for an
  unknown `post_type` now get an error and must send `post`, `page` or
  another REST-enabled type.

## [0.12.3] - 2026-10-05

Patch for two P1 defects: rollback could destroy the installed plugin, and
the generated Claude Desktop / Cursor MCP snippets pointed at a route that
does not exist. No REST, MCP or WP-CLI contract changes; no database changes.

### Fixed

- Rollback (#114): backups are verified before they can be used.
  - Pre-update backups are built in a hidden staging directory, compared
    file by file with the installed plugin, given a sha256 manifest, and
    only then moved into place. An interrupted copy never shows up as a
    backup.
  - The Rollback list offers only backups that match their manifest and can
    boot. Manifest-less backups from older releases stay available if
    complete.
  - Rollback validates the target, saves a verified copy of the installed
    version, and stages and verifies the replacement before touching the
    installed plugin. It then swaps the directories and restores the
    original if the swap fails.
  - Symlinked plugin directories are refused.
  - The backup directory is created recursively, so the first pre-update
    backup on a site without `wp-content/upgrade-backups` no longer fails.
- Connection packs (#119): the Claude Desktop and Cursor snippets now point
  `mcp-remote` at `/wp-json/ai-site-connector/v1/mcp` (built with
  `rest_url()`, so subdirectory and plain-permalink sites work) instead of
  the non-existent `/wp-json/mcp`. Packs gain an `mcp_endpoint` field. The
  curl, Python and Node snippets are unchanged.

### Upgrade notes

- If you set up Claude Desktop or Cursor from a pack generated by 0.12.2 or
  earlier, change the URL in `mcp-remote`'s arguments to
  `<site>/wp-json/ai-site-connector/v1/mcp`, or generate a new pack.
- Upgrade by replacing the plugin files (self-updater or ZIP). To roll back,
  use the Rollback button (now verified) or reinstall the 0.12.2 ZIP.

## [0.12.2] - 2026-10-05

Patch: admin-screen accessibility and layout fixes found by a headless audit
of a live install, plus the new plugin icon. No REST, MCP or WP-CLI
behaviour changes; no database changes.

### Fixed

- Permissions tab: each tool checkbox is labelled by the tool name and
  described by its description, so screen readers announce which permission
  is being changed, and clicking the name toggles it (#102).
- Admin forms no longer repeat `id="ai_site_connector_nonce"` /
  `id="_wpnonce"` on one page. Nonce names and checks are unchanged (#102).
- Phone-width screens: wide tables scroll inside their card instead of the
  whole page, and settings tables stack (Connection Test, Credentials,
  Permissions, Audit Log, API Explorer) (#103).
- Connection Test: "Run REST self-test" returns to the Connection Test tab
  instead of Overview (#104).
- Admin notices, including the first-run welcome, render below the page
  header instead of between the title and its description (#105).

### Changed

- New plugin icon in the admin page header and in the wordmark, banner and
  updater artwork (#96). The SVGs stay self-contained in the ZIP.

### Development

- `bin/dev-site.sh`: persistent local dev WordPress with exact-SHA deploys,
  installed-file verification, database snapshots, rollback, fixtures and a
  headless admin audit (#100). Not part of the plugin ZIP.

### Compatibility and upgrade

- CI: integration suite on WordPress 5.6, 6.5, 6.8, 6.9 and 7.0 (PHP 8.0)
  and current stable (PHP 8.3); PHPUnit on PHP 8.1; syntax checks on PHP
  7.4–8.4. Requirements unchanged: WordPress 5.6+, PHP 7.4+.
- Upgrade from 0.12.1 by replacing the plugin files (self-updater or ZIP).
  To roll back, reinstall the 0.12.1 ZIP.

### Known issue

- #114 (present since the rollback feature was added, not new in 0.12.2):
  the Overview **Rollback** button does not validate a backup before
  replacing the installed plugin. If a pre-update backup was interrupted,
  rolling back to it can leave the plugin missing or broken. Until a fix
  ships, roll back by reinstalling a release ZIP instead.

## [0.12.1] - 2026-10-05

Patch from the v0.12.0 release audit. **Behaviour change:** MCP
`wp_create_post` / `wp_update_post` now require the default-off
`write_content` permission and honour read-only mode.

### Fixed

- MCP `wp_create_post` and `wp_update_post` now require the `write_content`
  tool permission and honour read-only mode, like every other write path;
  previously they wrote through core routes with only the user's WordPress
  capabilities. Clients that relied on them must enable `write_content`
  (or use `wp_update_content`).
- WP-CLI `content-inventory`, `broken-links`, `media-audit` and
  `media-duplicates` now require `--user` instead of printing an empty
  result as nobody.
- `/.well-known/ai-site-connector.json` reports `status: disabled` while the
  site-wide switch is off.
- `GET /content/snapshots/<id>` also requires the `read_content` tool
  permission.
- Docs: security model and route docblock list the content update routes and
  snapshot data retention; README SEO section; README images use absolute
  URLs so they render from the installed plugin too.

## [0.12.0] - 2026-10-05

Adds the first general-purpose write tool — safe content update with
dry-run, snapshot and rollback — off by default. Duplicate detection becomes
library-wide; export manifests state their coverage. **Breaking for
duplicate-scan clients:** `after_id` on `/media/duplicates` now returns 400;
continue scans with `scan_id` until `complete` is true. Tested on WordPress
5.6 through 7.1.2.

### Added

- Safe content update (#70): `POST /content/update`, `POST /content/rollback`,
  `GET /content/snapshots/<id>`, MCP `wp_update_content` / `wp_rollback_content`.
  Dry-run by default; real writes need the default-off `write_content`
  permission (SEO also `update_seo`); validation under current permissions;
  stored-value-accurate diffs; snapshot before writing; verified writes with
  restore-on-failure; conflict-aware, re-authorised rollback. Snapshots are
  non-autoloaded options, removed when the post is deleted and on uninstall
  wipe. Four second-pass reviews; see `docs/development/M7_REVIEW.md`.

### Changed

- `manifest-index.json` / bundle `index` entries now carry `complete`, `scope`
  and `limitations`, so partial scans (truncation, partial posts, hash budget,
  unreadable or oversized files, scan-window-only duplicate pairing, omitted
  self-test checks) are never mistaken for a complete audit; the CLI warns for
  each incomplete file.
- Duplicate media detection is library-wide and resumable (#88): calls
  return `scan_id` / `complete`, progress is kept server-side per caller,
  and `by_filename` / `by_hash` pair files across the whole library (no more
  per-window pairing). `after_id` is no longer supported (400); the CLI and
  the export bundle drive scans to completion.

## [0.11.0] - 2026-10-05

Media audit, duplicate media, offline broken-link scanning, a deterministic
GitHub-ready manifest bundle and a site-wide disable switch — each as a REST
route, an MCP tool and a WP-CLI command. Additive; the only behaviour change
for existing routes is that callers who cannot edit others' posts now see
inventory totals for their own posts only. Tested on WordPress 5.6 through
7.1.2.

### Added

- Media SEO audit (#64): `GET /media/audit`, MCP `wp_media_audit`,
  `wp ai-connector media-audit` — paginated issue report per attachment.
- Duplicate media detection (#65): `GET /media/duplicates`, MCP
  `wp_media_duplicates`, `wp ai-connector media-duplicates` — filename and
  SHA-256 groups, size-collision-first hashing within byte budgets, resumable
  bounded scan, uploads-confined file access, never deletes.
- Broken internal link scanner (#66): `GET /content/broken-links`, MCP
  `wp_broken_links`, `wp ai-connector broken-links` — resolved offline
  against the database and uploads (never makes HTTP requests).
- Export bundle (#73) and deterministic GitHub-ready manifests (#74):
  `GET /export/bundle`, MCP `wp_export_bundle`, `wp ai-connector export
  --dir=<path>` — eight manifests + sha256 index, byte-identical across runs
  of an unchanged site, per-section caps and failure isolation, no secrets.

- Site-wide switch (#75): `wp ai-connector disable|enable` (administrator
  `--user`, confirmation unless `--yes`, audit-logged). While disabled every
  route in the plugin namespace except `/health` — including MCP — returns
  503; `/health` reports `enabled`; `wp ai-connector status` shows the state.

### Changed

- Content inventory and the link scanner scope their queries to the caller's
  own posts when the caller cannot edit others' posts, so totals no longer
  count other users' drafts/private posts.

### Fixed

- MCP `dispatch_checked()` no longer fatals on WordPress < 5.7, where
  `rest_pre_dispatch` errors are returned unconverted.

## [0.10.0] - 2026-10-05

New read-only diagnostics and content-inventory tools, each available as a
REST route, an MCP tool and a WP-CLI command, plus a plugin-neutral SEO
layer. Additive: no existing route, tool or option changes shape except the
new `omitted_forbidden` field on two export routes. Tested on WordPress 5.6
through 7.1.2.

### Added

- Diagnostics tools, each as REST route + MCP tool + WP-CLI command over one
  shared service: MCP self-test (#72), REST route inventory (#71), page
  builder detector (#69), redirect export (#67).
- `AI_Site_Connector_SEO` abstraction (#68): plugin-neutral reads for Rank
  Math, Yoast, SEOPress, AIOSEO 4 (custom table) and native fallback; guarded,
  dry-run-by-default writes with per-post `edit_post` checks.
- Content inventory export (#63): `GET /export/content-inventory`, MCP
  `wp_content_inventory`, `wp ai-connector content-inventory` — paginated,
  filterable, JSON or formula-safe CSV, terms + SEO fields, per-post access.
- In-WordPress integration suite (`tests/integration/`) run by the runtime
  smoke job.

### Changed

- `readme.txt` `Tested up to: 7.1` (runtime smoke + integration suite pass on
  WordPress 7.1.2); CI compat matrix gains a 7.0 row; the runtime smoke logs
  the installed WordPress version.
- Release workflow is the single publisher and now refuses to publish unless
  all version fields match the tag, the tag is on `main`, required CI checks
  passed for that SHA, and no release exists yet; attaches a `.sha256` and
  uses the CHANGELOG section as release notes. `bin/check-version.sh` checks
  version consistency in CI. New `Release ZIP install + upgrade` CI job.

### Fixed

- `/export/recent-changes`, `/export/media-manifest` and `/export/page/<id>`
  now follow the same per-item conventions as the content inventory:
  recent changes lists only posts the caller can edit, the media manifest
  only attachments the caller can read (both report `omitted_forbidden`),
  and never-published drafts are no longer dropped by the `since` filter or
  reported with a `0000-00-00` GMT date.
- CI: PHPUnit discovered zero tests and still passed; it now runs 40 tests
  and fails on an empty run. Three latent test-harness bugs fixed.
- Local `composer phpcs` scanned zero files when the checkout path contained
  `/GitHub/`.

## [0.9.1] - 2026-05-11

Compatibility + connection-pack UX patch. Closes #55 and #62.

### Changed

- `readme.txt` `Tested up to: 6.5` → `6.9`. Grounds the public compatibility
  claim in the green `wordpress-runtime` CI job, which has been exercising
  `WP_VERSION=latest` (= 6.9.x at this writing — wordpress.org reports
  `current: 6.9.4`) against every push since v0.7.0. Closes #55.
- `wordpress-version-compat` CI matrix gains `6.8` and `6.9` rows (still
  `continue-on-error: true`). Named-version smoke now spans 5.6 → 6.9,
  complementing the unnamed `latest` row.
- **Connection-pack: Claude Desktop / Cursor MCP tabs now use `mcp-remote`**
  instead of pointing at a local stdio bridge with an
  `/absolute/path/to/your-wordpress-mcp-server/index.js` placeholder
  (closes #62). The generated `claude_desktop_config.json` /
  `.cursor/mcp.json` snippet now drives
  `npx -y mcp-remote <site>/wp-json/ai-site-connector/v1/mcp --header
  Authorization:Basic <b64(user:app-password)>`, with the Basic Auth header
  pre-baked at generation time. Paste the snippet, restart Claude Desktop /
  Cursor, done — no path edit, no `npm install`, no env-var wire-up. Node
  18+ requirement on the operator's machine is unchanged.
- `examples/mcp-server/README.md` and the top-level `README.md` reframe the
  bundled local stdio bridge as the **advanced fallback** for air-gapped,
  debugging, and hand-modified workflows. The bridge source still ships
  unchanged — it just isn't the recommended path anymore.

### Notes

- No source / class / REST behavior changes. The plugin's HTTP MCP endpoint
  at `POST /wp-json/ai-site-connector/v1/mcp` (`AI_Site_Connector_MCP_Server`,
  JSON-RPC 2.0, protocol version `2025-06-18`) is unchanged — the new
  snippet just stops asking the operator to also run a local Node bridge
  on top of it.
- No new auth surface. The Basic Auth credential was already plaintext in
  the previous `env` block in the same `claude_desktop_config.json` file,
  so the at-rest threat model is identical.
- `examples/mcp-server/package.json` bumped to 0.9.1 in lockstep with the
  plugin to satisfy the version-sync guard added in v0.9.0.

## [0.9.0] - 2026-05-11

Audit-approved batch release. Closes 12 issues opened during the v0.8.1
post-release audit (issues #46–#58). Highlights: two SSRF guards, a
constant-first secret-storage path, CI back on green, and substantial
documentation work.

### Added

- `includes/class-url-guard.php` — shared SSRF guard with
  `check_outbound_safe($url, $context)` and a pure `is_blocked_ip($ip)`
  helper. Uses PHP's `FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE`
  plus an explicit `169.254.*` belt-and-suspenders check; resolves every A
  + AAAA record before deciding. New filter
  `ai_site_connector_url_guard_allow_host` for operators with legitimate
  internal endpoints.
- Three wp-config constants for secret storage, all constant-first with
  the existing wp_option as fallback: `AI_SITE_CONNECTOR_WEBHOOK_SECRET`,
  `AI_SITE_CONNECTOR_CLOUDFLARE_TOKEN`, `AI_SITE_CONNECTOR_CLOUDFLARE_ZONE_ID`.
  New helper `AI_Site_Connector_Audit_Webhook::secret_source()` returns
  `'constant' | 'option' | 'none'`.
- New `docs/DISCOVERY.md` documents the
  `/.well-known/ai-site-connector.json` payload, every field, the
  `spec_version` contract, the kill switch, and how to consume it.
- README gains a "MCP — Claude Desktop / Cursor (stdio bridge)" section
  linking to `examples/mcp-server/README.md`, and a "Discovery" section
  linking to `docs/DISCOVERY.md`.
- PHP 8.4 in the CI lint matrix (8.5 deferred until `shivammathur/setup-php`
  ships a stable image).
- New `wordpress-version-compat` CI job runs `tests/runtime-smoke.sh`
  against WP 5.6 and WP 6.5 in addition to `latest`. Marked
  `continue-on-error: true` initially.
- Release workflow now guards: CHANGELOG entry presence for the resolved
  version, and MCP example version matching the plugin version.
- Runtime smoke now validates the discovery JSON shape (every documented
  field present, correct types).
- PHPUnit coverage: `test-class-discovery.php` pins the public payload
  shape; `test-class-permissions.php` covers catalog defaults +
  `require_permission()` deny/allow paths; `test-class-url-guard.php`
  covers the SSRF blocklist.

### Changed

- `POST /media/sideload` and the audit-log webhook delivery now run every
  outbound URL through `AI_Site_Connector_Url_Guard::check_outbound_safe()`.
  At save time the admin gets an inline error; at send time the failure is
  recorded on the audit log. Previously the only validation was a
  scheme-only check.
- `class-discovery.php` `maybe_serve()` is refactored to call a new pure
  `build_payload()` method — no HTTP behavior change, but the payload
  shape is now unit-testable.
- README REST endpoints section enumerates all 19 routes grouped by
  purpose; the misleading "no write endpoints" claim (and matching line
  in `class-rest-controller.php`'s file header) is replaced with a
  "permission-slug gated write surface" framing that matches what the
  plugin has actually shipped since v0.4.0.

### Fixed

- CI on `main` is green again. `WordPress.Security.ValidatedSanitizedInput.InputNotSanitized`
  on `$_POST['ai_site_connector_perms']` in `class-permissions.php` —
  values are now `array_map( 'rest_sanitize_boolean', wp_unslash( ... ) )`'d.
  `WordPress.WP.I18n.UnorderedPlaceholdersText` on the export-result
  renderer — placeholders reordered and translators comments added.
- `examples/mcp-server/package.json` was at `0.8.0` while the plugin had
  shipped `0.8.1`. Bumped to match, and the release workflow now refuses
  to publish a tag when the two diverge.

### Security

- Two SSRF holes (media sideload, webhook delivery) closed by the URL
  guard — both could have been used by an authenticated caller to probe
  cloud metadata endpoints or internal services.
- Two plaintext-in-options secrets (webhook HMAC, Cloudflare token) now
  have a constant-first read path; encryption at rest remains a possible
  future improvement.

### Documentation

- `CHANGELOG.md` backfilled with entries for v0.5.0 → v0.8.1 (which had
  drifted off the file while shipping through `readme.txt`).
- Plugin header documents the new wp-config constants.

## [0.8.1] - 2026-05-11

### Fixed

- Clicking the in-plugin "Update now" button no longer leaves the plugin deactivated after the file swap (closes #44). `Plugin_Upgrader::upgrade()` deactivates the plugin via `upgrader_pre_install` but never re-activates on the single-plugin code path — only the bulk-upgrade path does that. `handle_run_update` now captures the pre-upgrade active state and explicitly calls `activate_plugin()` after a successful swap. If re-activation fails (e.g. the new code has a fatal), the redirect now bounces to the core Plugins screen so the operator sees the error inline instead of getting a 403 on the plugin's admin page (which the deactivated plugin no longer registers).

### Added

- New audit events: `update_reactivated` on the recovery path; `update_reactivation_failed` when `activate_plugin()` returns a `WP_Error`.

### Notes

- Affects every release that shipped the self-updater (v0.2.0 through v0.8.0). The native Dashboard → Updates / Plugins-screen "Update" buttons and `wp plugin update ai-site-connector` were never affected — only the in-plugin "Update now" path.

## [0.8.0] - 2026-05-11

Discovery + quality release.

### Added

- OpenAPI 3 spec at `GET /wp-json/ai-site-connector/v1/openapi.json` (closes #17). Generated from the live REST registry — new routes appear automatically. 1-hour cache, busted on plugin version change. Public read-only.
- `/.well-known/ai-site-connector.json` discovery file (closes #18). Tiny public JSON that AI tools can fetch to auto-detect the plugin's REST namespace, MCP endpoint, OpenAPI URL, and supported auth methods. New `AI_SITE_CONNECTOR_DISCOVERY_DISABLE` kill switch.
- Bundled stdio MCP server source in `examples/mcp-server/` (closes #16). Node 18+ Server that speaks MCP over stdio (Claude Desktop / Cursor's preferred transport) and forwards every `tools/call` to the plugin's HTTP MCP endpoint. Ships source-only — `npm install` locally then point your AI tool's config at `node /path/to/index.mjs`.
- PHPUnit unit-test suite (closes #3). wp-mock based — runs in CI in under 5 seconds with no MySQL. Covers caps map (`class-roles`), Application Password wrapper contract (`class-application-passwords`), and per-password meta matcher helpers (CIDR + route scope). New CI job runs `composer test` on every PR.

## [0.7.0] - 2026-05-11

Observability release — visibility into audit events and per-credential usage.

### Added

- Audit log: date range + free-text search + 50-rows-per-page pagination, on top of the action/tool/status filters + CSV export that shipped in v0.4.0 (closes #20).
- Per-Application-Password usage roll-ups (closes #19): request counts, error counts, top routes by UUID, 7-day window on the Credentials tab. Sampling knob `AI_SITE_CONNECTOR_USAGE_SAMPLE_RATE` for high-traffic sites.
- Audit-log webhook forwarder (closes #14): post every selected event to Slack / Discord / Datadog / generic JSON. Non-blocking delivery, HMAC-SHA256 signature when a secret is configured, host-only redacted error logging.
- One-click diagnostic report download (closes #21): button on the Diagnostics tab streams the full `Diagnostics::generate()` payload as a JSON attachment. New filter `ai_site_connector_diagnostic_report` for redaction.
- Configurable audit-log retention in the admin UI (closes #23): numeric input on the Audit tab, server-clamped to [1, 3650] days. Filter still wins when defined in code.
- New internal action `ai_site_connector_audit_recorded` so future features (and 3rd-party code) can react to audit writes without polling.

## [0.6.0] - 2026-05-11

Hardening release — per-Application-Password security controls.

### Added

- Atomic password rotation (closes #4): `wp ai-connector rotate-password` + admin "Rotate" button + `POST /credentials/rotate-password` REST route. Mints a new password preserving scopes/IP/expiry, revokes the old in one atomic step, rolls back on failure.
- One-time-token connection-pack download (closes #6): generate a single-use signed URL the admin can DM. Returns the pack JSON exactly once with `Content-Disposition: attachment`, then 410s. 5-minute TTL.
- Per-password REST scopes (closes #12): allow-list of method+route entries per Application Password. Enforced at `rest_pre_dispatch` priority 9 with 403 `scope_off`. UI checkbox tree on the Credentials tab.
- Application Password expiration (closes #13): optional `expires_at` per password. Same-day expiries refused at REST auth with 401 `expired`. Daily WP-Cron auto-revokes expired credentials and sends a reminder email 7 days before expiry.
- Per-password IP allowlist (closes #15): CIDR ranges (IPv4 + IPv6) per password. Enforced at REST auth with 403 `ip_off`. Reverse-proxy aware via `WP_TRUSTED_PROXIES` constant + `ai_site_connector_request_ip` filter.

### Changed

- New shared infrastructure: `AI_Site_Connector_App_Password_Meta` (sidecar metadata for scopes/IP/expiry/usage counters), `AI_Site_Connector_App_Password_Resolver` (per-request UUID resolver hooking the WP 5.7+ `application_password_did_authenticate` action).

## [0.5.2] - 2026-05-11

### Fixed

- Self-updater Updates card now auto-populates on first visit instead of showing "Not checked yet" until WordPress's own `update_plugins` schedule fires. New `AI_Site_Connector_Updater::ensure_check()` does a synchronous GitHub fetch when the cache is empty.
- Defensive `class_exists()` guard around the Updates card render — if the updater file is ever missing or surgically disabled, the card now degrades gracefully instead of throwing.

### Added

- Daily WP-Cron `ai_site_connector_update_check` pre-warms the release cache so fleet operators who never open the admin still get fresh status.

### Changed

- Activation now clears the `update_plugins` and AI Site Connector release transients so newly-activated installs immediately check fresh.

## [0.5.0] - 2026-05-11

### Added

- First-run onboarding wizard with a 5-step "Get Started" tab + welcome notice (closes #31).
- Backup-before-update + one-click rollback. Each self-update snapshots the previous plugin folder to `wp-content/upgrade-backups/ai-site-connector/{version}/`. Keeps the last 3, never deletes the currently-installed version (closes #32).
- Pre-flight verification on Application Password generation. Server-side probe of `/wp/v2/users/me` with the new credentials, with per-status hints (401 = Authorization-header stripping, 403 = caps/WAF, 404 = REST off, 5xx = server error) (closes #33).
- Sample agent code in `examples/{python,node,bash}/` — three runnable reference clients demonstrating the full flow (health, list, create, upload) (closes #34).
- MCP HTTP transport endpoint at `/wp-json/ai-site-connector/v1/mcp` speaking JSON-RPC 2.0. Supports `initialize`, `tools/list`, `tools/call`, `ping`. 9 tools wrap the plugin's REST endpoints + core WP post operations via internal `rest_do_request`. New `AI_SITE_CONNECTOR_MCP_DISABLE` constant (closes #35).
- Daily / weekly audit-log email digest. Configurable cadence, recipients, "Send test digest now". Empty windows skipped on auto-runs (closes #36).
- In-admin REST endpoint explorer ("API Explorer" tab). Lists the plugin's REST routes plus a curated set of `wp/v2/*` routes with an inline "Try it" button. Internal dispatch via `rest_do_request` — no HTTP loopback (closes #37).

## [0.4.0] - 2026-05-11

Numbered 0.4.0 (not 0.2.0) because v0.2.0 and v0.3.0 had already been
published from a parallel `claude/feature-batch-2` branch (native GH
updater, exec-bit CI fix, tool-specific connection packs) before this
feature batch landed on `main`. Skipping the colliding numbers keeps
the published-versions timeline monotonic.



### Added

#### MCP tool surface

- **Connection Test tab** (Tools → AI Site Connector → Connection Test). Verifies every link in the MCP chain — HTTPS, REST API reachable, Application Passwords available, MCP routes registered, read-only mode, last successful MCP request timestamp. Lists every tool with its allow/deny state for the current user. Includes a copy-paste agent prompt that contains no secret.
- **Tool whitelist + permission guard** (`includes/class-permissions.php`). Central gate consulted by every MCP tool before execution. Permission keys:
  - `read_content` (default on)
  - `view_diagnostics` (default on)
  - `export_manifest` (default on)
  - `write_content`
  - `upload_media`
  - `update_seo`
  - `purge_cache`
  - `update_options`
  - `destructive_operations`
  - Global **read-only mode** toggle implicitly denies every non-read tool.
- **Site capability report** at `GET /ai-site-connector/v1/diagnostics/site-report`. WordPress/PHP versions, active theme + parent, active plugins normalized, page-builder detection (Elementor, Beaver Builder, Divi, block themes, Oxygen, Bricks), SEO plugin detection (Rank Math, Yoast, AIOSEO, SEOPress), cache plugin detection, REST namespace routes, current user capability snapshot, ini limits, cron health, uploads writability.
- **Cache purge tool** at `POST /ai-site-connector/v1/cache/purge`. Layers (each independently toggleable in the request body):
  - `object` — `wp_cache_flush()`
  - `rocket` — `rocket_clean_domain()` + `rocket_clean_minify()`
  - `litespeed` — `LiteSpeed_Cache_API::purge_all()` / `\LiteSpeed\Purge::purge_all()` / `litespeed_purge_all` action
  - `w3tc` — `w3tc_flush_all()`
  - `elementor` — `\Elementor\Plugin::$instance->files_manager->clear_cache()`
  - `cloudflare` — REST call to `api.cloudflare.com/.../purge_cache` (only when both `ai_site_connector_cloudflare_api_token` and `ai_site_connector_cloudflare_zone_id` options are set)
  - Returns structured `{ success, purged[], skipped[], warnings[] }`.
- **Safe media upload** at `POST /ai-site-connector/v1/media/sideload`. URL-sideload only (no `base64_decode`, no multipart hand-rolling). Sanitises filename, validates mime via `wp_handle_sideload`, sets attachment title/alt/caption/description, optionally `set_post_thumbnail()` and writes Yoast / Rank Math social-image meta when those plugins are active. AIOSEO is detected and reported as a warning (custom-table backend, not safely auto-writable).
- **Export / repo-sync helpers**:
  - `GET /export/media-manifest` — attachment_id, url, filename, title, alt, caption, description, attached_to, mime_type, size_bytes, sha256 (best-effort, capped at 200 MB per file), modified_gmt.
  - `GET /export/recent-changes` — posts + pages newer than `since`, with content hash for diffing.
  - `GET /export/page/<id>` — single post/page body with featured-image reference.
  - `GET /export/site-manifest` — counts + recent + detected plugins in one call.
  - Admin "Export" tab buttons write the same payloads to `wp-content/uploads/ai-site-connector/exports/*.json` with an auto-dropped `noindex` `.htaccess`.
- **Available-tools list** at `GET /tools` — name, method, route, permission key, allow state for the calling user, last successful MCP request timestamp.

#### Audit log v2

- Schema upgrade adds `tool`, `target_type`, `target_id`, `status`, `summary`, `request_hash`, `ip_hash`, `meta` columns plus indexes on `tool`, `status`, and `(target_type, target_id)`. dbDelta migrates v1 tables in place; pre-existing rows keep their original values and get defaults for new columns.
- `ip_hash` is SHA-256 keyed by `wp_salt('auth')` — same visitor on a different site hashes to a different value, defeating cross-site correlation from a stolen dump.
- New `record()` signature accepts `tool`, `status` (`success` / `failure` / `denied` / `info`), `target_type`, `target_id`, `summary`, `request_hash`, and `meta` (JSON-encoded, 64 KB cap). The legacy v1 signature (`actor_user_id`, `target_user_id`, `message`) keeps working — additions are purely opt-in.
- New filters:
  - `ai_site_connector_log_raw_ip` — return `''` to store only the hash, no raw IP at rest.
  - `ai_site_connector_can_execute_tool` — final allow/deny override for every tool decision.
- Admin Audit Log tab gains a filter form (action, tool, status) and a "Download filtered rows as CSV" button.

### Changed

- Tool denials are themselves audited (`tool_denied` action) with the deny reason in `meta.reason` — silent denies were a security anti-pattern.
- The `/health` and `/me/capabilities` endpoints are unchanged but now coexist with the v0.2 tool surface.

### Security

- Every new write path is gated by `AI_Site_Connector_Permissions::require_permission()` AND the underlying WP capability check.
- No new use of `eval`, `shell_exec`, `exec`, `passthru`, `system`, `proc_open`, `popen`, `assert`, `create_function`, or `base64_decode`. `tests/security-grep.sh` enforces this.
- Cloudflare API token and zone ID are read from WP options (`ai_site_connector_cloudflare_api_token`, `ai_site_connector_cloudflare_zone_id`) only — never hardcoded. Cache purge skips Cloudflare entirely when either is empty.
- Export directory gets an auto-dropped `.htaccess` with `Options -Indexes` and `X-Robots-Tag: noindex, nofollow`.

### Documentation

- New `docs/FEATURES.md` — per-feature reference with REST request shapes.
- New `docs/RELEASE_CHECKLIST.md` — release process.
- New `docs/RELEASE_NOTES_0.2.0.md`.
- `docs/SECURITY_MODEL.md` extended with the permission-guard layer and audit-log v2 retention contract.

### Migration notes

- DB schema upgrade from v1 → v2 runs automatically on `plugins_loaded` (`maybe_upgrade()`). dbDelta is non-destructive — existing rows are preserved.
- No breaking changes to the v0.1 REST surface. Existing AI agents continue to work unchanged.
- Tool permissions default conservatively: any write/destructive tool must be explicitly enabled in the new Permissions tab before agents can call it. Read-only introspection (`read_content`, `view_diagnostics`, `export_manifest`) is on by default.

## [0.1.0] - Initial release
