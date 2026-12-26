# Release notes — v0.49.0

The round 37 release after v0.48.0: the Setup Wizard's Email and
Display name fields get length limits with on-field refusals, the
Permissions tab shows translated category names, two admin notices
stop skipping heading levels, and `wp_list_users` paging is stable
for users who share a display name (#509, #510, #511, #512).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **Email and Display name limits in the Setup Wizard:** the Email
  input has `maxlength="100"` and the Display name input
  `maxlength="250"`, the `users` table column sizes. A longer value is
  refused before the user is created, and the refusal is shown on the
  field with `aria-invalid="true"` and inline text, not only in a
  page-top notice (#511).
- **Translated permission categories:** the Permissions tab Category
  column shows Read, Write, Admin or Destructive in the site language
  instead of the raw slug; Destructive is a warning badge (#512).
- **Heading order in notices:** the connection pack and cache purge
  report notices use `<h2>` titles and `<h3>` format headings, so
  screen-reader heading navigation no longer jumps from h1 to h3 or h4
  (#510).
- **Stable user paging:** `wp_list_users` and WP-CLI `list-users`
  break `display_name` ties by user ID, so offset pages never repeat or
  skip users who share a name (#509).

## Upgrade notes

No routes, tools, commands, settings or permissions change. Check
these:

- **User order.** Users who share a display name are now listed in ID
  order by `wp_list_users` and `list-users` (#509).
- **Permissions tab markup.** The Category cell holds the translated
  name; the slug is in its `data-asc-category` attribute (#512).
- **Notice markup.** Custom CSS for `.asc-pack h4` should target
  `.asc-pack h3`; the pack and cache report titles are `<h2>` (#510).
- **Translations.** Three wizard strings and four category names are
  new; update translations from the regenerated `.pot` (#511, #512).

## Fixed

- `wp_list_users` offset pages could repeat or skip users who share a
  display name (#509).
- Too-long Setup Wizard emails and display names failed in the database
  insert and were reported only at the top of the page (#511).
- Connection pack and cache report notices skipped heading levels
  (#510).
- The Permissions tab Category column showed untranslated slugs (#512).

## Upgrade and rollback

Download `ai-site-connector-v0.49.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.49.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.49.0
```

To roll back, use **Rollback to v0.48.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.48.0 ZIP
from the Releases page. Settings and data are kept. v0.48.0 has no
length limit on the wizard's Email and Display name fields, shows raw
category slugs on the Permissions tab, and may repeat or skip users who
share a display name across `wp_list_users` pages.
