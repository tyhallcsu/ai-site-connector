# Release notes — v0.35.0

The round 23 release after v0.34.0: on multisite, Application Passwords
that a site admin generates or rotates for the AI operator user are
locked to that site. The `read_content` gate from 0.34.0 now covers
trash and media-metadata dry runs, real runs check `write_content`
first, and the tool access model reports the dry-run requirement.
OpenAPI array parameters are comma-separated, list paging lets `offset`
win, WP-CLI recent-changes CSV warns when cut off, and the Diagnostics
cache purge card follows the switches (#424–#427).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **Multisite site lock:** a password a site admin generates or rotates
  for the AI operator user through the site-admin carve-out is locked to
  the current site; a blank Sites field becomes this site and other
  sites are refused with 400 `invalid_site_allowlist` (#425).
- **Dry-run access model:** new catalog fields `dry_permissions` and
  `dry_run_always`; tools/list, GET /tools, `wp_whoami` and the
  Abilities API stop offering tools whose only remaining calls need
  `read_content`, and the Access preview derives `dry_tools` from the
  catalog (#427).
- **Trash and media dry runs:** trash_content and update_media_metadata
  dry runs need `read_content` (#427).
- **Write-first real runs:** update_content, edit_block and
  trash_content check `write_content` before answering conflict, no-op
  or block-shape checks (#427).
- **OpenAPI arrays:** array query parameters are `style=form,
  explode=false`; `SPEC_REVISION` 8 rebuilds cached specs (#426).
- **List paging:** `wp_list_posts` / `wp_list_pages` let `offset` win
  over `page` (#426).
- **WP-CLI CSV:** `recent-changes --format=csv` prints `has_more` and
  `next_cursor` to stderr when the list is cut off (#426).
- **Cache purge card:** follows the Purge cache switch, read-only mode
  and the kill switch, reports persistent object cache as a note, and
  names the Cloudflare wp-config.php constants (#424).

## Security

- On multisite, a site admin could mint network-wide Application
  Passwords for the AI operator user through the carve-out and keep a
  working credential on other sites the operator later joined (#425).
- trash_content and update_media_metadata dry runs returned current
  content with `read_content` switched off (#427).
- Real runs answered conflict, no-op and block-shape checks from
  current content before checking `write_content` (#427).

## Upgrade notes

No routes or tools are removed. Check these:

- **Multisite site admins.** Generate and Rotate for the AI operator
  user lock the password to the current site. Rotating an older
  password narrows it to this site. Super admins, users with
  `edit_user`, single sites and WP-CLI are unaffected (#425).
- **`read_content` off.** batch_update_content is no longer offered,
  and update_content, edit_block, search_replace_content, trash_content
  and update_media_metadata are not offered when their write permission
  is off too. Trash and media-metadata dry runs are refused (#427).
- **Error order.** A caller without `write_content` gets the permission
  refusal instead of `asc_conflict`, `no_op`, `asc_block_mismatch` or
  `asc_not_block_content` (#427).
- **OpenAPI clients.** Regenerate clients built from an earlier spec;
  array parameters are now sent as `?post_types=post,page` (#426).
- **Cache purge card.** Purge cache is off by default, so a default
  site shows a notice and a disabled button (#424).

## Fixed

- Generated clients lost all but the last repeated array value (#426).
- `{offset:0,page:3}` returned page 3, and a valid `offset` with a large
  `page` got 400 `rest_post_invalid_page_number` (#426).
- WP-CLI recent-changes CSV was cut off silently (#426).
- Admin cache purge on Redis or Memcached sites always flashed a
  warning (#424).
- The cache purge card pointed at Cloudflare plugin options that do not
  exist (#424).

## Upgrade and rollback

Download `ai-site-connector-v0.35.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.35.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.35.0
```

To roll back, use **Rollback to v0.34.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.34.0 ZIP
from the Releases page. Settings and data are kept. v0.34.0 lets
multisite site admins mint network-wide Application Passwords for the
AI operator user and serves trash and media-metadata dry runs without
`read_content`. Passwords locked to one site by v0.35.0 stay locked
after a rollback.
