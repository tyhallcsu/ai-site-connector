# Release notes — v0.32.0

The round 20 release after v0.31.0: a route scope with a mistyped method
or an empty route is refused instead of allowing every method, and an IP
allowlist, site guard or `WP_TRUSTED_PROXIES` entry with a missing or
non-numeric prefix no longer matches every address. `content_published`
now also records AI-scheduled and AI private posts, onboarding step 5
and the last request count only AI sign-ins, REST rotate-password
answers client errors with 4xx, the default App Password name no longer
collides, destructive admin actions confirm without JavaScript, per-tool
usage counts every call in an MCP batch, and OpenAPI documents more 409s
(#401–#406).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **Route scopes:** `GTE:/wp/v2/posts` and other unknown methods, or an
  empty route, are refused by the Credentials form and `wp ai-connector
  generate-password --scopes`, and dropped when saved by code. A list
  with no valid entry denies every route (#403).
- **CIDR prefixes:** `203.0.113.9/`, `1.2.3.4/x` and similar entries
  never match, in the per-password IP allowlist, the site guard and
  `WP_TRUSTED_PROXIES` (#403).
- **Scheduled posts audited:** an AI request that schedules a post writes
  `content_published` with `post_status: future`, and a second row is
  written when WP-Cron publishes it. AI private publishes are recorded
  too (#404).
- **Last request:** onboarding step 5 and the Connection tab's last
  request count only Application Password or OAuth Bearer sign-ins, not
  the admin's own Try it, wp-admin or WP-CLI calls (#405).
- **App Passwords:** the default name gets a `(2)`, `(3)` counter when
  the user already has it; a refused Generate keeps an emptied name and
  marks the name or user field; Rotate is disabled, with a note, for a
  user whose Application Passwords are off (#401).
- **REST rotate-password:** client errors answer 400, 403 or 404 instead
  of 500 (#401).
- **OpenAPI:** `POST /redirects`, `POST /redirects/delete` and `POST
  /credentials/rotate-password` document 409 (#401).
- **No-JS confirmation:** Revoke, Reset to defaults, Prune now and
  Rollback now show a confirmation page when JavaScript is off (#406).
- **Usage:** every tools/call in an MCP JSON-RPC batch is credited to its
  tool, and the tracker no longer rebuilds the tool catalog (#404).
- **Admin copy:** the Export tab explains and follows the Export manifest
  and kill switches; credential links on the Connection tab name their
  tool; the Docs quick start says where each step happens (#405).

## Security

- A route scope with a mistyped method was stored as `*`, so the
  password could call every method on that route. Unknown methods and
  empty routes are now refused or dropped, and a list with no valid
  entry denies every route instead of allowing all (#403).
- A CIDR with a missing or non-numeric prefix was cast to `/0` and
  matched every address in IP allowlists, the site guard and
  `WP_TRUSTED_PROXIES` (#403).
- AI-scheduled and AI private publications were missing from the audit
  log and webhooks (#404).
- Destructive admin actions ran without confirmation when JavaScript was
  blocked (#406).

## Upgrade notes

No routes or tools are removed. Check these:

- **Scopes.** Bad entries are refused (`invalid_scopes`) or dropped; a
  list with no valid entry is stored as a deny-all marker instead of
  `[]`. Passwords saved earlier with a mistyped method are already
  stored as `*` and are not repaired: review and re-save their scopes
  (#403).
- **CIDRs.** An allowlist with only malformed prefixes now denies every
  IP (#403).
- **Webhooks.** `content_published` also fires for AI-scheduled posts
  (`post_status: future`), for their WP-Cron publication
  (`scheduled_by_ai: true`) and for AI private publishes; check
  `post.status` if you assumed a live public post (#404).
- **Onboarding.** Step 5 and the last request ignore Try it, cookie and
  WP-CLI calls; make one request from the AI client to complete it
  (#405).
- **rotate-password.** Client errors are 400, 403 or 404, not 500 (#401).
- **No-JS confirmation.** Scripts that POST the Revoke, Reset, Prune or
  Rollback forms directly must send `ai_site_connector_confirmed=1`
  (#406).

## Fixed

- A second Generate on the same day was refused as a duplicate name;
  refused names and users were not marked on their fields; Rotate was
  offered for users without Application Passwords; rotate-password
  answered client errors with 500 (#401).
- Per-tool usage missed all but one tools/call in a batch, and the
  tracker rebuilt the tool catalog (#404).
- The admin's own calls completed onboarding step 5 (#405).

## Upgrade and rollback

Download `ai-site-connector-v0.32.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.32.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.32.0
```

To roll back, use **Rollback to v0.31.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.31.0 ZIP
from the Releases page. Settings and data are kept. v0.31.0 widens a
route scope with a mistyped method to every method, lets a CIDR with a
missing or non-numeric prefix match every address, and does not audit
AI-scheduled posts. A password stored with the v0.32.0 deny-all scope
marker still matches no route under v0.31.0, but if v0.31.0 re-saves
that password's restrictions the marker becomes `*:/` (the REST index
only); re-check scoped passwords after a rollback.
