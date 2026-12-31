# Release notes — v0.71.0

The round 58 release after v0.70.0: AI clients can no longer store
custom CSS (#655), URLs whose host cURL would rewrite are refused
(#654), more invalid list filters get a 400 (#656, #658, #659), and
WP-CLI and the Credentials tab handle bad input and repeated submits
safely (#657).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **No custom CSS from AI clients:** an AI client on an Administrator
  cannot restyle or hide parts of the site through global styles, single
  blocks or block widgets. CSS an admin stored survives its other edits
  (R58SEC-02, #655).
- **Checked address, same address:** media sideload and webhook URLs are
  refused when WordPress or cURL could connect to another host or port
  than the one that was checked (R58SEC-01, #654).
- **Rotate twice, one new password:** a repeated Rotate returns to the
  first connection pack instead of an error (R58UX-01, #657).

## Upgrade notes

No routes, tools, commands, settings or filters are added or removed.
Check these:

- **Webhook and sideload URLs.** A webhook saved with a Unicode domain
  stops delivering until you save it again in its `xn--` form. Numeric
  IPv4 forms, a trailing dot, percent-encoded hosts, port 443 on
  `http://` and port 80 on `https://` are refused too (#654).
- **Custom CSS.** AI credentials and OAuth Bearer AI clients lose
  `edit_css`; CSS they add or change is removed on save. The existing
  `ai_site_connector_allow_ai_unfiltered_html` filter gives it back.
  Where only the must-use site guard runs, any global styles edit by an
  AI client drops the custom CSS there; WordPress keeps the earlier
  version as a revision (#655).
- **List filters.** An invalid `post_type`, `status`, `post_types` or
  `post_ids` entry returns a 400 in the content inventory, link scan,
  recent changes and page-builder check (#659). So does an invalid
  `slug` or `role` in the MCP post, page and user lists (#658), and an
  audit log `tool`, `action` or `status` with no valid slug characters.
  Audit log `actor=0` now returns only events with no signed-in user
  (#656).
- **WP-CLI scripts.** Numeric flags accept digits only, and
  `generate-password` refuses an empty `--scopes`, `--ip-allowlist`,
  `--sites` or `--expires`. `refresh-mcp-preset` exits 1 when some
  passwords were not updated (#657).
- **Audit log.** A pre-flight check turned off by filter is recorded as
  `pre_flight_skipped` (#657).
- **Site guard.** The must-use site guard is now version 10 (#655).

## Security

- The URL guard pinned the host as written, but WordPress converts
  Unicode and percent-encoded names before cURL connects, so cURL did
  its own DNS lookup for another name. Such hosts are now refused with
  `asc_url_invalid` before any lookup, on redirects and webhook
  deliveries too (R58SEC-01, #654).
- WordPress checks `edit_css` separately from `unfiltered_html`, so AI
  clients on an Administrator kept it. The connector and the site guard
  now remove both. An AI client can still remove CSS by leaving it out,
  or move a block's stored CSS to another block of the same type
  (R58SEC-02, #655).

## Changed

- `slug` in `wp_list_posts` and `wp_list_pages` accepts a
  comma-separated list (#658).

## Fixed

- WP-CLI `generate-password` and `rotate-password` refuse an unknown
  `--format` before a password is created or revoked (R58API-01, #657).
- An empty WP-CLI limit flag no longer creates a password without that
  limit (R58API-02, #657).
- The WooCommerce product list accepts `0` as `search` and `sku`. The
  SKU case was checked against WooCommerce source, not a live store
  (R58API-05, #659).
- Refreshing older MCP preset scopes reports only the passwords that
  were really updated (R58QA-01, #657).
- Saving digest settings with the same cadence keeps the next send time
  (R58UX-02, #657).
- A test digest that fails for some recipients names them (R58UX-03,
  #657).

## Upgrade and rollback

Download `ai-site-connector-v0.71.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.71.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.71.0
```

To roll back, use **Rollback to v0.70.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.70.0 ZIP
from the Releases page. Settings and data are kept.
