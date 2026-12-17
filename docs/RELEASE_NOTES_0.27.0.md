# Release notes — v0.27.0

The round 15 release after v0.26.0: AI and restricted Application
Passwords can no longer change the account's login password, email or
roles through core's `/wp/v2/users` routes, the audit webhook forwards
credential-change refusals by default, MCP `wp_update_post` schedules
instead of publishing, honest `destructiveHint` annotations, `-32600` for a
non-string JSON-RPC `method`, WP-CLI `--apply=false` dry runs, clearer HTTPS
and export messages, Wizard and API Explorer fixes, English rollback and
update audit rows, and CI gates for PHP deprecations (#349–#357).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **Scheduling with `wp_update_post`:** a new `date` argument (site
  timezone, ISO 8601) schedules a post with `status` `future`. Without a
  date at least 2 minutes ahead the call is refused, instead of publishing
  the post at once. `wp_create_post` uses the same 2-minute lead (#355).
- **Honest annotations:** `wp_upload_media`, `wp_upload_media_inline` and
  `wp_update_media_metadata` advertise `destructiveHint` true, because they
  can replace featured or social images and overwrite media metadata
  (#355).
- **JSON-RPC:** a `method` that is not a string gets `-32600` Invalid
  Request (#355).
- **WP-CLI:** `--apply=false`, `no`, `0` and `off` now mean a dry run on
  every write command (#349).
- **HTTPS copy:** on plain HTTP the Credentials tab disables Generate
  Connection Pack and explains the fix; Overview and Connection Test badges
  say whether HTTP blocks generation. Overview next steps link to the right
  tab (#352).
- **Exports:** a partial media-manifest download leaves a warning on the
  next admin page, the Export tab explains `after_id` resume, and the
  export-type radios have a fieldset and legend (#354).
- **Wizard and Get Started:** a refilled, taken username is marked invalid
  with a free suggestion; the default "AI Agent" name is translatable; the
  warning marker meets WCAG AA contrast (#351).
- **API Explorer:** Try it controls stay hidden until admin.js runs, with a
  noscript note (#350).
- **CI:** PHPUnit and the integration suite fail on PHP deprecations, the
  bridge contract test uses a locked MCP SDK, and every JS unit test runs by
  glob (#357).

## Security

- AI credentials and Application Passwords with an expiry, scopes or an
  IP/site allowlist can no longer set `password`, `email` or `roles` through
  core's `/wp/v2/users`, `/wp/v2/users/me` or `/wp/v2/users/<id>` routes,
  including creating a user. Such a change outlived revocation of the
  password. Refusals are HTTP 403 `rest_forbidden_app_password_auth` and
  audited as `application_password_management_refused` with the refused
  fields; the `ai_site_connector_block_app_password_management` filter still
  overrides (#356).
- The audit webhook forwards `application_password_management_refused` and
  `application_password_rotation_refused` by default (#353).

## Upgrade notes

No routes or tools are removed. Check these:

- **Users routes.** Agents that changed a password, email or roles through
  `/wp/v2/users` with an AI or restricted credential now get HTTP 403;
  reads and other profile edits still work (#356).
- **Webhook events.** The two refusal actions are added to the default
  filter only on sites that never saved their own event list (#353).
- **`wp_update_post` / `wp_create_post`.** `status` `future` needs a date
  at least 2 minutes ahead; the error text changed (#355).
- **MCP annotations.** Three media tools are now `destructiveHint` true, so
  clients may ask for confirmation before calling them (#355).
- **WP-CLI.** Scripts that passed `--apply=false` and relied on the write
  happening must pass `--apply` (#349).
- **Export header.** `X-ASC-Export-Partial` is ASCII only:
  `count=N; total=N; bytes=N; next_after_id=N` (#354).
- **Audit rows.** Rollback, backup, incompatible-update and checksum
  failures are stored in English from now on; older rows keep their text
  (#353).

## Fixed

- `wp_update_post` with `status` `future` published the post at once
  (#355).
- A non-string JSON-RPC `method` raised a PHP warning or got `-32601`
  (#355).
- WP-CLI write commands applied the change with `--apply=false` (#349).
- The Credentials tab offered Generate on plain HTTP, where it always fails
  (#352).
- A partial media-manifest download gave no visible warning (#354).
- The Wizard said a taken username was "not taken yet" (#351).
- Try it controls did nothing without JavaScript (#350).
- The Overview Revoke step pointed at the wrong tab (#352).

## Upgrade and rollback

Download `ai-site-connector-v0.27.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.27.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.27.0
```

To roll back, use **Rollback to v0.26.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.26.0 ZIP
from the Releases page. Settings and data are kept. v0.26.0 lets AI and
restricted Application Passwords change login passwords, emails and roles
through core's users routes, publishes a post given `status` `future`
through `wp_update_post`, and applies WP-CLI writes given `--apply=false`.
Audit rows written by v0.27.0 stay as stored.
