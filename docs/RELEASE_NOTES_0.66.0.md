# Release notes — v0.66.0

The round 53 release after v0.65.0: very old "MCP (all tools)" preset
passwords on WordPress 6.5+ sites are now offered the preset refresh,
out-of-range pages are refused with a 400, and the stale-preset notice
says only what the refresh changes (#626).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **Old preset passwords found:** passwords saved with the
  0.17.0-or-earlier preset on sites with `wp_font_face` are listed as
  "saved before 0.17.1" and can be refreshed (R53UX-01, #626).
- **Page limits:** a `page` where `page * limit` would overflow gets a
  400 `rest_invalid_param` on REST listing routes, the MCP catalog
  tools, `wp_list_posts`, `wp_list_pages` and `wp_list_users`
  (R53API-01, #626).
- **Clearer notice:** the stale-preset notice names missing routes or
  write access only when the refresh changes them (R53UX-02, #626).

## Upgrade notes

No routes, tools, commands, settings, filters, error codes or
permissions are added or removed. Check this:

- **Out-of-range pages.** Clients that send a huge `page` get a 400
  `rest_invalid_param` instead of a wrong page or a SQL error. The
  largest page is declared as the schema `maximum` (#626).
- **Stale preset passwords.** On WordPress 6.5 or later, passwords
  saved with the 0.17.0-or-earlier preset appear on the Credentials tab
  and in `wp ai-connector refresh-mcp-preset`. A refresh drops the font
  write scopes 0.17.1 withdrew (#626).
- **Nested post types.** `wp_list_posts` / `wp_get_post` with a post
  type whose REST route is nested, such as `wp_font_face`, return 400
  `asc_unsupported_post_type` instead of 404 `rest_no_route` (#626).

## Fixed

- Pre-0.17.1 preset passwords were never flagged on sites with
  `wp_font_face` (R53UX-01, #626).
- Page offsets could overflow (R53API-01, #626).
- Core proxies dispatched `wp_font_face`'s regex rest_base as a literal
  path (R53QA-02, #626).
- The stale-preset check rebuilt the tool catalog about five times per
  password; it now builds it once per request (R53QA-01, #626).

## Upgrade and rollback

Download `ai-site-connector-v0.66.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.66.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.66.0
```

To roll back, use **Rollback to v0.65.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.65.0 ZIP
from the Releases page. Settings and data are kept.
