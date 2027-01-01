# Release notes — v0.73.0

The round 60 release after v0.72.0: working updates are kept and failed
automatic rollbacks are reported (#677), a rate-limit gap is closed and
malformed taxonomy filters get a 400 (#676), MCP searches find non-ASCII
titles in any case (#678), and the OpenAPI document is valid for every
array and names Bearer where it applies (#675).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **Working updates stay:** Update now no longer rolls back because
  something printed output during activation. You get a warning, and the
  health check decides (R60QA-02, #677).
- **Honest automatic rollbacks:** one that leaves the plugin inactive is
  logged as failed, with the reason, and opens the inactive Plugins list
  (R60QA-01, #677).
- **Rate limits:** a REST route sent with a trailing line break counts
  against the expensive-route and batch limits like the route itself
  (R60SEC-01, #676).
- **Non-ASCII search:** MCP title completion and `wp_list_block_parts`
  find titles such as "Über uns" whatever the case typed (R60API-02,
  #678).

## Upgrade notes

No routes, tools, commands, settings or filters are added or removed.
Check these:

- **Taxonomy lists.** A `post_type` that is not one valid post type key
  returns a 400 in REST and MCP and an error in WP-CLI, including lists
  such as `post,page`. An omitted or empty value still lists every
  visible taxonomy (#676).
- **Synced pattern search.** `wp_list_block_parts` matches synced
  patterns by title or slug, no longer by their content, and a term
  starting with `-` is matched literally (#678).
- **MCP title completion.** On WordPress 6.2 and later, several words
  match in any order (#678).
- **Audit log.** Pre-flight rows hold only the status and code, in
  English (#674). An automatic rollback that leaves the plugin inactive
  writes `update_rollback_failed` instead of `update_auto_rollback`
  (#677).
- **OpenAPI clients.** With an OAuth authorization server configured,
  the document lists Bearer as an alternative to Basic (#675).
- **Expiring passwords.** Rotating keeps the same expiry. Generate a new
  password with a later expiry, switch the AI client to it, then revoke
  the old one. The reminder email now says so (#673).

## Fixed

- Pre-flight audit log messages are always in English; the on-screen
  notice keeps its translated hint (R60UX-02, #674).
- Double-clicking Create AI user no longer shows "already exists" in
  place of the success step (R60UX-03, #674).
- The OpenAPI document declares `items` on every array schema
  (R60API-01, #675).
- Long block markup echoed by a block edit is no longer cut in the
  middle of a non-ASCII character (R60API-06, #673).

## Known limits

- The update to v0.73.0 itself is run by the version already installed.
  The Update now changes in #677 apply from the next update.
- An inactive plugin cannot show its own notice, so after a failed
  automatic rollback the reason is in the audit log, not on the Plugins
  list (#677).
- The Create AI user guard needs JavaScript. Without it, a double submit
  can still show "already exists" (#674).

## Upgrade and rollback

Download `ai-site-connector-v0.73.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.73.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.73.0
```

To roll back, use **Rollback to v0.72.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.72.0 ZIP
from the Releases page. Settings and data are kept.
