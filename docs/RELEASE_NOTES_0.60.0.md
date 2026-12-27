# Release notes — v0.60.0

The round 47 release after v0.59.0: the audit digest email shows every
event's description, uses the site timezone and can be translated, and
WP-CLI `create-user` says to pass `--email` when its default address is
refused (#577, #578, #579).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **Digest rows are never blank:** events that record only a summary,
  such as refused AI credential requests and permission changes, show
  that summary instead of an empty description (R47UX-01, #578).
- **Digest times are local and labelled:** times use the site timezone
  and the header names it, matching the Audit tab (R47UX-03, #578).
- **The whole digest can be translated:** headings, group labels,
  `View full log:` and the `[TEST]` subject prefix go through the
  translation functions (R47UX-02, #578).
- **WP-CLI names the fix:** `create-user` without `--email` on
  `localhost` or a long host name refuses with the default address and
  `--email=<address>` (R47QA-01, #577).
- **Node runtime drift is checked weekly:** the dependency-drift
  workflow checks the documented Node.js version against the latest
  `mcp-remote` and MCP SDK on npm (R47QA-02, #579; CI only).

## Upgrade notes

No routes, tools, commands, settings, filters or permissions are added
or removed. Check this:

- **Anything that reads digest times as UTC.** Digest times are now in
  the site timezone, and the header names it (#578).
- **Mail filters on the English `[TEST]` prefix.** On a translated
  site the prefix and the rest of the digest can appear in the site
  language (#578).
- **Scripts that parse the WP-CLI `create-user` error text.** On a
  dotless or long host the refusal now names the default address and
  `--email`; error codes are unchanged (#577).

## Fixed

- Audit digest showed an empty description for summary-only events
  (R47UX-01, #578).
- Audit digest mixed translated and hard-coded English (R47UX-02,
  #578).
- Audit digest showed unlabelled UTC times (R47UX-03, #578).
- WP-CLI `create-user` default email refusal never named `--email`
  (R47QA-01, #577).

## Upgrade and rollback

Download `ai-site-connector-v0.60.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.60.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.60.0
```

To roll back, use **Rollback to v0.59.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.59.0 ZIP
from the Releases page. Settings and data are kept.
