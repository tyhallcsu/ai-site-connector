# Release notes — v0.58.0

The round 45 lane release after v0.57.0: AI clients can no longer open
user registration through XML-RPC `wp.setOptions`, and the Audit Log
Action filter and date range are easier to use (#555, #556).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **No more XML-RPC registration opening:** an Administrator AI
  credential could call XML-RPC `wp.setOptions` to turn on
  `users_can_register` or change image sizes, because core checks only
  `manage_options` and never passed the call through the connector's
  settings allowlist. AI clients and restricted Application Passwords
  are now held to that allowlist there too; a refused call writes
  nothing and returns IXR 403 (#556).
- **Audit Log Action filter is a list:** pick a recorded action name
  instead of typing it exactly (#555).
- **Reversed dates are flagged:** a Since date later than Until marks
  both fields and says so, instead of only showing "No events match"
  (#555).

## Upgrade notes

No routes, tools, commands, settings, filters or permissions are added
or removed. Check this:

- **AI clients or scripts that use XML-RPC `wp.setOptions`.** With an
  AI credential or a restricted Application Password, every option the
  call writes must map to `ai_site_connector_ai_settings_allowlist`
  (title, tagline, timezone, date and time format, default comment and
  ping status). `users_can_register`, image sizes and other options are
  refused with IXR fault 403 and an `ai_credential_blocked` audit row.
  Ordinary passwords are unchanged (#556).
- **Sites that rely on the must-use site guard.** It is now Version 8
  and refreshes on its own; it applies the same rule where the
  connector is not running (#556).
- **Audit Log bookmarks.** The Action filter is a select; a bookmarked
  `filter_action` value not in the log is still listed and selected
  (#555).

## Security

- XML-RPC `wp.setOptions` bypassed the settings allowlist (R45SEC-01,
  #556).

## Fixed

- Audit Log Action filter needed the exact name (R45UX-01, #555).
- Since later than Until showed only "No events match" (R45UX-02,
  #555).

## Upgrade and rollback

Download `ai-site-connector-v0.58.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.58.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.58.0
```

To roll back, use **Rollback to v0.57.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.57.0 ZIP
from the Releases page. Settings and data are kept. v0.57.0 lets an AI
credential with `manage_options` turn on user registration or change
image sizes through XML-RPC `wp.setOptions`.
