# Release notes — v0.70.0

The round 57 release after v0.69.0: WooCommerce's customers routes get
the same account guards as core's users routes (#645), usage counters
can no longer undo a change to a password's limits (#645), an audit
webhook with no events ticked forwards nothing (#643), and invalid list
filters are refused instead of ignored (#646).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **WooCommerce accounts protected:** AI and restricted credentials
  cannot change logins or delete other users through
  `/wc/v*/customers`, and AI clients do not see other customers'
  personal data there (R57SEC-01, #645).
- **Password limits stay as saved:** scopes, expiry and allowlists
  survive a usage count written at the same moment (R57SEC-02, #645).
- **One form, one password:** sending the Generate form twice no longer
  creates a second password whose secret is never shown (R57UX-06,
  #644).

## Upgrade notes

No routes, tools, commands, settings or filters are added or removed.
Check these:

- **Audit webhook.** If you saved the webhook with every event unticked,
  it forwarded all events until now. It now forwards only test events
  until you tick some on the Audit tab, which shows a warning (#643).
- **WooCommerce customers.** AI credentials, OAuth Bearer AI clients and
  restricted passwords get 403 `rest_forbidden_app_password_auth` for
  setting `password`, `email` or `meta_data`, or deleting another user.
  They can no longer create customers, because that needs an email, and
  one refused item refuses the whole batch. The existing
  `ai_site_connector_block_app_password_management` filter lifts the
  refusals, but not the masking of personal data (#645).
- **List filters.** An invalid entry in `include` or `slug` (terms), or
  in `include` or `category` (WooCommerce products), returns 400
  `asc_invalid_param`. `include=0` is refused too (#646).
- **Password limits.** If another process holds the user's lock for 5
  seconds, a limit change is not saved: a new or rotated password is
  revoked with an error, an existing one keeps its old limits. A preset
  refresh can still report success in that case (#645).
- **Multisite.** Network-activated plugins now count as active in the
  plugin list, health count, site report and site manifest (#647).
- **Site guard.** The must-use site guard is now version 9 (#645).

## Security

- WooCommerce 8.0 and 9.4 let any caller with `edit_users` or
  `delete_users` change or delete any user through the customers routes,
  and write raw user meta. The connector and the site guard now refuse
  this for AI and restricted credentials, batch items included
  (R57SEC-01, #645). This was checked against WooCommerce source and
  unit tests, not on a live WooCommerce site.
- WooCommerce orders and `/wc-analytics` reports also carry buyer data
  and are not filtered. Use route scopes for them.
- All changes to a password's limits run under one per-user database
  lock, and a usage count is dropped if the row changed since it was
  read (R57SEC-02, #645).

## Changed

- The content inventory loads AIOSEO data in one query per page instead
  of two per post (R57QA-01, #647).

## Fixed

- A webhook URL with a mistyped scheme is refused instead of being saved
  as blank (R57UX-02, #643).
- The Credentials tab and Get Started say when Application Passwords are
  blocked, instead of reporting that none exist (R57UX-04, #644).
- `wp ai-connector self-test --user=<admin>` no longer reports a false
  information leak in `/health` (R57API-03, #646).
- The live sign-in check claims a revocation only when it happened
  (R57UX-03, #647).
- An MCP batch in which every message failed no longer updates the last
  successful AI request (R57API-04, #648).
- Admin tabs and Overview cards fit a 320px viewport (R57UX-05, #648).
- A masked user search for a term such as `1abc` no longer also returns
  user 1 (#642).

## Upgrade and rollback

Download `ai-site-connector-v0.70.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.70.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.70.0
```

To roll back, use **Rollback to v0.69.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.69.0 ZIP
from the Releases page. Settings and data are kept.
