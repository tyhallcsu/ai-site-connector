# Release notes — v0.46.0

The round 34 release after v0.45.0: AI clients can no longer switch off
AI Site Connector through core's plugins route; the v0.45.0 user name
and slug hiding applies to AI clients only, so WP-CLI listings show
names again; user and revision listings make one author lookup per
user; and the Setup Wizard role list and Site Health snapshot summary
are properly translated (#494–#496).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **The connector protects itself:** AI credentials and OAuth Bearer AI
  clients get 403 `ai_site_connector_plugin_protected` for any
  non-read request to core's `/wp/v2/plugins` that targets AI Site
  Connector (deactivate, update, delete), whether it is named in the
  path, in a `plugin` query or body parameter, or inside a `/batch/v1`
  sub-request. Each refusal is written to the audit log as
  `ai_credential_blocked` (reason `connector_plugin_change`) (#496).
- **Names back for WP-CLI:** `list-users` and `list-revisions` (and
  other non-AI callers of `wp_list_users` / `wp_list_revisions`) show
  user names, slugs and author URLs again; AI clients keep the v0.45.0
  hiding (#496).
- **Fewer queries:** the public-author check runs once per user per
  request instead of up to twice per row (#496).
- **Translated role names:** the Setup Wizard Role list, its role
  refusal messages and the Overview "Authenticated as" role use the
  site language, including AI Site Operator (#495).
- **Site Health:** the Rollback snapshots summary uses correct singular
  and plural wording and leaves out the stuck clause when there are no
  stuck records (#494).

## Security

- An AI client with plugin capabilities could deactivate, update or
  delete AI Site Connector through core's `/wp/v2/plugins`, which turns
  off the kill switch and every other connector control (#496). Known
  residual: the optional `mu-plugin/site-guard.php` has no equivalent
  rule; it only matters once the plugin is already inactive.

## Upgrade notes

No routes, tools or commands are removed. Check these:

- **Plugin changes by AI clients.** Automations that update the
  connector through an AI credential must use another path (the
  built-in updater, an administrator session or WP-CLI). Reads, other
  plugins, cookie sessions and WP-CLI are unchanged (#496).
- **WP-CLI user and revision listings.** `list-users` and
  `list-revisions` output gains back `name`, `slug` and `url` /
  `author_name` for users with no published posts, and `list-users
  --search` matches ID, slug and display name (never login or email)
  (#496).

## Fixed

- WP-CLI and other non-AI callers lost user names, slugs and author
  URLs in v0.45.0 (#496).
- AI user and revision listings ran up to two post-count queries per
  user per row (#496).
- Role names in the Setup Wizard and Overview were English on
  non-English sites (#495).
- The Site Health snapshot summary read "1 are stuck" (#494).

## Upgrade and rollback

Download `ai-site-connector-v0.46.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.46.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.46.0
```

To roll back, use **Rollback to v0.45.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.45.0 ZIP
from the Releases page. Settings and data are kept. v0.45.0 lets AI
clients with plugin capabilities deactivate, update or delete the
connector through core's plugins route, and hides user names and slugs
from WP-CLI listings.
