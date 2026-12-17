# Release notes — v0.23.0

The round 11 release after v0.22.0: a 32-byte minimum and a Generate
button for webhook secrets, a throttled audit row for authenticated
`/health` polls, admin notices that say why a self-update or digest save
went wrong, audit-log queries that pass Plugin Check, list tools that
report totals and truncation, stricter JSON-RPC id handling, audited MCP
resource-read failures with deduped tool errors, and UTF-8-safe truncation
of ACF and WooCommerce text (#308–#315).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **Generate secret:** the Audit tab's webhook card has a Generate secret
  button that fills the field with a random 64-character secret from Web
  Crypto. The field switches to plain text so you can copy it to the
  receiver before saving (#308).
- **List totals:** `wp_list_block_parts` takes a `page` argument and
  returns `totals`, `truncated` and `next_page`; `wp_list_menus` returns
  `navigation_total` and `navigation_truncated`. A list capped at 100 rows
  no longer looks complete (#312).
- **Accurate post counts:** `wp_list_users` `post_count` counts posts of
  every REST post type, so page-only and custom-post-type authors no
  longer show 0 (#312).
- **Clearer admin notices:** an incomplete self-update shows the reason
  WordPress's upgrader reported and links to the failed-update audit
  entries; an audit digest save names any recipients that are not valid
  email addresses (#310).

## Security

- New webhook secrets must be at least 32 bytes. A shorter secret is
  refused with `asc_webhook_secret_invalid` and the previous secret is
  kept. Existing short secrets keep signing and are flagged on the Audit
  tab (#308).
- Authenticated `/health` polls write the `health_accessed_authenticated`
  audit row at most once per user and Application Password per hour, so
  monitors cannot grow the audit table and webhook queue without bound
  (#309).
- MCP refuses JSON-RPC ids that are null, floats, booleans, arrays or
  objects with `-32600` Invalid Request and never echoes them back (#313).
- Refused and failed MCP `resources/read` calls are audited as
  `mcp_resource_denied` / `mcp_resource_error`, storing only the URI,
  error code, HTTP status, reason and requested id (#313).
- Audit-log list and count queries clear Plugin Check's
  UnescapedDBParameter warnings; every caller value is bound (#311).

## Upgrade notes

No routes are removed. Check these:

- **Webhook secrets.** If your secret is shorter than 32 characters, the
  Audit tab shows a warning. It still works, but generate a new one and
  update the receiver. Saving a new short secret fails and keeps the old
  one (#308).
- **Health audit rows.** Authenticated `/health` polls are recorded at
  most once per actor per hour. To record every poll, return `0` from the
  `ai_site_connector_health_audit_interval` filter (#309).
- **JSON-RPC ids.** MCP clients that send a null, float, boolean, array or
  object `id` now get `-32600` with `id: null`; a null id used to be run as
  a request. Use a string or integer id, or omit it for a notification
  (#313).
- **Audit log.** Identical repeated `mcp_tool_error` /
  `mcp_resource_error` rows inside the denial dedupe window are written
  once; the first is always kept. Set `dedupe_seconds` to `0` through the
  `ai_site_connector_audit_denial_limits` filter to keep every row (#313).
- **Unencodable tool output.** A tool result that cannot be JSON-encoded
  now returns an `isError` result with code
  `ai_site_connector_result_not_encodable` instead of an empty text block
  (#313).
- **List tools.** `wp_list_block_parts` and `wp_list_menus` gain the
  fields above; `wp_list_users` `post_count` can be higher than before
  (#312).
- **Truncated text.** Long ACF values and WooCommerce descriptions are cut
  on a character boundary, so they can be a few bytes shorter than before
  and are always valid UTF-8 (#314).

## Fixed

- The "Update did not complete" notice always showed a generic message;
  it now shows the upgrader's reason (#310).
- Invalid audit digest recipients were dropped without a warning (#310).
- Long multibyte ACF and WooCommerce text could be cut mid-character and
  fail JSON encoding (#314).
- MCP tool output that could not be JSON-encoded came back as an empty
  text block and was audited as a success (#313).

## Upgrade and rollback

Download `ai-site-connector-v0.23.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.23.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.23.0
```

To roll back, reinstall the v0.22.0 ZIP from the Releases page. Settings
and data are kept. v0.22.0 accepts webhook secrets of any length, audits
every authenticated `/health` poll and runs requests with a null JSON-RPC
id. Health throttle counters are `asc_rl_*` option rows that the rate
limiter's sweep removes.
