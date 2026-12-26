# Release notes — v0.53.0

The round 41 release after v0.52.0: batch content update items refuse
unknown fields, the Connection Test names the real Application
Passwords blocker, a per-user Application Passwords refusal marks the
Credentials User field, and AI edits of classic posts with many inline
scripts are no longer quadratic (#530, #531, #532, #533).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **Batch items refuse unknown fields:** a `wp_batch_update_content`
  item with a key other than `post_id`, `changes` and
  `expected_modified_gmt` (for example a mistyped `expected_modified`)
  is refused on REST, MCP and WP-CLI instead of being dropped, so the
  concurrency guard can no longer vanish silently (#531).
- **Connection Test names the real blocker:** the "Application
  Passwords available" row names the plugin that is blocking them
  (Wordfence, AIOS), or WordPress core on a plain-HTTP site, instead of
  always blaming Wordfence (#532).
- **Credentials User field marked:** when Generate is refused because
  Application Passwords are off for the chosen user, the User select is
  marked invalid and shows the reason (#530).
- **Classic posts with many scripts:** keeping unchanged inline scripts
  and styles in an AI edit is no longer quadratic (20000 distinct
  scripts: 13.2 s before, 0.06 s after) (#533).

## Upgrade notes

No routes, tools, commands, settings, filters or permissions are added
or removed. Check this:

- **Batch update clients.** An item key other than `post_id`,
  `changes` and `expected_modified_gmt` is now refused with
  `asc_batch_items` (REST, WP-CLI) or `asc_invalid_arguments` (MCP).
  A `null` value still counts as not given. Remove any extra item keys
  your client sends (#531).
- **Translations.** Two Connection Test labels are added and the
  "blocked by Wordfence" label is removed; the `.pot` is regenerated
  (#532).

## Fixed

- A batch item with a mistyped guard key lost its concurrency guard
  without a word (R41API-01, #531).
- The Connection Test blamed Wordfence for every blocker, and a
  security plugin on plain-HTTP sites (R41UX-01, #532).
- A per-user Application Passwords refusal only showed the page flash
  (R41UX-02, #530).
- AI edits of classic posts with many different inline scripts or
  styles slowed down quadratically (R41QA-01, #533).

## Upgrade and rollback

Download `ai-site-connector-v0.53.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.53.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.53.0
```

To roll back, use **Rollback to v0.52.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.52.0 ZIP
from the Releases page. Settings and data are kept. v0.52.0 silently
drops unknown batch item fields and is slow on classic posts with many
different inline scripts.
