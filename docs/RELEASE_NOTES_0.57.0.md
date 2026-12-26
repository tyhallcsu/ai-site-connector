# Release notes — v0.57.0

The round 45 release after v0.56.0: two MCP tools refuse negative or
zero term ids, and WP-CLI `media-sideload --post-id` takes digits only
(#553, #554).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **No more wrong-term posts:** `wp_create_post` and `wp_list_posts`
  accepted `categories: [-5]` and quietly used term 5. A negative or
  zero category or tag id now fails with `asc_invalid_arguments`
  (#553).
- **No more wrong-post sideloads:** `wp ai-connector media-sideload
  --post-id=1e3` attached the upload to post 1000 and, with
  `--set-featured-image`, replaced that post's featured image. Values
  that are not digits now stop with an error before anything is
  downloaded (#554).

## Upgrade notes

No routes, tools, commands, settings, filters or permissions are added
or removed. Check this:

- **AI clients that send term ids.** `categories` and `tags` items for
  `wp_create_post` and `wp_list_posts` must be 1 or more; `-5`, `"-5"`,
  `0` or `"0"` returns `asc_invalid_arguments` (#553).
- **WP-CLI scripts.** `media-sideload --post-id` takes digits (or a
  non-negative int from `wp-cli.yml`); `0` or empty still leaves the
  upload unattached. `1e3`, `12abc`, `12.9`, `-5` or a bare flag now
  stops with `--post-id must be a post ID (0 or empty leaves the upload
  unattached).` (#554).

## Fixed

- MCP term id arrays had no minimum and `absint()` turned `-5` into
  term 5 (R45API-01, #553).
- WP-CLI `media-sideload` cast `--post-id` with `(int)` (R45QA-01,
  #554).

## Upgrade and rollback

Download `ai-site-connector-v0.57.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.57.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.57.0
```

To roll back, use **Rollback to v0.56.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.56.0 ZIP
from the Releases page. Settings and data are kept. v0.56.0 lets
`wp_create_post` and `wp_list_posts` turn a negative term id into a
different term, and lets `media-sideload --post-id=1e3` attach the
upload to post 1000.
