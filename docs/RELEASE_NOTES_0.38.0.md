# Release notes — v0.38.0

The round 26 release after v0.37.0: `wp_get_post` and `wp_list_posts`
`fields` accept dotted sub-fields such as `content.raw` and refuse
invalid names instead of returning the full object. On multisite, the
Setup Wizard offers site administrators without network user rights
only the AI Site Operator role, and the Generate and live sign-in
pickers list only users the admin may manage. The withdrawn-release
notice names only the controls the Updates card shows (#446–#448).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **Dotted `fields`:** `content.raw`, `title.rendered`, `meta.My_Key`
  (up to three sub-keys) return just that sub-field, nested as core
  does; media `caption.raw` works too, and `compact` flattens
  `title.rendered` to a string (#448).
- **Strict `fields`:** an invalid name fails with
  `asc_invalid_arguments` and is named in the error, so a mistyped
  list can no longer return the whole object (#448).
- **Multisite wizard:** site administrators without
  `manage_network_users` are offered only AI Site Operator, and a
  forged role is refused with `forbidden_role_multisite` before any
  write (#446).
- **Manageable users only:** the Generate and live sign-in pickers
  skip users the admin may not manage, and the live check says why it
  refused a user (#447).
- **Withdrawn-release advice:** points at Update now, the backup list,
  the disable constant, `update_plugins` or `docs/RECOVERY.md`, only
  as the card shows them (#447).

## Security

No security fixes in this release.

## Upgrade notes

No routes or tools are removed. Check these:

- **Invalid `fields` names are refused.** They used to be ignored; they
  now return `asc_invalid_arguments` (#448).
- **Empty projections.** `wp_get_post` returns `{}` instead of
  `{"items":[]}`, and a `wp_list_posts` item with no matching fields is
  `{}` instead of `[]` (#448).
- **Multisite site admins.** Wizard AI users can only get the AI Site
  Operator role; WP-CLI and network admins are unaffected (#446). The
  user pickers list only manageable users (#447).

## Fixed

- The multisite wizard created AI users the Credentials tab could not
  manage (#446).
- The live sign-in check said "Choose a user" when it refused the
  chosen user (#447).
- The withdrawn-release notice pointed "below" at controls that were
  not shown (#447).
- `fields` silently dropped dotted and invalid names (#448).

## Upgrade and rollback

Download `ai-site-connector-v0.38.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.38.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.38.0
```

To roll back, use **Rollback to v0.37.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.37.0 ZIP
from the Releases page. Settings and data are kept. v0.37.0 ignores
invalid `fields` names (returning the full object when none are valid)
and lets multisite site admins create wizard AI users the Credentials
tab cannot manage.
