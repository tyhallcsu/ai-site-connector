# Release notes — v0.19.0

The round 7 release after v0.18.0: rate limits for AI credentials on core
REST routes, per-site limits for multisite Application Passwords, a request
correlation ID end to end, a complete audit CSV export, and JSON errors from
WP-CLI (#269–#274).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **Request correlation ID:** every REST and MCP request gets an ID, sent
  as `X-Request-Id`, added to plugin and MCP error payloads and stored in
  the audit log. Paste it into the Audit tab search to find the row (#272).
- **Site allowlist (multisite):** an Application Password can be limited to
  listed sites from the Credentials form ("Sites") or
  `wp ai-connector generate-password --sites=1,3`. Other sites refuse it
  with 403 `rest_forbidden_site` (#271).
- **Complete audit CSV:** the export streams every matching row in batches
  of 500 instead of stopping at 500 (#272).
- **WP-CLI JSON errors:** with `--format=json`, errors are one JSON line on
  stderr with `code`, `canonical_code`, `message` and `data` (#270).
- **Fewer queries:** `wp_list_comments` primes parent posts and skips the
  per-row comment-page COUNT; `wp_network_sites` loads a page of sites in
  one query and switches blogs once per row (#270, #271).
- **Accessibility:** scrollable connection-pack code blocks are keyboard
  focusable, and the axe gate now covers every tab and post-action state
  (#274).

## Security

- AI credentials are rate-limited on WordPress core REST routes, and a
  `/batch/v1` call counts once per sub-request (#269).
- Site-limited passwords are refused outside their allowlist, including on
  sites where the connector is not active, through a must-use site guard or
  a stored hash core cannot verify alone (fail closed) (#271).

## Upgrade notes

No routes are removed. Check these:

- **Core REST rate limits.** Agents that make many `/wp/v2` or `/batch/v1`
  calls with an AI credential can now get 429. Raise the `requests` bucket
  with `ai_site_connector_rate_limits` if needed (#269).
- **Audit schema 4.** The audit log table gains a `request_id` column and
  index on first load; the CSV appends a `request_id` column last (#272).
- **`X-Request-Id`.** A well-formed incoming header is reused; turn that off
  with `ai_site_connector_honour_incoming_request_id` (#272).
- **Site guard mu-plugin.** On multisite, saving a site allowlist may
  install `wp-content/mu-plugins/ai-site-connector-site-guard.php`. Its
  template ships in the new top-level `mu-plugin/` folder of the ZIP. If
  the mu-plugins folder is not writable and the connector is not
  network-active, site-limited passwords work only where the connector
  runs (#271).
- **WP-CLI.** Scripts that pass `--format=json` and parse error text should
  read the JSON line on stderr instead (#270).
- **Comment links.** `wp_list_comments` links are the post permalink plus
  `#comment-ID`; with paged comments they open the default comment page
  (#270).

## Developer

The axe gate runs `php -S` with workers and checks all eleven tabs plus
post-action states, with flash fixtures shared with the admin HTML
snapshots (#274). CI drops the Microsoft apt source before `apt-get update`
to avoid intermittent 403s (#273).

## Upgrade and rollback

Download `ai-site-connector-v0.19.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256`.

To roll back, reinstall the v0.18.0 ZIP from the Releases page. Settings
and data are kept; the `request_id` audit column stays in the table. On
multisite, clear the site allowlist of any password limited to listed sites
before rolling back (v0.18.0 cannot read a wrapped hash, so such a password
may stop working), then remove
`wp-content/mu-plugins/ai-site-connector-site-guard.php` if it was
installed.
