# Release notes — v0.45.0

The round 33 release after v0.44.0: AI clients no longer get the slug,
author link or login-equal name of users who have no published posts,
anywhere the plugin or core hands out user names; WP-CLI `update-media`
needs `upload_files`; an all-invalid audit digest recipient list keeps
the existing recipients; and the Overview and Connection Test show
translated role names (#488–#491).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **Login names behind default display names and slugs:** core's
  default display name is the login name, and its default slug is
  `sanitize_title()` of it. For users other than the caller with no
  published posts, AI credentials and OAuth Bearer AI clients now get no
  slug or author link, and no display name that is the login (no name at
  all without `list_users`), from core's `/wp/v2/users`, XML-RPC
  `wp.getUsers`, `wp.getUser`, `wp.getAuthors`, `wp.getPage(s)`,
  `metaWeblog.getPost` / `getRecentPosts`, `wp_list_users`,
  `wp_list_revisions`, template `author_text` and the audit-log tool's
  `actor_name`. Slug lookups, searches and ordering can no longer
  confirm a hidden slug (#491).
- **WP-CLI `update-media`:** needs a `--user` with `upload_files`, as
  REST `/media/metadata` and MCP `wp_update_media_metadata` do (#488).
- **Audit digest recipients:** a save where every entry is invalid keeps
  the stored list, the warning names who still gets the digest, and the
  field keeps what was typed with an inline error (#489).
- **Role names:** "Authenticated as" and "Signed in as … (roles: …)" show
  translated role names, "Super Admin" or "No role on this site" (#490).

## Security

- AI clients could read another user's login name through core's
  default display name and slug in user, author, revision, template and
  audit-log results, and confirm a guessed login through slug lookups,
  searches and ordering (#491). Known residual: a `list_users` AI client
  can still search on the display name, so a hit can confirm a login
  that is still the display name, though the row shows neither.
- WP-CLI `update-media` let a `--user` without `upload_files` read and
  write media metadata that REST and MCP refuse (#488).

## Upgrade notes

No routes, tools or commands are removed. Check these:

- **User names and slugs for AI clients.** Integrations that read
  `name`, `slug`, `link`, `display_name`, `nicename`, `url`,
  `author_name`, `author_text` or `actor_name` for users with no
  published posts get empty values or no field. Public authors and the
  caller's own user are unchanged. Cookie sessions, WP-CLI and plain
  Application Passwords are unchanged (#491).
- **User lookups for AI clients.** `?slug=` matches public authors only;
  `who=authors` without `list_users` is limited to public authors and
  ordered by ID; `list_users` searches skip the slug and slug ordering
  falls back to display name; XML-RPC `wp.getAuthors` is ordered by ID
  (#491).
- **WP-CLI `update-media` needs `upload_files`.** Without it the command
  exits with 403 `rest_forbidden` (#488).
- **Audit digest.** An all-invalid recipient list no longer falls back
  to the admin email; a blank field still does (#489).

## Fixed

- An all-invalid audit digest recipient list quietly switched the digest
  to the site admin email (#489).
- The Overview and Connection Test showed raw role slugs and an empty
  list for a user with no role on the site (#490).

## Upgrade and rollback

Download `ai-site-connector-v0.45.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.45.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.45.0
```

To roll back, use **Rollback to v0.44.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.44.0 ZIP
from the Releases page. Settings and data are kept. v0.44.0 lets AI
clients read login names through default display names and slugs, and
lets WP-CLI `update-media` run without `upload_files`.
