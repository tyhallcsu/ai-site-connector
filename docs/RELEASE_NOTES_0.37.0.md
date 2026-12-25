# Release notes — v0.37.0

The round 25 release after v0.36.0: OAuth clients that send their token
as an `access_token` query or form-body parameter now get every AI
guard. A new or rotated Application Password whose limits did not save
is revoked. On multisite, a password's site allowlist also limits
`network_sites` / `network_site`, and the Credentials tab and Access
preview show only users the admin may manage. `wp_list_posts` offset
paging no longer repeats or loops, the Create AI user wizard preselects
the least-privileged role, and the release ZIP is about 43 KB smaller
(#437–#443).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **OAuth token forms:** `access_token` in the query string or a
  form-encoded body (POST, PUT, PATCH, DELETE) marks the request as an
  AI client, so the kill switch, read-only mode, rate limits, the audit
  `oauth2_bearer` marker and the credential guards apply (#443).
- **Limits fail closed:** Generate, WP-CLI `generate-password` and
  Rotate re-read the saved scopes, IP allowlist, site allowlist and
  expiry, and revoke the new password with 500 `limits_save_failed` if
  any is missing or different (#439).
- **Network site allowlist:** a site-limited Application Password sees
  only its sites in `network_sites` and gets 404 for the others; the
  response reports `site_allowlist` (#442).
- **Manageable users only:** the Credentials tab and Access preview
  skip users the admin may not manage (#439).
- **Offset paging:** `wp_list_posts` `next_offset` and `has_more` step
  by rows read (#441).
- **Wizard default role:** AI Site Operator, then Editor, then
  Administrator; the copy explains a missing operator role (#438).
- **Smaller ZIP:** the POT, `examples/`, `scripts/`, `CHANGELOG.md` and
  `SECURITY.md` are repo-only; the POT is attached to each release
  (#437).

## Security

- An OAuth client sending `access_token` as a query or form-body
  parameter skipped the AI guards (#443).
- An Application Password whose limits did not save was returned
  without them (#439).
- On multisite, a site admin could see a super admin's password
  inventory in the Credentials tab and Access preview (#439).
- On multisite, `network_sites` listed sites outside the password's site
  allowlist (#442).

## Upgrade notes

No routes or tools are removed. Check these:

- **Files no longer in the ZIP.** `examples/` (the stdio MCP bridge),
  `scripts/diagnose-hosting-auth.sh`, `languages/ai-site-connector.pot`,
  `CHANGELOG.md` and `SECURITY.md` are in the GitHub repository only; the
  POT is a release asset. The 401 hint now links the hosting guide
  instead (#437).
- **`access_token` parameter clients.** They are now held to the kill
  switch, read-only mode and rate limits (#443).
- **`ai_site_connector_is_bearer_ai_request` filter.** It also runs for
  token-less signed-in REST requests and gets `$has_token`; a
  `__return_true` opt-in now flags those clients too (#443).
- **Limits that fail to save.** The new password is revoked and
  `limits_save_failed` (500) returned; Rotate keeps the old one (#439).
- **Multisite.** Site-limited passwords see only their sites in
  `network_sites`; site admins see only users they may manage (#439,
  #442).
- **Offset paging.** `next_offset` is `offset + limit` (#441).

## Fixed

- `wp_list_posts` offset paging repeated posts or looped when rows were
  hidden from the caller (#441).
- The 401 hint ran the guide URL into the next sentence (#440).
- The wizard preselected Administrator when AI Site Operator was not
  offered (#438).

## Upgrade and rollback

Download `ai-site-connector-v0.37.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.37.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.37.0
```

To roll back, use **Rollback to v0.36.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.36.0 ZIP
from the Releases page. Settings and data are kept. v0.36.0 lets OAuth
clients that send `access_token` as a parameter bypass the AI guards,
returns Application Passwords whose limits did not save, and lists
off-allowlist sites in `network_sites`.
