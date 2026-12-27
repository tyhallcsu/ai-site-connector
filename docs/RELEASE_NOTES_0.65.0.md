# Release notes — v0.65.0

The round 52 release after v0.64.0: the "MCP (all tools)" scope preset
no longer stores a dead, garbled font-faces route scope, and passwords
saved with the old preset are offered a refresh (#623).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **Clean preset scopes:** the preset cuts routes at regex groups as
  well as placeholders, so `GET /wp/v2/font-families/(?P/*` is no
  longer listed or stored; font faces are covered by
  `GET /wp/v2/font-families/*` (R52UX-01, #623).

## Upgrade notes

No routes, tools, commands, settings, filters, error codes or
permissions are added or removed. Check this:

- **Stale preset passwords.** On sites with font faces (WordPress 6.5
  or later), Application Passwords saved with the 0.64.0-or-earlier
  preset are listed as "saved before 0.65.0" on the Credentials tab and
  by `wp ai-connector refresh-mcp-preset`. A refresh only removes the
  dead scope; access does not change (#623).

## Fixed

- The preset stored the dead scope `GET /wp/v2/font-families/(?P/*`
  and reported a raw regex key among withheld write scopes
  (R52UX-01, #623).

## Upgrade and rollback

Download `ai-site-connector-v0.65.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.65.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.65.0
```

To roll back, use **Rollback to v0.64.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.64.0 ZIP
from the Releases page. Settings and data are kept.
