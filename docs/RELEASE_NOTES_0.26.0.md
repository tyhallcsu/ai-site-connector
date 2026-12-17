# Release notes — v0.26.0

The round 14 release after v0.25.0: AI and restricted Application
Passwords can no longer manage Application Passwords through core routes,
bounded usage counters, version details on `/health` only for users who
can edit posts, JSON-RPC errors for every thrown MCP error, attachment
listing without a status, WP-CLI `broken-links` paging, an API Explorer
that refuses invalid JSON bodies and explains expired sessions, English
audit rows, site-local times, keyboard-reachable code blocks and a faster
`completion/complete` (#338–#345).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **MCP errors you can act on:** an exception in any method comes back as
  `-32603` with an `error_id` and an `mcp_*_failed` audit row; valid JSON
  that is not a message is `-32600`, and `-32700` means invalid JSON only.
  A batch fails only the element that threw (#340).
- **Attachments in `wp_list_posts`:** `post_type` `attachment` or `media`
  without a status now lists media (default `inherit`) instead of failing
  with HTTP 400 (#340).
- **OpenAPI `/mcp`:** documents batches, every method and the 403
  `asc_mcp_origin_forbidden` refusal (#340).
- **WP-CLI paging:** `wp ai-connector broken-links --offset=<n>` or
  `--after_id=<id>` resumes a large scan; the table summary prints the
  next cursor (#339).
- **API Explorer:** Try it refuses a body that is not a JSON object before
  it is sent, and says when your session expired or the server returned
  an error page (#341).
- **Readable admin text:** audit rows are stored in English, times show in
  the site timezone with its name, and counts use real plurals (#342).
- **Accessibility:** scrollable code blocks can be focused and scrolled by
  keyboard, and Try it, Rotate and Revoke buttons name their route or
  credential (#343).
- **Faster completion:** `completion/complete` loads up to 300 candidate
  posts in one query instead of one per candidate (#345).

## Security

- AI credentials and Application Passwords with an expiry, scopes or an
  IP/site allowlist can no longer create, change or delete Application
  Passwords through core's `/wp/v2/users/<id>/application-passwords`
  routes, so a restricted password cannot mint an unrestricted
  replacement. Refusals are HTTP 403 and audited as
  `application_password_management_refused`; the
  `ai_site_connector_block_app_password_management` filter can refuse every
  Application Password there (#344).
- Per-credential usage counters key on the matched route pattern and keep
  at most 50 routes per day, so a caller cannot grow its user meta without
  limit (#344).
- `/health` returns WordPress and PHP versions, theme, plugin count and
  multisite only to users who can `edit_posts` (#344).
- Exception details from failed MCP calls stay in the local audit meta and
  never reach the client (#340).

## Upgrade notes

No routes or tools are removed. Check these:

- **Application Password management.** Agents that created or revoked
  Application Passwords through `/wp/v2/users/<id>/application-passwords`
  with an AI or restricted credential now get HTTP 403
  `rest_forbidden_app_password_auth`; reads still work (#344).
- **Usage counters.** New usage is counted per route pattern, with extra
  routes under `(other)`; existing counters are not rewritten (#344).
- **`/health`.** Signed-in users without `edit_posts` no longer see version,
  theme, plugin or multisite fields (#344).
- **MCP.** Clients that matched `-32700` for non-object JSON now get
  `-32600`; thrown errors are `-32603` with an `error_id`; unencodable
  resources are `-32603` instead of an empty result (#340).
- **WP-CLI.** The `broken-links` table summary ends with
  `next_offset=… next_after_id=…`; JSON and CSV are unchanged (#339).
- **API Explorer.** An invalid Try it body gets HTTP 400
  `asc_explorer_invalid_body` and nothing runs (#341).
- **Audit rows.** Rows that were stored in the admin's locale are stored
  in English from now on; older rows keep their text (#342).

## Fixed

- `wp_list_posts` for attachments without a status failed with HTTP 400
  (#340).
- Errors in `resources/read`, `prompts/get` and `completion/complete`
  escaped the JSON-RPC envelope; unencodable resources were recorded as
  successful empty reads (#340).
- `wp ai-connector broken-links` returned only the first page without
  `--all` (#339).
- A Try it body that was not valid JSON was dropped and the write ran
  without it (#341).
- Get Started, the access preview and the expiry reminder email showed raw
  UTC or ISO 8601 times (#342).
- Scrollable code blocks could not be reached by keyboard (#343).

## Upgrade and rollback

Download `ai-site-connector-v0.26.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.26.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.26.0
```

To roll back, use **Rollback to v0.25.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.25.0 ZIP
from the Releases page. Settings and data are kept. v0.25.0 lets AI and
restricted Application Passwords manage Application Passwords through
core routes, counts usage by raw path, shows `/health` version details to
every signed-in user, answers non-object JSON with `-32700`, and drops an
invalid Try it body. Audit rows and usage counters written by v0.26.0
stay as stored.
