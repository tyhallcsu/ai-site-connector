# Release notes — v0.34.0

The round 22 release after v0.33.0: OAuth Bearer AI clients can no
longer rotate Application Passwords through the plugin's rotate-password
route, their publishes are audited, and their audit rows name the
credential. Recent-changes cursors are signed or sealed per user and
removed at uninstall. Content dry runs need the `read_content`
permission, search-replace `plan_token`s expire and are bound to the
credential and site, the OAuth metadata URL is correct on subdirectory
installs, and Try it and the Connection Test are clearer (#418–#422).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **Bearer rotate refusal:** `POST /credentials/rotate-password`
  refuses OAuth Bearer AI clients with 403
  `rest_forbidden_app_password_auth` and records an
  `application_password_rotation_refused` audit row (#420).
- **Bearer publish auditing:** publishes, private publishes and
  schedules by OAuth Bearer AI clients write `content_published` rows,
  set the scheduled tag and reach the webhook (#420).
- **Audit credential:** rows from OAuth Bearer AI clients carry
  `meta.auth = oauth2_bearer`; the Audit tab shows "OAuth Bearer token
  (AI client)" and the CSV export has a trailing `auth` column (#420).
- **Recent-changes cursors:** cursors are HMAC-signed for an editable
  last row or sealed for a hidden one, so a hand-made cursor cannot
  probe hidden posts; sealed cursors store nothing on the server, and
  uninstall removes any leftover cursor transients (#419).
- **Dry runs need `read_content`:** dry runs of update_content,
  edit_block, batch_update_content and search_replace_content return
  current content, so they now need `read_content`; the Access preview
  shows this in `dry_tools` (#422).
- **Search-replace `plan_token`:** `v2.<issued_at>.<hmac>`, bound to
  the user, Application Password and site, expiring after an hour
  (filter `ai_site_connector_search_replace_plan_ttl`) (#422).
- **Subdirectory OAuth metadata:** the RFC 9728 metadata URL starts at
  the host root; new filter
  `ai_site_connector_oauth_protected_resource_metadata_url` and rewrite
  examples in docs/DISCOVERY.md (#418).
- **Try it and Connection Test:** Try it shows the filled route and says
  why a request was refused; the Connection Test lists the REST base and
  the MCP endpoint separately (#418).

## Security

- An OAuth Bearer AI client could mint Application Passwords through
  `POST /credentials/rotate-password` (#420).
- Audit rows from OAuth Bearer AI clients looked like cookie, WP-CLI or
  cron activity, and their publishes were not audited (#420).
- A hand-made recent-changes cursor could bypass the hidden-row token
  and be used to binary-search hidden posts (#419).
- Content dry runs returned current titles, diffs and block markup with
  `read_content` switched off (#422).
- Search-replace `plan_token`s never expired and were bound to the user
  only (#422).

## Upgrade notes

No routes or tools are removed. Check these:

- **Batch and dry runs.** Every `batch_update_content` call, and every
  dry run of update_content, edit_block and search_replace_content,
  needs `read_content` as well as `write_content`. Without it a batch
  returns `invalid_items` with `rest_forbidden_tool` per item (#422).
- **Search-replace tokens.** Tokens from 0.33.0 are refused with 409
  `asc_plan_changed`; tokens older than an hour get 410
  `asc_plan_expired`. Run the dry run again (#422).
- **Audit CSV.** A new trailing `auth` column; scripts that check the
  column count must allow 16 columns (#420).
- **Subdirectory OAuth sites.** `WWW-Authenticate` and
  `oauth_protected_resource` now point at
  `/.well-known/oauth-protected-resource/<path>` on the host root. Add
  the rewrite from docs/DISCOVERY.md or set the filter, or the URL is a
  404 from the web server. Root installs are unaffected (#418).
- **Recent-changes cursors.** An unsigned cursor from 0.33.0 works only
  when it names a post the caller can edit at its current modified
  time; otherwise fetch the first page again (#419).

## Fixed

- Bearer AI publishes and schedules wrote no `content_published` row
  (#420).
- The OAuth metadata URL on subdirectory installs put `/.well-known`
  after the subdirectory (#418).
- A recent-changes page ending on a hidden post wrote a new transient on
  every call (#419).
- Uninstall left recent-changes cursor transients behind (#419).
- The remaining date-reading tests failed across UTC midnight (#421).

## Upgrade and rollback

Download `ai-site-connector-v0.34.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.34.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.34.0
```

To roll back, use **Rollback to v0.33.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.33.0 ZIP
from the Releases page. Settings and data are kept. v0.33.0 lets OAuth
Bearer AI clients rotate Application Passwords through the plugin route,
does not audit their publishes, accepts hand-made recent-changes
cursors and serves dry runs without `read_content`. After a rollback,
clients should start recent-changes paging again from the first page
and re-run any search-replace dry run, since cursors and plan_tokens
issued by v0.34.0 may be refused.
