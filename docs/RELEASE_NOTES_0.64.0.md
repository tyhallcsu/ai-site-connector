# Release notes — v0.64.0

The round 51 release after v0.63.0: restoring a trashed scheduled post
whose date has passed brings it back as a draft instead of failing, and
duplicate media scans run far fewer database queries (#619, #620).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **Expired scheduled posts can be restored:** `wp_trash_content`
  restore brings the post back as a draft, keeps its date and warns
  with the old schedule, instead of returning `asc_schedule_date`.
  Reschedule or publish it with `wp_update_content` (R51QA-01, #620).
- **Faster duplicate scans:** `wp_media_duplicates` and export bundles
  load attachment metadata in batches, about 10,000 fewer queries per
  stat call on a 10k-image library (R51QA-02, #619).

## Upgrade notes

No routes, tools, commands, settings, filters, error codes or
permissions are added or removed. Check this:

- **Restoring expired scheduled posts.** `wp_trash_content` restore,
  dry run included, now returns a draft `status_after` with one warning
  instead of `400 asc_schedule_date`. This replaces the 0.63.0 note
  "change the date first", which no plugin tool allowed (#620).

## Fixed

- Restoring a trashed scheduled post past its date was refused with no
  way to recover it through the plugin (R51QA-01, #620).

## Changed

- Duplicate media scans ran one postmeta query per attachment
  (R51QA-02, #619).

## Upgrade and rollback

Download `ai-site-connector-v0.64.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.64.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.64.0
```

To roll back, use **Rollback to v0.63.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.63.0 ZIP
from the Releases page. Settings and data are kept.
