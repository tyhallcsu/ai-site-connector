# Release notes — v0.63.0

The round 50 release after v0.62.0: redirect tools refuse sources that
reach the REST API through `?rest_route=` or `/index.php`, an audit
retention filter returning 0 or less keeps the 90-day default, content
restores respect expired schedules and keep their recovery state,
duplicate scans report query failures, and the Connection Test prompt no
longer asks for the Application Password in chat (#606, #607, #608,
#609, #610, #611, #612, #613).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **Redirects cannot shadow the REST API:** `wp_create_redirect`
  refuses sources with a `rest_route` query key, `<base>/index.php` and
  `/index.php/wp-json/...` (R50SEC-01, #613).
- **Retention filter fallback fixed:** an
  `ai_site_connector_log_retention_days` filter returning 0, a negative
  number, `null` or `false` means 90 days, not one (R50QA-01, #609).
- **Safe scheduled restores:** restoring a trashed scheduled post whose
  date has passed is refused instead of publishing it, and a failed
  restore keeps its trash recovery metadata (#607).
- **Duplicate scans report failures:** a failed attachment query returns
  `asc_scan_query_failed` instead of a clean, complete scan (#606).
- **No password in chat:** the Connection Test prompt points to the AI
  tool's private configuration and drops the Authorization line
  (R50UX-01, #611).
- **Signed-in verification and accurate health text:** Docs quick starts
  end with `wp_whoami`, and the health descriptions name the
  `edit_posts` gate (R50UX-02, #608; R50API-02, #610).
- **Faster id completions:** digit-prefix completions use indexed id
  ranges instead of a full-table scan (R50API-01, #612).

## Upgrade notes

No routes, tools, commands, settings, filters or permissions are added
or removed. Check this:

- **Redirect sources using `?rest_route=` or `/index.php`.** New ones
  are refused with `asc_redirect_protected_source` (#613).
- **Sites with an `ai_site_connector_log_retention_days` filter that
  returns 0 or less.** Retention becomes 90 days; return 1 for a 1-day
  window (#609).
- **Restoring expired scheduled posts.** `wp_trash_content` restore
  returns `400 asc_schedule_date`, dry run included; change the date
  first (#607).
- **Clients that handle duplicate scan or export bundle errors.** Expect
  `500 asc_scan_query_failed` when the attachment query fails; start a
  new scan (#606).

## Security

- Redirect sources could take over the REST API or MCP endpoint through
  `?rest_route=` or `/index.php` (R50SEC-01, #613).

## Fixed

- Retention filter return of 0 or less pruned the audit log to one day
  (R50QA-01, #609).
- Restoring an expired scheduled post could publish it (#607, #604).
- A failed restore lost trash recovery metadata (#607, #605).
- Duplicate scans reported clean results after a query failure (#606,
  #603).
- Connection Test prompt asked admins to paste the password into chat
  (R50UX-01, #611).
- Docs quick starts verified with the anonymous health tool (R50UX-02,
  #608).
- Health descriptions promised versions to every signed-in caller
  (R50API-02, #610).

## Upgrade and rollback

Download `ai-site-connector-v0.63.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.63.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.63.0
```

To roll back, use **Rollback to v0.62.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.62.0 ZIP
from the Releases page. Settings and data are kept.
