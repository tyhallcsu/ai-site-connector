# Release notes — v0.40.0

The round 28 release after v0.39.0: XML-RPC `wp.getComment` and
`wp.getComments` no longer give AI clients the commenter's email
address or IP, MCP catalog tools accept a JSON integer for a string
argument such as a block path, and on multisite the Rotate and Sites
controls say when a password will work on this site only (#458–#462).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **Commenter data on XML-RPC:** for AI credentials and OAuth Bearer AI
  clients, `author_email` and `author_ip` are removed from
  `wp.getComment` and `wp.getComments` results, matching the 0.39.0
  rules for `/wp/v2/comments` (#461).
- **Numeric block paths:** `wp_edit_block {post_id: 5, path: 2}` now
  reaches `/content/block-edit` as `path: "2"` instead of failing with
  "path is not of type string." (#460).
- **No silent float rewrite:** a JSON float for a string argument
  (`path: 2.0`, `path: 1.10`, `title: 1.5`) is refused with
  `asc_invalid_arguments` instead of being turned into a different
  string (#460).
- **Multisite Rotate:** the Rotate confirmation and success notice say
  when the new password will work on this site only (blog ID N), and
  the Credentials Sites field explains the lock to site admins (#459).
- **Format tabs:** the selected connection-format tab shows a blue top
  bar, and a Highlight border in forced-colors mode (#458).

## Security

- XML-RPC `wp.getComment` and `wp.getComments` gave AI credentials the
  commenter's email address and IP, bypassing the 0.39.0 fix for
  `/wp/v2/comments`. They are now removed for AI requests (#461).

## Upgrade notes

No routes or tools are removed. Check these:

- **XML-RPC comment fields for AI clients.** Integrations that read
  `author_email` or `author_ip` through an AI credential over XML-RPC
  get results without them. Cookie sessions, WP-CLI and other
  Application Passwords are unchanged (#461).
- **Floats for string arguments.** MCP clients that sent a JSON float
  for a string argument must send it as a quoted string; integers keep
  working (#460).

## Fixed

- Catalog REST routes refused integers the MCP validator had accepted
  for string arguments (#460).
- Rotating a multisite operator password promised the same limits while
  the new password was locked to this site (#459).
- The selected connection-format tab relied on a faint background
  change alone (#458).

## Upgrade and rollback

Download `ai-site-connector-v0.40.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.40.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.40.0
```

To roll back, use **Rollback to v0.39.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.39.0 ZIP
from the Releases page. Settings and data are kept. v0.39.0 returns
commenter email addresses and IPs to AI clients over XML-RPC, rejects
integer block paths on catalog routes and accepts floats for string
arguments.
