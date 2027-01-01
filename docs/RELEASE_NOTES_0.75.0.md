# Release notes — v0.75.0

The round 62 release after v0.74.0: WooCommerce's own REST routes no
longer let AI clients write options or install code (#691), encoded
redirect sources cannot reach protected paths (#694), impossible dates
and unusable terms and images are refused (#689, #690), and the scheduled
audit digest has no gaps (#693).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **WooCommerce options:** AI clients and restricted Application
  Passwords can no longer write options through `/wc-admin/options` or
  the Blueprint import routes (R62SEC-01, #691).
- **WooCommerce plugins and themes:** the same callers can no longer
  install or activate plugins or themes through WooCommerce's routes
  (R62SEC-02, #691).
- **Redirects:** `/wp%2Dlogin.php` is refused as a redirect source like
  `/wp-login.php` (R62SEC-03, #694).
- **Audit digest without gaps:** each scheduled digest starts where the
  last one sent ended, and the email shows the exact period (R62QA-01,
  #693).
- **No silent changes to posts:** `wp_create_post` refuses terms and
  images that do not exist, and `2030-02-31` is no longer moved to
  3 March (R62API-01, R62QA-02, #689).

## Upgrade notes

No routes, tools, commands, settings or filters are added or removed.
Check these:

- **WooCommerce options.** Writes to `/wc-admin/options` and the
  Blueprint import routes from an AI client or restricted Application
  Password get a 403. `ai_site_connector_ai_settings_allowlist` does not
  open them (#691).
- **WooCommerce plugins and themes.** Writes to the plugin, theme,
  marketplace activation and installer routes, and inbox note buttons,
  get a 403 for the same callers. Where OAuth authorization servers are
  configured, this includes WooCommerce.com's own signed calls to the
  installer. The existing `ai_site_connector_allow_ai_plugin_management`
  filter allows all of these (#691).
- **Must-use site guard.** It goes from version 10 to 11 (#691).
- **Creating posts over MCP.** An unknown category or tag ID, or a
  `featured_media` that cannot be used, returns an error and creates
  nothing. A retry with the same `idempotency_key` after the term or
  image was deleted gets the error too (#689).
- **Impossible dates.** The MCP post tools, `wp_update_content` and the
  audit log's `since` and `until` refuse a day that is not in the
  calendar (#689, #690).
- **Redirect sources.** Encoded slashes and backslashes (`%2F`, `%5C`)
  and `.` or `..` segments are refused, even for a legitimate old URL
  (#694).
- **Audit digest email.** After a late run it covers more than one day or
  week. Its own audit rows do not trigger an email by themselves (#693).

## Changed

- A scheduled digest that fails for some or all recipients leaves a
  `digest_failed` row in the audit log, without addresses (R62QA-03,
  #693).

## Fixed

- The audit log no longer moves an impossible `since` or `until` date
  into the next month (R62QA-05, #690).
- The broken-link scan stays fast on long posts with many unclosed links
  (R62QA-04, #690).
- Term lists with `hide_empty` on a hierarchical taxonomy report the
  right total, so paging reaches the last term (R62API-02, #694).
- Audit log paging and the live sign-in check keep search terms with `&`,
  `#`, `+` or `%` (R62UX-01, #692).
- Searching for a user on the Credentials tab no longer shows
  "Generating…" (R62UX-02, #692).

## Known limits

- The WooCommerce rules were written from the WooCommerce source and
  tested with stand-in routes, not on a live store (#691).
- If a digest reaches some recipients but not others, the next one still
  starts after it. The refused recipient misses that digest, and the
  audit log records the failure (#693).
- An event logged in the second where two digest periods meet can appear
  in both emails (#693).
- Browsers that do not report which button submitted a form still show
  "Generating…" during a user search. No password is created (#692).

## Upgrade and rollback

Download `ai-site-connector-v0.75.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.75.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.75.0
```

To roll back, use **Rollback to v0.74.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.74.0 ZIP
from the Releases page. Settings and data are kept.
