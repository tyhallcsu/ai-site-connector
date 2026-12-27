# Release notes — v0.61.0

The round 48 release after v0.60.0: restricted Application Passwords can
no longer change plugins, the redirect tools refuse core's login and
admin shortcuts as sources, and the audit digest subject date uses the
site timezone (#582, #583, #584, #585, #586).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **Restricted passwords cannot change plugins:** Application Passwords
  with an expiry, scopes, an IP allowlist or site pinning are refused
  when they install, activate, deactivate or delete plugins through
  `/wp/v2/plugins`, matching the site guard (R48SEC-01, #583).
- **Login and admin shortcuts cannot be redirected:** `/login`,
  `/login.php`, `/wp-login`, `/admin` and `/dashboard` are refused as
  redirect sources, so nobody who types site/login is sent to another
  host (R48SEC-02, #584).
- **Digest subject matches the body:** the subject date uses the site
  timezone, and the omitted-events notice has plural forms (R48QA-01,
  R48UX-01, R48UX-02, #582).
- **Bridge errors stay short:** the example stdio MCP bridge keeps the
  HTTP status but no longer copies remote error bodies into protocol
  errors (#586; not in the plugin ZIP).
- **Node runtime drift check is stricter:** it also checks mcp-remote's
  own engines field and the full range, and reads `README.md`
  (R48QA-02, #585; CI only).

## Upgrade notes

No routes, tools, commands, settings, filters or permissions are added
or removed. Check this:

- **Integrations that manage plugins with a restricted Application
  Password.** They are now refused; use an unrestricted password,
  wp-admin or WP-CLI. The `ai_site_connector_allow_ai_plugin_management`
  filter still opts other plugins in (#583).
- **Redirect rules for `/login`, `/admin` or `/dashboard`.** New rules
  for these exact sources are refused with
  `asc_redirect_protected_source`; longer paths are still allowed.
  Existing stored rules are not changed (#584).
- **Mail filters on the digest subject date.** It is now the site's
  local date, not UTC (#582).

## Security

- Restricted non-AI Application Passwords could change plugins
  (R48SEC-01, #583).
- Redirect tool could send core's login and admin shortcuts off-site
  (R48SEC-02, #584).
- Example MCP bridge echoed remote JSON error bodies (#586).

## Fixed

- Audit digest subject date was UTC while the body was local
  (R48QA-01, R48UX-01, #582).
- Digest omitted-events notice was always plural (R48UX-02, #582).

## Upgrade and rollback

Download `ai-site-connector-v0.61.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.61.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.61.0
```

To roll back, use **Rollback to v0.60.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.60.0 ZIP
from the Releases page. Settings and data are kept.
