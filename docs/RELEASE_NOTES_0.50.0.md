# Release notes — v0.50.0

The round 38 release after v0.49.0: AI clients on an Administrator
lose `unfiltered_html` and `unfiltered_upload`, so kses filters what
they save; the must-use site guard refuses AI plugin management on
sites without the connector; WP-CLI `create-user` gets the wizard's
length limits; Get Started names the plain HTTP fix; and the Audit tab
ties its notes to their controls (#515, #516, #517, #518).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **No stored scripts from AI clients:** AI credentials and OAuth
  Bearer AI clients no longer hold `unfiltered_html` or
  `unfiltered_upload`, even on an Administrator or super admin. Core's
  kses filters run on what they save through core REST, XML-RPC and the
  connector's content tools, so `<script>` and `on*` handlers they
  write cannot run in a human admin's browser. Fields, blocks and
  stored classic-content fragments they leave unchanged keep their
  stored markup, so a human admin's embeds survive an AI edit that
  never touched them (#517).
- **Site guard covers plugin management:** on sites where the connector
  is not running, the must-use site guard refuses AI and restricted
  Application Passwords that install, activate, deactivate or delete
  plugins through `/wp/v2/plugins` (403
  `ai_site_connector_plugin_protected`) (#517).
- **CLI length limits:** `wp ai-connector create-user` refuses an email
  over 100 characters or a display name over 250 instead of failing in
  the database (#515).
- **Plain HTTP fix on Get Started:** step 1 says Application Passwords
  cannot be generated over plain HTTP, names the fix (HTTPS, or
  `AI_SITE_CONNECTOR_ALLOW_HTTP` for local development) and links to
  Credentials (#518).
- **Audit tab notes:** the V2-only checkbox, the constant-locked
  webhook secret, filter-locked retention controls and the
  wipe-on-uninstall checkbox announce their notes to screen readers
  (#516).

## Upgrade notes

No routes, tools, commands, settings or permissions are added or
removed. Check these:

- **AI writes are filtered.** An AI client that relied on saving
  scripts, iframes or event handlers will now have them stripped. To
  restore the old behaviour, return true from the new filter
  `ai_site_connector_allow_ai_unfiltered_html` (#517).
- **Site guard version 4.** Installed copies resync on their own (#517).
- **CLI error codes.** `create-user` returns `user_email_too_long` or
  `display_name_too_long` for too-long values (#515).
- **Get Started CTA.** On plain HTTP the step 1 button is **Open
  Credentials** (was Overview) (#518).
- **Translations.** One Get Started string is new; update translations
  from the regenerated `.pot` (#518).

## Security

- AI clients on an Administrator could save scripts and event handlers
  that run in a human admin's browser (R38SEC-01, #517).
- The site guard did not refuse AI plugin management on sites without
  the connector (R38SEC-02, #517).

## Fixed

- WP-CLI `create-user` skipped the email and display name length guard
  (#515).
- Get Started step 1 on plain HTTP showed a generic hint and linked to
  Overview (#518).
- Audit tab locked and consequence notes were not tied to their
  controls (#516).

## Upgrade and rollback

Download `ai-site-connector-v0.50.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.50.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.50.0
```

To roll back, use **Rollback to v0.49.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.49.0 ZIP
from the Releases page. Settings and data are kept. v0.49.0 lets AI
clients on an Administrator save unfiltered HTML, and its site guard
does not refuse AI plugin management on sites without the connector.
