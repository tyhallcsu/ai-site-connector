# Release notes — v0.74.0

The round 61 release after v0.73.0: reviewer emails in WooCommerce
product reviews are hidden from AI clients (#682), dates that only PHP
can read are refused (#683, #685), updates and rollbacks are safer and
say what happened (#686), and the user search on the Credentials tab
keeps the Generate form (#684).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **WooCommerce reviews:** AI clients no longer see reviewer emails or
  avatar hashes, and cannot filter or search reviews by email
  (R61SEC-01, #682).
- **Dates mean what they say:** `2026` or `2030` is refused instead of
  being read as 20:26 or 20:30 today, which could schedule a post or
  expire a password on the wrong day (R61API-01, #685; R61API-02, #683).
- **One update or rollback at a time:** Update now and Rollback are sent
  once, show progress and cannot overlap (R61UX-02, #686).
- **Rollbacks take effect at once:** PHP's OPcache is cleared for the
  plugin files after a rollback (R61QA-01, #686).

## Upgrade notes

No routes, tools, commands, settings or filters are added or removed.
Check these:

- **Dates in exports, inventory and WP-CLI.** `since`, `modified_after`,
  `modified_before` and `generate-password --expires` accept only
  `YYYY-MM-DD`, optionally followed by `HH:MM[:SS]` and `Z` or a numeric
  offset. Relative values such as `--expires="+30 days"` and named time
  zones return an error (#683).
- **Post dates over MCP.** `wp_update_post` refuses a bare year, a year
  and month, relative dates and timestamps. Complete dates still work,
  including a date-time without seconds (#685).
- **WooCommerce reviews.** A `reviewer_email` filter from an AI client
  gets a 403. Other callers are unchanged (#682).
- **Credentials tab.** Enter in a field of the Generate form runs the
  user search and keeps your entries. Use the Generate Connection Pack
  button to create the password (#684).
- **Audit log.** Update now writes an `update_failed` row when the
  release lookup fails (#686).

## Added

- Cache purge results in REST, MCP and WP-CLI JSON and YAML include
  `warning_details` with a stable code per warning (R61UX-04, #681).

## Fixed

- Update now reports a failed release lookup instead of saying the site
  is already on the latest version (R61UX-01, #686).
- A rollback that leaves a network-active plugin inactive opens the
  network admin Plugins list (R61QA-02, #686).
- "Find another user" keeps the name, expiry, IP allowlist, sites and
  scopes already entered (R61UX-03, #684).
- Cache purge warnings in wp-admin are translated and name steps an admin
  can take (R61UX-04, #681).

## Known limits

- The update to v0.74.0 itself is run by the version already installed.
  The Update now changes in #686 apply from the next update.
- During a user search on the Credentials tab, "Generating…" shows next
  to the Generate button until the page reloads. No password is created
  (#684).
- Error details passed on from Elementor, the HTTP API or Cloudflare stay
  in the language they arrive in (#681).
- If the server kills an update or rollback, its lock can block another
  one for up to 15 minutes. The leftover option row is not removed on
  uninstall (#686).

## Upgrade and rollback

Download `ai-site-connector-v0.74.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.74.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.74.0
```

To roll back, use **Rollback to v0.73.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.73.0 ZIP
from the Releases page. Settings and data are kept.
