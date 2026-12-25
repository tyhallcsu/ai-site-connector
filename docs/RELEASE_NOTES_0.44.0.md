# Release notes — v0.44.0

The round 32 release after v0.43.0: AI clients can no longer read other
users' logins or Gravatar hashes through core's block renderer or avatar
URLs; WP-CLI read and diagnostic commands now apply the same tool
permissions as REST and MCP and accept the REST arguments; and Generate
secret clears the stale invalid flag on the webhook secret (#483–#485).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **Block renderer and avatars:** for AI credentials and OAuth Bearer AI
  clients without `list_users`, `/wp/v2/block-renderer` refuses
  `core/avatar` and `core/post-author` for another user (403
  `ai_site_connector_user_pii_block`). Every avatar an AI client is
  shown, except its own, is Gravatar's default image with no email hash
  (#484).
- **WP-CLI tool gates:** `content-inventory`, `media-audit`,
  `media-duplicates`, `broken-links`, `taxonomies`, `terms`,
  `resolve-url`, `list-snapshots`, `audit-log`, `redirects`,
  `page-builder`, `routes`, `mcp-self-test` and `export` honour the
  Permissions tab, the kill switch and the
  `ai_site_connector_can_execute_tool` filter, and log `tool_denied`
  (#485).
- **WP-CLI arguments:** `broken-links --max_links`, `media-audit
  --max_dimension --max_bytes`, `media-duplicates --max_file_bytes` and
  `content-inventory --include_terms --include_seo` match REST and MCP
  (#485).
- **Generate secret:** clears `aria-invalid` and the stale "not saved"
  description on the webhook secret field (#483).

## Security

- AI clients without `list_users` could read another user's login and
  Gravatar email hash by rendering `core/avatar` or `core/post-author`
  through the block renderer (#484).
- WP-CLI read and diagnostic commands ignored the Permissions toggles
  and kill switch, and the diagnostics commands did not need an
  administrator (#485).

## Upgrade notes

No routes, tools or commands are removed. Check these:

- **WP-CLI diagnostics need an administrator.** `routes`,
  `page-builder`, `redirects`, `audit-log` and `mcp-self-test` without
  `--user=<admin>` now fail with "Run this as an administrator". Add
  `--user=admin` (or another administrator) to scripts (#485).
- **WP-CLI respects tool toggles.** A command whose tool is off on the
  Permissions tab, or any gated command while the kill switch is on, is
  refused. `media-audit` and `media-duplicates` also need
  `upload_files` (#485).
- **Block renderer for AI clients.** Another user's `core/avatar` or
  `core/post-author` is refused with 403; avatars of other users come
  back as the default image. Cookie sessions, WP-CLI and plain
  Application Passwords are unchanged (#484).

## Fixed

- `resolve-url --format=json` printed nothing under `--quiet` (#485).
- Generate secret left the webhook secret marked invalid for screen
  readers after a refused save (#483).

## Upgrade and rollback

Download `ai-site-connector-v0.44.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.44.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.44.0
```

To roll back, use **Rollback to v0.43.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.43.0 ZIP
from the Releases page. Settings and data are kept. v0.43.0 lets AI
clients read other users' logins and Gravatar hashes through the block
renderer, and runs WP-CLI read commands regardless of tool toggles.
