# Release notes — v0.31.0

The round 19 release after v0.30.0: WP-CLI `--format=csv` output is
RFC 4180-quoted and formula-neutralised, rotating an expired Application
Password is refused instead of minting an already-expired one, and the
discovery file and `GET /tools` stop advertising MCP when
`AI_SITE_CONNECTOR_MCP_DISABLE` is set. OpenAPI documents the 409, 413
and 422 replies of writes and uploads, mixed-case REST paths get paging,
a failed update check says why, Generate and Setup Wizard refusals stay
on their fields, and WP-CLI list commands gain their MCP tools' paging
options (#393–#397).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **Expired passwords:** Rotate on an expired Application Password
  returns 409 `password_expired` and mints nothing. The Rotate button is
  disabled on Expired rows, with a note pointing to Generate (#393).
- **Generate form errors:** a refused expiry, IP allowlist, sites or
  scopes value marks that field with `aria-invalid` and puts the error
  first in its description (#393).
- **MCP disabled:** with `AI_SITE_CONNECTOR_MCP_DISABLE`, discovery
  reports `mcp.enabled: false` with no MCP URL, and `GET /tools` lists
  every tool as REST-only (#394).
- **OpenAPI:** content writes document 409, media uploads document 409,
  413 and 422 (`SPEC_REVISION` 7) (#394).
- **Mixed-case paths:** `/AI-Site-Connector/v1/...` gets the paging
  aliases, the pagination block and the last-successful-request stamp
  (#394).
- **Update checks:** a failed check names the cause (connection error
  text, GitHub rate limit, a malformed `AI_SITE_CONNECTOR_UPDATE_PIN`)
  and says when automatic checks resume. A rollout hold-back is shown as
  neutral, not as a failure (#395).
- **Setup Wizard:** an invalid username is kept as typed and marked on
  its field; a refused Administrator confirmation is marked on its own
  field (#395).
- **WP-CLI paging:** `list-block-parts --page`, `--limit`/`--offset` on
  `list-comments` and `list-users`, `--limit` on `list-revisions` (#396).
- **Tests:** usage-counter and rotated-name tests are midnight-proof
  (#397).

## Security

- WP-CLI `--format=csv` output was not formula-neutralised, so a title,
  term, redirect or audit value starting with `=`, `+`, `-` or `@` could
  run as a formula in a spreadsheet, and WP-CLI's writer let a
  backslash-quote close a cell early. Every list command now writes CSV
  with the plugin's RFC 4180 writer and the audit-log neutralisation rule
  (#396).

## Upgrade notes

No routes or tools are removed. Check these:

- **WP-CLI CSV.** Every header and cell is double-quoted, and a cell
  starting with `=`, `+`, `-` or `@` (or a tab, CR or LF) gets a leading
  apostrophe. Scripts that parse the old unquoted CSV must accept the
  quotes and the apostrophe. Table, JSON and YAML are unchanged (#396).
- **Rotating expired passwords.** Refused with `password_expired`;
  generate a new password with a future expiry, then revoke the expired
  one (#393).
- **MCP disabled.** Discovery `mcp.http` and `protocol_version` are null and
  `protocol_versions` is empty when `AI_SITE_CONNECTOR_MCP_DISABLE` is
  set; `mcp.enabled` is a new key; `spec_version` stays `"1"` (#394).
- **OpenAPI.** Cached documents are rebuilt (`SPEC_REVISION` 7) (#394).
- **Update notices.** "Try again in ~30 minutes" is gone; a rollout
  hold-back is an info notice, not an error (#395).

## Fixed

- Rotating an expired password minted an already-expired one; Generate
  errors were only a page flash (#393).
- Discovery and `GET /tools` advertised a disabled MCP endpoint;
  mixed-case paths missed paging and the last-request stamp (#394).
- A failed update check gave no reason; Wizard refusals were shown only
  at the top of the page (#395).
- Some WP-CLI list commands lacked their MCP tools' paging options
  (#396).

## Upgrade and rollback

Download `ai-site-connector-v0.31.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.31.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.31.0
```

To roll back, use **Rollback to v0.30.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.30.0 ZIP
from the Releases page. Settings and data are kept. v0.30.0 writes WP-CLI
CSV without quoting or formula neutralisation, lets an expired
Application Password be rotated into an already-expired one, and keeps
advertising MCP in discovery when it is disabled.
