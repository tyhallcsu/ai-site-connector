# Release notes — v0.21.0

The round 9 release after v0.20.0: expiring, credential-bound batch plan
tokens, idempotent replays that re-check access, webhook alerts that survive
queue overflow, JSON-RPC batches and stricter argument validation for MCP,
a safer `wp_list_comments`, atomic rate-limit counters, a wider opt-in
uninstall wipe, and a timeout on every CI job (#288–#295).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **JSON-RPC batches:** MCP accepts a JSON array of up to 20 messages when
  `MCP-Protocol-Version` is `2025-03-26`, `2024-11-05` or absent. Each
  message gets the same permission checks, validation, audit row and
  rate-limit cost as a single call. `2025-06-18` and newer still refuse
  batches (#292).
- **Stricter MCP validation:** `minItems`, `minLength`, `maxLength`,
  `pattern`, nested object fields and required keys are checked before a
  tool runs, with labels such as `items[0].changes is required` (#292).
- **Comment types:** `wp_list_comments` takes a `type` argument
  (`comment` by default, `pingback`, `trackback` or `all`) and reports
  `total_exact` in its pagination (#295).
- **Wider uninstall wipe:** the opt-in wipe also removes rate-limit
  counters, MCP tools/list fingerprints, the cache purge cooldown and the
  updater health token (#288, #294).

## Security

- Batch update `plan_token`s expire after 1 hour (410 `asc_plan_expired`,
  filter `ai_site_connector_batch_plan_ttl`) and are bound to the
  Application Password and blog that ran the dry run (#289).
- Idempotency keys store only the created object's id, status and type. A
  retry re-reads the object with the caller's current permissions: 403
  `asc_idempotency_replay_forbidden` if access was lost, 404
  `asc_idempotency_replay_missing` if it was deleted (#290).
- When the webhook queue is full, routine rows are dropped before security
  alerts, and a rate-limited `webhook_queue_overflow` audit row reports what
  was dropped (#291).
- Refused or failed MCP calls no longer record the caller-chosen post as the
  audit target, and webhooks attach post details only to `content_*` events
  (#292).
- `wp_list_comments` search matches comment text and author name only, so
  it no longer confirms author emails or IPs. Internal comment types and
  comments the caller could not read through the REST comments endpoint are
  never listed (#295).
- Without a persistent object cache, rate-limit counters are atomic, so
  parallel requests can no longer go over the per-credential limit (#294).

## Upgrade notes

No routes are removed. Check these:

- **Batch plan tokens.** Tokens from a dry run made before upgrading are
  refused with 409 `asc_plan_changed`; run the dry run again. A token used
  from another Application Password or blog gets the same 409 (#289).
- **Idempotent retries.** A retry returns the object as the caller can see
  it now, not a stored copy, and can return 403 or 404. Entries written by
  0.20.0 are replayed the same way. Developers:
  `AI_Site_Connector_Idempotency::run()` gained a required fifth `$replay`
  callable (#290).
- **MCP batches and validation.** Batched messages each cost one unit of
  the `requests` rate-limit bucket. Some malformed arguments that used to
  pass through are now refused by the MCP validator (#292).
- **Audit targets.** `mcp_tool_denied` / `mcp_tool_error` rows no longer
  carry `target_type` / `target_id`; the requested id is in
  `meta.requested_id` (#292).
- **Comments.** `wp_list_comments` lists only regular comments by default;
  pass `type=pingback`, `trackback` or `all` for pings. Totals count
  readable comments only, and `total_exact: false` marks a lower bound
  (#295).
- **New option rows.** Without a persistent object cache, rate-limit
  counters are non-autoloaded `asc_rl_*` option rows, swept 10 minutes
  after their window ends (#294). Webhook overflow counts are kept in the
  non-autoloaded option `ai_site_connector_webhook_overflow` (#291). Both
  are removed by uninstall (the counters by the opt-in wipe).

## Developer

Every job in `ci.yml` and `dependency-drift.yml` has a job-level
`timeout-minutes`, and `tests/ci-timeouts.sh` (run in the `security-grep`
job) fails if a workflow job lacks one (#293).

## Upgrade and rollback

Download `ai-site-connector-v0.21.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.21.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.21.0
```

To roll back, reinstall the v0.20.0 ZIP from the Releases page. Settings
and data are kept. Batch plan tokens issued by v0.21.0 are refused by
v0.20.0 (run the dry run again). Leftover `asc_rl_*` and
`ai_site_connector_webhook_overflow` option rows are ignored by v0.20.0;
the `asc_rl_*` rows stay until an opt-in uninstall wipe. Idempotency
entries written by v0.21.0 hold no stored result, so v0.20.0 treats a
retry with one of those keys as a new request and writes again: let
pending retries finish before rolling back.
