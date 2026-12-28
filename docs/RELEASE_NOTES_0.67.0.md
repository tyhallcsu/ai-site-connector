# Release notes — v0.67.0

The round 54 release after v0.66.0: every tool now gives the same
answer for a post type whose REST route is nested under another object,
such as `wp_font_face` (#629).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **One route rule:** `wp_get_blocks`, `wp_list_revisions`, the block
  outline, `wp_resolve_url` and the access preview build a post type's
  REST route with the same rule as `wp_get_post` (R54QA-01, #629).

## Upgrade notes

No routes, tools, commands, settings, filters, error codes or
permissions are added or removed. Check this:

- **Nested post types.** `wp_get_blocks`, `wp_list_revisions` and the
  block outline with a post whose type has a nested REST route return
  400 `asc_unsupported_post_type` before any scope check, like
  `wp_get_post`. A broad `font-families/*` scope no longer gets them in
  (#629).
- **URL resolver.** `wp_resolve_url` returns an empty `rest_route` for
  such a post instead of a regex path that 404s (#629).

## Fixed

- The block, revision, resolver and access preview route builders
  returned `wp_font_face`'s raw regex rest_base. They now share the
  MCP server's rule and still take the slug literally, so a custom post
  type named `media` keeps its own route (R54QA-01, #629).

## Upgrade and rollback

Download `ai-site-connector-v0.67.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.67.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.67.0
```

To roll back, use **Rollback to v0.66.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.66.0 ZIP
from the Releases page. Settings and data are kept.
