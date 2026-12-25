# Release notes — v0.48.0

The round 36 release after v0.47.0: the Setup Wizard's Username field
gets core's 60-character limit, and a too-long username refusal is
shown on the field (#506).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **Username length limit in the Setup Wizard:** the Username input
  has `maxlength="60"`, as on core's `user-new.php`, and its help text
  says "Use up to 60 letters, numbers, dots, dashes, underscores or @."
  (#506).
- **Refusal tied to the field:** when `wp_insert_user()` refuses a
  login as too long (`user_login_too_long`), the reloaded wizard marks
  the Username field `aria-invalid="true"` and starts its help with
  "The username is too long. Use 60 characters or fewer." It reuses the
  existing R19UX-04 username error path (#506).

## Upgrade notes

No routes, tools, commands, settings or permissions change. Check
this:

- **Translations.** The Username help strings changed and one string
  is new; update translations from the regenerated `.pot` (#506).

## Fixed

- The Setup Wizard Username field had no length limit, and the
  too-long refusal was not tied to the field (#506).

## Upgrade and rollback

Download `ai-site-connector-v0.48.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.48.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.48.0
```

To roll back, use **Rollback to v0.47.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.47.0 ZIP
from the Releases page. Settings and data are kept. v0.47.0 has no
length limit on the wizard's Username field and does not tie the
too-long refusal to it.
