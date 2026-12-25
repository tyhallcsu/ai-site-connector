# Release notes — v0.39.0

The round 27 release after v0.38.0: AI clients no longer receive
commenters' email addresses, IPs or user agents from core's
`/wp/v2/comments` routes, cannot filter comments by author email, and
their comment searches no longer match on email or IP. MCP list methods
treat a `null` cursor as page one, the Audit tab drops its zero-row CSV
button, and the Credentials usage column keeps small sample rates
visible (#451–#455).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **Commenter data stays private:** for AI credentials and OAuth Bearer
  AI clients, `author_email`, `author_ip` and `author_user_agent` are
  removed from every comment core's comments routes return, including
  `context=edit`, single comments, write responses and embeds (#454).
- **No address probing:** the `author_email` filter is refused with
  `403 ai_site_connector_comment_pii_filter`, and a `search` must also
  match the comment text or author name, as `wp_list_comments` already
  required (#454).
- **Null MCP cursor:** `tools/list`, `resources/list`,
  `resources/templates/list` and `prompts/list` treat
  `"cursor": null` as page one (#451).
- **Audit export:** a filter that matches nothing shows "Nothing to
  export for this filter." instead of a "Download all 0 filtered rows"
  button (#452).
- **Usage sample rates:** the Credentials usage column shows "sampled
  at 0.1%" or "under 0.01%" instead of "0%" (#455).

## Security

- AI clients could read commenters' email addresses, IPs and user
  agents through `GET /wp/v2/comments?context=edit` (the AI Site
  Operator role has `moderate_comments` and the "MCP (all tools)"
  preset allows the route), confirm an address with the `author_email`
  filter, and match email or IP through `search`. All three are now
  closed for AI requests (#454).

## Upgrade notes

No routes or tools are removed. Check these:

- **Comment fields for AI clients.** Integrations that read
  `author_email`, `author_ip` or `author_user_agent` through an AI
  credential get responses without them, and an `author_email` filter
  returns 403. Cookie sessions, WP-CLI and other Application Passwords
  are unchanged (#454).
- **Null cursor.** A `null` cursor on MCP list methods now returns page
  one instead of `-32602`; any other cursor value is still refused
  (#451).

## Fixed

- MCP list methods rejected a `null` cursor (#451).
- The Audit tab offered a CSV download of zero rows (#452).
- The Credentials usage column showed "(sampled at 0%)" (#455).

## Upgrade and rollback

Download `ai-site-connector-v0.39.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.39.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.39.0
```

To roll back, use **Rollback to v0.38.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.38.0 ZIP
from the Releases page. Settings and data are kept. v0.38.0 returns
commenter email addresses, IPs and user agents to AI clients on core
comment routes and rejects a `null` MCP list cursor.
