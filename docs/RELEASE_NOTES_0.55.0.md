# Release notes — v0.55.0

The round 43 release after v0.54.0: batch content update items refuse a
wrong-typed `expected_modified_gmt` guard or a `post_id` that is not a
whole number, and the audit log's Tool filter lists every tool and keeps
the applied filter (#542, #543).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **Batch items cannot run unguarded by mistake:** over REST and
  WP-CLI, a batch content update item whose `expected_modified_gmt` is
  `false`, a number, a list or an object is refused with 400. It used
  to be treated as no guard, so the dry run and apply skipped the
  concurrency check. A `post_id` such as `'12.9'` or `'1e3'` is refused
  instead of editing post 12 or 1000 (#543).
- **Audit Tool filter is complete:** the dropdown lists every recorded
  tool instead of the first 50, so `wp_update_post`, `wp_upload_media`,
  `wp_whoami` and other late-alphabet tools can be picked again. A
  filter from a bookmark or shared link stays selected (#542).

## Upgrade notes

No routes, tools, commands, settings, filters or permissions are added
or removed. Check this:

- **Batch content update clients.** Send `expected_modified_gmt` as a
  string (or `null` / omit it for no guard) and `post_id` as an integer
  or digit-only string. Other values now get 400. Over REST,
  `/content/batch-update` now type-checks item fields, so some of these
  400s come from WordPress (`rest_invalid_param`) rather than
  `asc_batch_items` (#543).

## Fixed

- A non-string `expected_modified_gmt` on a batch item was dropped, so
  the item ran without a concurrency check; a fractional or exponent
  `post_id` targeted the wrong post (R43QA-01, #543).
- The audit log Tool filter listed only 50 tools and showed an applied
  filter that was not recorded as "(any)" (R43UX-01, #542).

## Upgrade and rollback

Download `ai-site-connector-v0.55.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.55.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.55.0
```

To roll back, use **Rollback to v0.54.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.54.0 ZIP
from the Releases page. Settings and data are kept. v0.54.0 runs batch
items with a wrong-typed guard unguarded, lets `'12.9'` or `'1e3'`
target post 12 or 1000, and lists only 50 tools in the audit Tool
filter.
