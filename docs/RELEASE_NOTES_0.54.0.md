# Release notes — v0.54.0

The round 42 release after v0.53.0: the must-use site guard holds OAuth
Bearer AI clients to the AI credential rules, `expected_modified_gmt`
accepts the formats the read tools return, the revision saved for an
AI edit keeps the admin markup it left unchanged, and the release ZIP
is recompressed (#536, #537, #538, #539).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **Site guard covers OAuth Bearer AI clients:** on sites where the
  connector is not running (for example another site of a network),
  an OAuth Bearer AI client on an administrator or super admin loses
  `unfiltered_html` and `unfiltered_upload`, cannot manage plugins
  through `/wp/v2/plugins`, and cannot manage Application Passwords or
  change a login password, email or role, as an AI Application
  Password already could not (#537).
- **No more false 409s on guarded edits:** `expected_modified_gmt`
  accepts the `modified_gmt` that `wp_get_post` and `wp_resolve_url`
  return, so the documented safe content edit flow works on
  `wp_update_content`, `wp_batch_update_content` items and
  `wp_edit_block` (#538).
- **Revisions keep admin markup:** the revision WordPress saves for an
  AI client's edit keeps the admin's scripts and embeds the edit did
  not touch, so the Revisions screen and restoring a revision no longer
  drop them (#536).
- **Smaller ZIP:** the build recompresses every entry with zopfli and
  `readme.txt` keeps only the five newest Upgrade Notice entries. The
  plugin's files are unchanged (#539).

## Upgrade notes

No routes, tools, commands, settings, filters or permissions are added
or removed. Check this:

- **OAuth Bearer AI clients on sites without the connector.** The site
  guard (version 6) resyncs on its own. A Bearer client counts when a
  user is signed in with a Bearer token, no Application Password and no
  cookie session, and an authorization server is configured or the
  `ai_site_connector_is_bearer_ai_request` filter opts it in. Such a
  client now has scripts and event handlers it saves stripped by kses
  and gets 403 on plugin, Application Password and login changes.
  Reads are unchanged (#537).
- **`expected_modified_gmt` clients.** An unparseable value now returns
  400 `asc_invalid_param` instead of 409 `asc_conflict`. Valid values
  in the DB, core REST or RFC 3339 format are compared as UTC (#538).

## Fixed

- `expected_modified_gmt` from `wp_get_post` or `wp_resolve_url` gave a
  false 409 on every guarded edit of an unchanged post (R42API-01,
  #538).
- The revision saved for an AI edit lost the admin's `<iframe>` and
  `<script>` markup that the post row kept (R42QA-01, #536).

## Security

- On sites without the connector, an OAuth Bearer AI client kept
  `unfiltered_html` and could manage plugins, Application Passwords and
  logins through core REST (R42SEC-01, #537).

## Upgrade and rollback

Download `ai-site-connector-v0.54.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.54.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.54.0
```

To roll back, use **Rollback to v0.53.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.53.0 ZIP
from the Releases page. Settings and data are kept. v0.53.0 refuses
`expected_modified_gmt` values in the read tools' formats with a false
409, strips admin markup from AI-edit revisions, and its site guard
does not cover OAuth Bearer AI clients (the guard file rolls back with
it on the next resync).
