# Release notes — v0.52.0

The round 40 release after v0.51.0: AI edits of a media item's title
or alt text keep the stored markup in the attachment's unchanged
caption and description (#527).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **Media captions keep their markup:** an AI title-only or
  alt-text-only media update (`wp_update_media_metadata` or core
  `POST /wp/v2/media/<id>`) no longer re-saves the attachment's
  unchanged caption and description through kses, so a human admin's
  iframes and scripts there are kept. The keep-unchanged-fields rule
  from R38SEC-01 now runs on `wp_insert_attachment_data` as well as
  `wp_insert_post_data` (#527).

## Upgrade notes

No routes, tools, commands, settings, filters, permissions or
translatable strings are added or removed. Check this:

- **Media edits by AI credentials.** A caption or description the AI
  client leaves unchanged keeps its stored markup; one it changes is
  still filtered by kses. Human Application Passwords and cookie
  sessions are unchanged (#527).

## Security

- R38SEC-01 kept unchanged stored markup only for posts, so an AI
  media edit stripped a human admin's markup from the attachment's
  caption and description (R40SEC-01, #527).

## Fixed

- An AI title-only or alt-text-only media update stripped iframes and
  scripts from the unchanged caption and description (R40QA-01, #527).

## Upgrade and rollback

Download `ai-site-connector-v0.52.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.52.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.52.0
```

To roll back, use **Rollback to v0.51.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.51.0 ZIP
from the Releases page. Settings and data are kept. v0.51.0 strips
markup from an attachment's unchanged caption and description when an
AI client edits the media item.
