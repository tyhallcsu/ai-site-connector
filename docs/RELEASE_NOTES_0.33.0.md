# Release notes — v0.33.0

The round 21 release after v0.32.0: AI clients signed in with an OAuth
Bearer token now get the same kill switch, read-only mode, rate limits
and credential-minting guards on WordPress core routes as Application
Password clients, and the diagnostics sign-in probe no longer follows
redirects while sending a password. Recent changes can be paged, MCP
list methods reject an unknown cursor, `GET /tools` hides the last AI
request time from non-admins, Rotate confirms without JavaScript, and a
webhook save that both sets and removes the secret is refused
(#410–#415).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **OAuth Bearer guards:** on a site that advertises `oauth2_bearer`,
  a Bearer-token AI client is held to the kill switch, read-only mode
  and rate limits on `/wp/v2/*` and `/batch/v1`, and cannot create,
  change or delete Application Passwords or set a login password,
  email or roles. Sites with an OAuth or JWT plugin not configured here
  can opt in with `ai_site_connector_is_bearer_ai_request` (#412).
- **Sign-in probe:** the connection-pack pre-flight, Connection Test and
  `wp ai-connector self-test` never follow a redirect with the password;
  a 3xx is a fail that names the redirect host (#413).
- **Recent changes paging:** `/export/recent-changes`, MCP
  `wp_recent_changes` and `wp ai-connector recent-changes --cursor`
  return `has_more` and `next_cursor`, ordered newest first by modified
  time and then ID (#414).
- **MCP list cursors:** `tools/list`, `resources/list`,
  `resources/templates/list` and `prompts/list` answer -32602 for a
  cursor the server never issued (#414).
- **`GET /tools`:** `last_successful_request` is returned only to
  administrators; OpenAPI documents the response (#414).
- **No-JS Rotate:** Rotate shows a confirmation page when JavaScript is
  off instead of replacing the password at once (#410).
- **Webhook secret:** a save with a new secret and "Remove the stored
  secret" both set is refused, and Generate secret unticks Remove (#410).
- **Admin copy and accessibility:** Diagnostics names the personal data
  in the site report; webhook, digest, API Explorer and Access preview
  help text is linked with `aria-describedby`; the API Explorer body
  label names DELETE; the no-JS Reset page no longer mentions unsaved
  changes (#410, #413).
- **Local CI:** `bin/ci-local-wp.sh` runs the integration suite, admin
  snapshots and Official Plugin Check locally (#415).

## Security

- OAuth Bearer AI clients skipped the kill switch, read-only mode and
  rate limits on core REST routes and `/batch/v1`, and could mint
  Application Passwords or change the login password or email (#412).
- The diagnostics sign-in probe followed redirects while sending the
  Application Password, so a redirect could hand it to another host and
  end in a false pass (#413).
- `GET /tools` showed the last successful AI request time to any
  signed-in caller (#414).
- A recent-changes cursor never reveals a post the caller cannot edit
  (#414).
- Rotate replaced an Application Password without confirmation when
  JavaScript was blocked (#410).

## Upgrade notes

No routes or tools are removed. Check these:

- **OAuth Bearer clients.** With an OAuth issuer configured, Bearer AI
  requests get 503 under the kill switch, 403 on writes in read-only
  mode, the rate limits, and 403 on Application Password, login
  password, email and role changes. Refusal messages still say
  "Application Passwords cannot …"; the code and status are correct
  (#412).
- **Sign-in check.** A REST URL that redirects (http to https, another
  host) now fails the check instead of passing; fix the site URL or
  point the client at the final URL (#413).
- **Recent changes.** Use `has_more`, not `count < limit`, to tell
  whether more rows exist, and pass `next_cursor` back as `cursor`. A
  bad or expired cursor is a 400 (#414).
- **MCP list cursors.** Clients that send a made-up `cursor` to a list
  method now get -32602 (#414).
- **`GET /tools`.** Non-admin callers no longer get
  `last_successful_request` (#414).
- **No-JS Rotate.** Scripts that POST the Rotate form directly must send
  `ai_site_connector_confirmed=1` (#410).

## Fixed

- A webhook save with a new secret and Remove ticked silently dropped
  the secret (#410).
- Recent changes could not be fetched past the limit (#414).
- MCP list methods ignored an unknown cursor, and a rejected list call
  could swallow a pending `list_changed` (#414).
- The default-name tests failed across UTC midnight (#411).

## Upgrade and rollback

Download `ai-site-connector-v0.33.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.33.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.33.0
```

To roll back, use **Rollback to v0.32.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.32.0 ZIP
from the Releases page. Settings and data are kept. v0.32.0 lets OAuth
Bearer AI clients bypass the kill switch, read-only mode, rate limits
and credential guards on core routes, follows redirects with the
password in the sign-in probe, and has no recent-changes paging:
clients that send `cursor` must stop doing so after a rollback.
Server-side cursor tokens are transients and expire within a day.
