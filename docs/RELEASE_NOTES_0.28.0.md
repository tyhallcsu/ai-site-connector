# Release notes — v0.28.0

The round 16 release after v0.27.0: Application Password expiry, IP
allowlists and route scopes are enforced by the must-use site guard
wherever the connector is not running, MCP and the abilities refuse
undeclared arguments, MCP accepts digit-string integer enums and declares
`resources.listChanged`, every WP-CLI boolean flag reads `--flag=false` as
off, and a set of admin fixes: the webhook form keeps its input on a
refused save, the one-time pack link shows a friendly expired page, Rotate
is disabled on plain HTTP and rotated names stop growing, each tab has its
own title, and Copy buttons wait for JavaScript. CI covers more JS and
fails runtime smoke on PHP deprecations (#361–#368).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **Undeclared arguments:** MCP `tools/call` returns `asc_invalid_arguments`
  ("<key> is not a known argument") for a key the tool does not declare,
  instead of ignoring it. The catalog, `GET /tools`, `tools/list` and the
  WordPress abilities all advertise `additionalProperties: false` (#367).
- **Enums:** integer enums accept digit strings and integral floats, so
  `wp_create_redirect` `status_code` `"302"` works as it does over REST
  (#367).
- **Resource list changes:** `initialize` declares `resources.listChanged`,
  and clients that listed resources or resource templates get
  `notifications/resources/list_changed` after an access change (#367).
- **WP-CLI:** `--restore=false`, `--discard-all=false`, `--dry-run=false`,
  `--text-diff=false`, `--case-insensitive=false` and every other boolean
  flag now mean off (#366).
- **Webhook form:** a refused save keeps the URL, format, events and
  V2-only input and asks for the secret again; an audit log page past the
  end shows the last page (#361).
- **Connection pack link:** a second click, or a click after expiry, shows
  the "expired or already used" page instead of raw JSON; the page sets
  `lang` and `dir` (#363).
- **Credentials:** Rotate is disabled on plain HTTP with an explanation;
  rotated names carry one `(rotated YYYY-MM-DD)` suffix in the site
  timezone, and a second same-day rotation works on WordPress 5.7–6.7
  (#364).
- **Admin:** each tab sets its own document title (WCAG 2.4.2); Copy
  buttons stay hidden until JavaScript runs (#362).
- **CI:** new JS tests for Generate secret, the confirm gate and the
  Administrator row; runtime smoke fails on PHP deprecations, warnings,
  notices and fatals from plugin code (#365).

## Security

- An expired, scoped or IP-limited Application Password kept working
  without its limits wherever the connector was not running: a single
  site after the plugin was deactivated, or a multisite site that does not
  run it. The must-use site guard (v2) now refuses expired passwords (401
  `rest_application_password_expired`), requests from outside the IP
  allowlist (403 `rest_forbidden_ip`) and any scoped password (403
  `rest_forbidden_scope`) there. It is installed on single sites too, and
  when it cannot be installed, restricted password hashes are wrapped so
  they fail closed (#368).

## Upgrade notes

No routes or tools are removed. Check these:

- **Site guard.** Single sites now get
  `wp-content/mu-plugins/ai-site-connector-site-guard.php`; it stays after
  deactivation or deletion. Scoped passwords are refused on multisite
  sites that do not run the connector. Behind `WP_TRUSTED_PROXIES`,
  IP-limited passwords are refused unless `ai_site_connector_request_ip`
  maps the client IP (#368).
- **Undeclared MCP and ability arguments.** Clients that sent extra keys
  (they never had any effect) now get an error and must drop them (#367).
- **WP-CLI booleans.** Scripts that passed `--flag=false` and relied on
  the flag being on must drop the value (#366).
- **Webhook form.** A refused save keeps your input but never the secret;
  the notice starts "Webhook settings not saved" (#361).
- **Pack link.** Browsers get an HTML 410 page after use or expiry; API
  clients still get JSON `pack_token_invalid` (#363).
- **Rotated names.** Earlier `(rotated …)` date suffixes are replaced by
  one suffix on the next rotation (#364).

## Fixed

- WP-CLI boolean flags given `=false` did the opposite of what was asked;
  `stuck-snapshots --discard-all=false --yes` discarded every stuck
  snapshot and `trash-content --restore=false --apply` restored (#366).
- MCP silently ignored undeclared arguments, including a mistyped
  concurrency guard key (#367).
- MCP refused `"302"` for an integer enum that REST accepts (#367).
- A second same-day rotation failed on WordPress 5.7–6.7, and each
  rotation added another suffix (#364).
- Rotate was offered on plain HTTP, where it always fails (#364).
- A refused webhook save lost the typed form (#361).
- An audit log page past the end showed no rows (#361).
- The one-time pack link showed raw REST JSON after use; its page had no
  `lang`/`dir` (#363).
- Every admin tab had the same document title; Copy buttons did nothing
  without JavaScript (#362).

## Upgrade and rollback

Download `ai-site-connector-v0.28.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.28.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.28.0
```

To roll back, use **Rollback to v0.27.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.27.0 ZIP
from the Releases page. Settings and data are kept. On a single site the
v0.28.0 site guard file stays in `wp-content/mu-plugins/` after a rollback
and keeps enforcing limits whenever the connector is not running; delete
it by hand if you do not want that. On multisite, v0.27.0 replaces it with
its own guard, which checks only the site allowlist. v0.27.0 ignores undeclared MCP arguments and reads
WP-CLI `--flag=false` as on for flags other than `--apply`.
