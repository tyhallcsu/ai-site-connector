# Release notes — v0.62.0

The round 49 release after v0.61.0: AI clients and restricted
Application Passwords can no longer delete other users, the audit
Retention card tells the truth when a filter controls pruning or
retention, and block outlines, export bundles and the example MCP bridge
report partial or malformed results correctly (#592, #593, #594, #596,
#597, #598, #599).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **AI clients cannot delete other users:** AI credentials, OAuth Bearer
  AI clients and restricted Application Passwords are refused when they
  delete another user through `DELETE /wp/v2/users/<id>`, directly or in
  `/batch/v1`, with the connector or the must-use site guard (R49SEC-01,
  #598).
- **Truthful Retention card:** when a filter skips pruning, the card
  says so and disables Prune now; when a filter pins the retention
  window, the form is locked and an overridden save warns (R49UX-01,
  R49UX-02, #599).
- **Depth-limited outlines are flagged:** `wp_list_blocks` and
  `wp_get_blocks` report `truncated: true` when inner blocks were left
  out at the depth limit (#594).
- **Offloaded media counted on every page:** the export bundle's
  `media-seo-audit.json` sums the `offloaded` count across pages (#593).
- **Bridge checks JSON-RPC envelopes:** the example stdio MCP bridge
  rejects replies with a wrong version or id or a malformed result or
  error (#592; not in the plugin ZIP).
- **Release CI cannot be cancelled by a later merge:** main push CI runs
  are keyed by commit (R49QA-01, #597; CI only).

## Upgrade notes

No routes, tools, commands, settings, filters or permissions are added
or removed. Check this:

- **Integrations that delete users with an AI credential or a
  restricted Application Password.** They are now refused with
  `403 rest_forbidden_app_password_auth`; use an unrestricted password,
  wp-admin or WP-CLI. Deleting the caller's own account still works
  (#598).
- **Sites that use `ai_site_connector_log_skip_prune` or
  `ai_site_connector_log_retention_days`.** The Retention card now shows
  the filter's effect, Prune now is disabled while pruning is skipped,
  and a pinned retention form is locked (#599).
- **Clients that read `truncated` from block outlines.** It is now also
  true when the depth limit omitted inner blocks (#594).

## Security

- AI credentials could delete other users through core's users route
  (R49SEC-01, #598).

## Fixed

- Retention card claimed pruning ran while a filter skipped it
  (R49UX-01, #599).
- Retention lock missed a filter returning the stored value, and an
  overridden save reported success (R49UX-02, #599).
- Depth-limited block outlines reported `truncated: false` (#594).
- Export bundle kept only the first page's offloaded media count (#593).
- Example MCP bridge trusted malformed JSON-RPC replies (#592).

## Upgrade and rollback

Download `ai-site-connector-v0.62.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.62.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.62.0
```

To roll back, use **Rollback to v0.61.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.61.0 ZIP
from the Releases page. Settings and data are kept.
