# Release notes — v0.36.0

The round 24 release after v0.35.0: creating an AI user in the Setup
Wizard needs `promote_users` and an assignable role. rollback_content
joins the dry-run access model, so dry runs need `read_content` and real
runs check `write_content` first. A multisite site lock that fails to
save revokes the new Application Password. MCP instructions follow the
`read_content` switch, `wp://post/{id}` refuses a trailing newline, the
remaining WP-CLI CSV exports warn when cut off, and the stale MCP preset
refresh is confirmed per password (#430–#434).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **Wizard role gate:** Create AI user needs `promote_users` and a role
  from `get_editable_roles()`; the role list offers only those roles
  (#431).
- **Rollback access model:** rollback_content declares `read_content`
  as a dry-run permission and checks `read_content` or `write_content`
  before loading the snapshot; tools/list, GET /tools, Abilities and the
  Access preview report it (#433).
- **Site lock fails closed:** Generate and Rotate revoke a new password
  whose site lock did not save and return 500 `site_lock_failed` (#434).
- **MCP:** `initialize` instructions promise dry runs only when
  `read_content` is on; `wp://post/5\n` is resource-not-found (#433).
- **WP-CLI CSV:** redirects, media-audit, content-inventory and
  broken-links warn on stderr with `next_offset` / `next_after_id` when
  a page is cut off (#430).
- **MCP preset refresh:** the Credentials notice lists each stale
  password and every route it gains or loses, and asks for confirmation
  with or without JavaScript (#434).
- **Admin UX and a11y:** the live sign-in check keeps the user and
  search; the Updates status names its button only when shown; per-user
  password tables and disabled buttons are labelled for screen readers;
  the removal help shows `wp user delete` as code (#432, #434).

## Security

- A role with `manage_options` and `create_users` but without
  `promote_users`, or with Administrator filtered out of
  `editable_roles`, could create an Administrator through the Setup
  Wizard (#431).
- rollback_content dry runs revealed changed fields and old values to
  callers without `read_content`, and real runs answered conflict and
  validation checks before checking `write_content` (#433).
- A failed multisite site lock save returned a network-wide Application
  Password (#434).

## Upgrade notes

No routes or tools are removed. Check these:

- **Setup Wizard users.** Admins without `promote_users`, or without the
  role in `get_editable_roles()`, can no longer create the AI user with
  that role. WP-CLI is unaffected (#431).
- **`read_content` / `write_content` off.** rollback_content dry runs
  are refused without `read_content`; with both off the tool is not
  offered. Real runs without `write_content` get the permission refusal
  instead of `conflict` or `no_op` (#433).
- **Multisite site lock.** A lock that does not save now ends in
  `site_lock_failed` (500) and a revoked password, not a working one
  (#434).
- **Scripted preset refresh.** Posting Update stale MCP preset
  passwords needs `ai_site_connector_confirmed=1` (#434).
- **WP-CLI CSV.** Four more commands print a cut-off warning on stderr;
  stdout is unchanged (#430).

## Fixed

- WP-CLI redirects, media-audit, content-inventory and broken-links CSV
  exports were cut off silently (#430).
- MCP instructions promised dry runs that `read_content` off refuses
  (#433).
- The live sign-in check lost the tested user and search (#432).
- The Updates status named a button some users cannot see (#432).
- The plugin removal help showed stray Markdown backticks (#432).

## Upgrade and rollback

Download `ai-site-connector-v0.36.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.36.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.36.0
```

To roll back, use **Rollback to v0.35.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.35.0 ZIP
from the Releases page. Settings and data are kept. v0.35.0 lets an
admin without `promote_users` create an Administrator AI user, serves
rollback_content dry runs without `read_content`, and returns a
network-wide password when a multisite site lock fails to save.
