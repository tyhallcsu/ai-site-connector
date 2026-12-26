# Release notes — v0.56.0

The round 44 release after v0.55.0: AI clients and restricted
Application Passwords cannot repoint the site address or admin email
through core's settings route, and media metadata items and WP-CLI
write commands refuse ids that are not whole numbers (#546, #547, #548,
#549, #550).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **Site address and admin email are protected:** an AI client on an
  Administrator could `POST /wp/v2/settings` with a new `url`, so the
  login form and wp-admin redirects would send human admins' passwords
  to another host, or change `admin_email` without the confirmation
  email. AI clients and restricted Application Passwords now get 403
  for `url`, `email` and any setting outside an allowlist, with the
  connector or the must-use site guard (#549).
- **No more wrong-object edits from sloppy ids:** media metadata items
  (REST and WP-CLI) and the WP-CLI `update-content`, `redirect-delete`,
  `update-media`, `rollback-content`, `trash-content` and
  `list-snapshots` commands refuse `'1e3'`, `'12.9'` or `12abc`
  instead of acting on object 1000 or 12. A media field sent as
  `false` no longer clears the alt text (#547, #548).
- **Clearer admin copy:** the Permissions tab's "apply everywhere"
  switch names OAuth Bearer AI clients, and character-limit messages
  have plural forms for translators (#546, #550).

## Upgrade notes

No routes, tools, commands, settings or permissions are added or
removed. One filter is added. Check this:

- **AI clients that change site settings.** Over `/wp/v2/settings`
  (and `/batch/v1`), AI clients and Application Passwords with an
  expiry, scopes, an IP or a site allowlist may only set the allowlisted
  settings (title, tagline, time zone, date and time formats, language,
  reading and discussion defaults, site logo and icon). Anything else
  returns 403 `ai_site_connector_settings_protected`. Widen the list
  with the `ai_site_connector_ai_settings_allowlist` filter; `url` and
  `email` stay refused, so change them from wp-admin or WP-CLI. The
  site guard (version 7) resyncs on its own (#549).
- **Media metadata clients.** Send `attachment_id` as an integer or
  digit-only string and `alt_text`, `title`, `caption` and
  `description` as strings. Other values get a per-item error, or over
  REST a 400 `rest_invalid_param` (#548).
- **WP-CLI scripts.** Positional ids of the six commands above must be
  positive integers, and `--featured-image` digits only (`0` still
  removes the image) (#547).

## Security

- An AI client or restricted Application Password could set the site
  address, admin email or any setting through core's settings route
  (R44SEC-01, #549).

## Fixed

- Media metadata items accepted `'1e3'` or `'12.9'` as an attachment
  id and a non-string field value (R44API-01, #548).
- WP-CLI write commands cast positional ids with `(int)` (R44API-02,
  #547).

## Upgrade and rollback

Download `ai-site-connector-v0.56.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.56.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.56.0
```

To roll back, use **Rollback to v0.55.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.55.0 ZIP
from the Releases page. Settings and data are kept. v0.55.0 lets AI
clients set the site address and admin email through
`/wp/v2/settings`, lets `'1e3'` or `'12.9'` target the wrong
attachment in media metadata items and WP-CLI commands, and lets
`alt_text: false` clear the alt text.
