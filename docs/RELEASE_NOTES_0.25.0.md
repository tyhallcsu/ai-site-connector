# Release notes — v0.25.0

The round 13 release after v0.24.0: MCP `completion/complete` for prompt
and resource-template arguments, bulk Enable all / Disable all and Reset
to defaults on the Permissions tab, query arguments in the API Explorer, a
way to reopen the Get Started checklist, new-tab cues on admin links, a
Wizard Administrator confirmation that works without JavaScript, MCP tool
descriptions that match behaviour, and English digest audit rows
(#328–#335).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **MCP completions:** `initialize` declares `completions`, and
  `completion/complete` suggests post ids for the `seo_audit` and
  `safe_content_edit` `target` arguments and for `wp://post/{id}`, and post
  types for `fix_broken_links`. Only posts the caller may read or edit are
  offered (#333).
- **Permissions in bulk:** Enable all / Disable all buttons flip every
  editable tool switch (click Save to apply), and Reset to defaults
  restores the catalog defaults without touching read-only mode (#328).
- **API Explorer query arguments:** a "Query arguments (optional)" field
  lets Try it send `per_page`, `search`, `status` and other arguments,
  GET included (#334).
- **Reopen Get Started:** once the checklist was completed or skipped,
  the Overview tab offers a button to bring it back (#331).
- **Accessibility:** links that open a new tab say so to screen readers
  and show an icon; the Wizard's Administrator confirmation is visible
  without JavaScript (#331).
- **Accurate tool descriptions:** every MCP tool argument is named in its
  description, and `wp_purge_cache`, `wp_health` and `wp_site_info`
  describe what they really do and return (#330).

## Security

- Completion suggestions follow the same rules as reads: drafts, pending,
  scheduled and private posts the caller cannot edit never appear,
  prompt targets need the `wp_get_post` tool, `wp://post/{id}` needs the
  export template, and route-scoped Application Passwords see only ids in
  scope (#333).
- Reset to defaults checks `manage_options` before its own nonce, refuses
  the Save form's nonce, is audit-logged, and never relaxes read-only mode
  (#328).
- API Explorer query values are never written to the audit log (names
  only); reserved keys are dropped and the route allowlist still checks
  only the path (#334).
- Every new-tab admin link has `rel="noopener noreferrer"` (#331).

## Upgrade notes

No routes or tools are removed. Check these:

- **MCP capability.** `initialize` adds `capabilities.completions`, and
  `completion/complete` now returns results instead of `-32601`. Invalid
  refs or values get `-32602`. Completion calls are not audited (#333).
- **Permissions tab.** New bulk buttons (JavaScript only) and a Reset to
  defaults form. A reset writes a `permissions_updated` audit row with
  `meta.reset = true` (#328).
- **Overview and Wizard.** A Reopen Get Started checklist button records
  `onboarding_reopened`; the Administrator confirmation row is rendered
  visible and hidden by `admin.js` instead (#331).
- **API Explorer.** Queries over 4096 characters get HTTP 400
  `asc_explorer_query_too_long` (#334).
- **Digest audit rows.** `digest_settings_saved` and `digest_sent` rows are
  stored in English from now on; older rows keep their text (#335).

## Fixed

- The API Explorer could not send query arguments, so GET reads could not
  be paged or filtered (#334).
- With JavaScript off, Administrator could not be chosen in the Wizard
  (#331).
- A completed or skipped Get Started checklist could not be reopened
  (#331).
- `wp_purge_cache` claimed every layer defaults to true, though
  `object_global` defaults to false; `wp_health` claimed to return a role
  (#330).
- Digest audit rows were stored in the admin's locale, and the test-send
  flash said "recipient(s)" / "event(s)" (#335).

## Upgrade and rollback

Download `ai-site-connector-v0.25.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.25.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.25.0
```

To roll back, use **Rollback to v0.24.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.24.0 ZIP
from the Releases page. Settings and data are kept. v0.24.0 does not
declare `completions` and answers `completion/complete` with `-32601`, has
no bulk or reset permissions controls, ignores the Explorer query field,
and hides the Wizard Administrator row without JavaScript. Audit rows
written by v0.25.0 stay as stored.
