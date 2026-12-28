# Release notes — v0.68.0

The round 55 release after v0.67.0: the last listing routes refuse a
page number that would overflow (#632), and an empty audit retention
window is refused instead of saved as 1 day (#633).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **Page caps everywhere:** the legacy `GET /posts` and `/pages` routes
  and the WooCommerce product list now cap `page` like the other
  listings capped in 0.66.0 (R55QA-01, R55API-01, #632).
- **Safer retention form:** clearing or mistyping the audit Retention
  window no longer shrinks retention to 1 day (R55UX-01, #633).

## Upgrade notes

No routes, tools, commands, settings, filters, error codes or
permissions are added or removed. Check this:

- **Legacy lists.** `GET /posts` and `/pages` return 400
  `rest_invalid_param` for a page whose offset would overflow, and
  their `page` arg declares a schema `maximum`. Before, such a page
  returned earlier rows or a database error (#632).
- **WooCommerce products.** The product list declares a `page`
  maximum and returns 400 `rest_invalid_param` for a page or `offset`
  past the limit for the chosen `limit`, before any product query
  runs (#632).
- **Audit retention.** The Retention window field is required. An
  empty, non-numeric, decimal or sub-1 value is refused with an error
  naming the window still in force; nothing is saved. Values above
  3650 still clamp to 3650 (#633).

## Fixed

- The legacy list and WooCommerce product handlers computed
  `(page - 1) * per_page` without a cap, so a 20-digit page wrapped
  into earlier rows or a broken `LIMIT`. They now reuse
  `AI_Site_Connector_Paging::max_page()` from R53API-01 (R55QA-01,
  R55API-01, #632).
- Saving the audit retention form with an empty field clamped the
  window to 1 day, letting the daily prune drop most of the audit
  trail. Invalid values are now refused (R55UX-01, #633).

## Upgrade and rollback

Download `ai-site-connector-v0.68.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.68.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.68.0
```

To roll back, use **Rollback to v0.67.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.67.0 ZIP
from the Releases page. Settings and data are kept.
