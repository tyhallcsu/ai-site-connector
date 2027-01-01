# Release notes — v0.72.0

The round 59 release after v0.71.0: new passwords are not lost before
they are shown, and failed rollbacks are reported (#666), blank-only
filters get a 400 (#670), WP-CLI CSV exports say when they are cut off
(#665), and flat taxonomies page correctly (#669).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **No lost passwords:** generating or rotating a second Application
  Password while the first one's secret has not been shown yet changes
  nothing and returns to the first (R59UX-01, #666).
- **Honest rollbacks:** a rollback that leaves the plugin inactive opens
  the inactive Plugins list and is logged once, as failed (R59UX-02,
  #666).
- **Complete exports:** `audit-log` and `terms` with `--format=csv` warn
  on stderr when more rows remain, with the offset to continue from
  (R59API-02, #665).

## Upgrade notes

No routes, tools, commands, settings or filters are added or removed.
Check these:

- **Blank-only filters.** A filter that holds only commas or spaces
  returns a 400 in search and replace (`fields`, `post_types`,
  `statuses`) and the export bundle (`sections`). The export bundle also
  refuses `sections=0`. An empty value still means all (#670).
- **WP-CLI scripts.** `audit-log` refuses a `--limit` outside 1-200
  instead of clamping it, and a `--limit` or `--offset` that is empty or
  not a whole number (#665).
- **Top-level terms of flat taxonomies.** Listing tags with `parent=0`
  returns one page (100 terms by default) instead of every term. Follow
  `next_offset` for the rest (#669).
- **Generate and Rotate.** Both are refused while another new password
  has not been shown yet. Copy that one, then repeat the action (#666).
- **Audit log.** A rollback that leaves the plugin inactive writes only
  `update_rollback_failed`, no longer `update_rollback_completed` as
  well (#666).
- **AI settings allowlist filter.** If your
  `ai_site_connector_ai_settings_allowlist` filter returns a single
  string, the must-use site guard now treats it as a one-item list, as
  the main plugin does. The guard file is refreshed; its version stays
  10 (#662).

## Changed

- The OpenAPI document declares the 410, 415, 501 and 502 responses of
  the media, connection pack, search and replace, batch update and
  duplicate scan operations (R59API-04, #669).
- Search and replace loads each round of candidate posts with one query
  (R59QA-03, #670).

## Fixed

- After a rollback that WordPress reported a problem with, but that left
  the plugin active, the Overview tab shows a warning (R59UX-02, #666).
- The audit digest email lists one-time pack download links under
  Credentials and no longer lists restored posts under REST (R59UX-03,
  #667).

## Known limits

- An inactive plugin cannot show its own notice, so after a failed
  reactivation the Plugins list shows no message from it. The audit log
  has the event (#666).
- On a database without named locks (SQLite), two overlapping Generate
  or Rotate requests can still both create a password (#666).

## Upgrade and rollback

Download `ai-site-connector-v0.72.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.72.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.72.0
```

To roll back, use **Rollback to v0.71.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.71.0 ZIP
from the Releases page. Settings and data are kept.
