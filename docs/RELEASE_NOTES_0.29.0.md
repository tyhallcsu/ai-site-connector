# Release notes — v0.29.0

The round 17 release after v0.28.0: the must-use site guard (now Version
3) stops AI and restricted Application Passwords from managing
Application Passwords or account credentials where the connector is not
running, and it is refreshed after WP-CLI, cron and automatic updates and
written atomically. Plain-permalink sites get working OpenAPI and
discovery query URLs, MCP clients hear about tool changes after an upgrade
and get meaningful `resources/read` error codes, and the admin fixes cover
user pickers on large sites, the Credentials table, plural strings and the
API Explorer response. The release ZIP drops the operator guides, and the
site guard is covered by every CI gate (#371–#373, #375–#378).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **Guard refresh:** the site guard is reinstalled on the first request
  after a connector version change, so a `wp plugin update`, cron run or
  auto-update no longer leaves an old or missing guard until someone opens
  wp-admin. It is written through a unique, checked temporary file (#377).
- **Plain permalinks:** OpenAPI `servers[0]` carries
  `x-rest-route-style: "query"` and discovery `rest_route_style: "query"`,
  telling clients to join query parameters with `&`. A query glued onto
  `rest_route` with a second `?` is accepted too, so codegen and GPT
  Actions clients no longer get `rest_no_route` (#375).
- **MCP list changes:** clients get `notifications/tools/list_changed` /
  `notifications/resources/list_changed` once per list after an upgrade
  changes the tools, or when a plugin registers a post status or REST post
  type (#373).
- **MCP resource errors:** `resources/read` refusals are `-32001`
  (401/403), `-32003` (429/503, retry later), `-32002` (404) or `-32602`
  (other 4xx) instead of `-32603` (#373).
- **User pickers:** Generate, Existing passwords, Effective access preview
  and Live sign-in check list AI users and connector-password holders,
  with a "Find another user" search, instead of the first 200 logins
  (#376).
- **Credentials table:** a "+N more" disclosure for extra scopes and IPs,
  a Sites column on multisite, and plural forms for four count strings
  (#376).
- **API Explorer:** the Try it response is a named region, so screen
  readers announce it when it takes focus (#371).
- **Release ZIP:** the operator guides under `docs/` are linked on GitHub
  instead of shipped; `docs/RECOVERY.md` still ships (#372).
- **CI:** runtime smoke and the multisite job check the installed guard
  over real HTTP; PHPStan, coverage floors, the PHP log gate and the ZIP
  smoke test cover the guard (#378).

## Security

- Where the connector was not running, an AI or restricted Application
  Password (expiry, scopes, IP or site allowlist) could create, change or
  delete Application Passwords, including minting an unrestricted one, or
  set a login password, email or roles, through core's `/wp/v2/users`
  routes. The site guard now refuses these with 403
  `rest_forbidden_app_password_auth`, also inside `/batch/v1`. Reads,
  other fields and unrestricted human passwords keep working (#377).

## Upgrade notes

No routes or tools are removed. Check these:

- **Site guard.** AI and restricted passwords are refused credential
  management where the connector is not running. The guard file is
  refreshed on the first request after the update; its version is kept in
  the network option `ai_site_connector_site_guard_version` (#377).
- **Refusal codes where the connector is inactive.** Current WordPress
  core answers every refused Application Password there with 401
  `rest_not_logged_in`, so clients may not see the guard's own codes. The
  request is still refused (#378).
- **MCP `resources/read`.** Clients that matched `-32603` for a denied or
  missing resource must handle `-32001`, `-32003`, `-32002` and `-32602`
  (#373).
- **Plain permalinks.** Cached OpenAPI documents are rebuilt
  (`SPEC_REVISION` 5). Pretty-permalink output is unchanged (#375).
- **Existing Application Passwords list.** It shows AI users and users
  holding a connector-minted password, not every user among the first 200
  logins (#376).
- **Release ZIP.** Operator guides are no longer in the GitHub ZIP; read
  them on GitHub or from the Docs tab (#372).

## Fixed

- The site guard stayed missing or stale after WP-CLI, cron or
  auto-updates; concurrent installs could publish a partial guard (#377).
- Plain-permalink OpenAPI clients got `rest_no_route` (#375).
- MCP clients were not told the tools changed after an upgrade; denied
  resource reads were reported as internal errors (#373).
- User pickers stopped at 200 logins; overflow scopes and IPs were in a
  hover title only; the multisite site allowlist was not shown; four
  count strings had no plural forms (#376).
- The API Explorer response region had no valid accessible name (#371).

## Upgrade and rollback

Download `ai-site-connector-v0.29.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.29.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.29.0
```

To roll back, use **Rollback to v0.28.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.28.0 ZIP
from the Releases page. Settings and data are kept. v0.28.0 replaces the
Version 3 site guard with its own Version 2 guard on the next wp-admin
visit; until then the Version 3 guard stays in
`wp-content/mu-plugins/`. The Version 2 guard does not refuse credential
management by restricted passwords where the connector is not running,
and v0.28.0 reports denied MCP resource reads as `-32603`.
