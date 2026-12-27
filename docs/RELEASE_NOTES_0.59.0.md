# Release notes — v0.59.0

The round 46 release after v0.58.0: broken-link scans read links the
old matcher missed and skip commented-out anchors, WP-CLI `create-user`
gives each login its own default email, and the setup and update
messages say what to do (#567, #568, #570, #571, #572, #573).

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Highlights

- **Link scans read the whole tag:** an `href` after a quoted attribute
  such as `title="2 > 1"` is found, and anchors inside HTML comments
  are no longer reported (#568).
- **A second WP-CLI login just works:** `create-user` without
  `--email` gives logins other than `ai-agent` the plus address
  `ai-agent+<login>@<host>`, and a taken address is refused with a
  hint to pass `--email` (#570).
- **Desktop MCP setup names a Node that works:** the Claude Desktop
  and Cursor / VS Code hints ask for Node.js 22 LTS or later, because
  `mcp-remote` crashes on Node 18 (#571).
- **Get Started step 5 asks for a signed-in check:** call `wp_whoami`
  or `GET /me/capabilities` and confirm the AI user's login, instead
  of the anonymous `/health` that never completed the step (#572).
- **The Updates card says why you cannot update:** file changes
  disabled, a multisite sub-site, or a role without `update_plugins`
  (R46UX-01, #573).
- **Example bridge errors on a bad catalog:** an HTML page or a
  `tools/list` result without `tools` is a JSON-RPC error, not an
  empty catalog (#567; the bridge is not in the plugin ZIP).

## Upgrade notes

No routes, tools, commands, settings, filters or permissions are added
or removed. Check this:

- **Scripts that run `wp ai-connector create-user` without `--email`
  for a login other than `ai-agent`.** The new account gets
  `ai-agent+<login>@<host>`, not `ai-agent@<host>`. Pass `--email` to
  choose the address (#570).
- **Broken-link reports.** A scan can list links it missed before and
  drop anchors that sit inside HTML comments (#568).
- **Machines running the desktop MCP configs on Node 18.** Install
  Node.js 22 LTS or later; the direct Claude Code HTTP transport needs
  no Node (#571).

## Fixed

- Link scanner missed hrefs after a quoted `>` and reported commented
  anchors (#568).
- WP-CLI `create-user` failed on a second login without `--email`
  (#570).
- Updates card told administrators only administrators can update
  (R46UX-01, #573).
- Get Started step 5 pointed at the anonymous `/health` check (#572).
- Desktop MCP hints said "Node 18+" (#571).
- Example bridge reported a malformed catalog as empty (#567).

## Upgrade and rollback

Download `ai-site-connector-v0.59.0.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256` and, with gh 2.68 or later, its
build provenance:

```bash
gh attestation verify ai-site-connector-v0.59.0.zip \
  --repo tyhallcsu/ai-site-connector --source-ref refs/tags/v0.59.0
```

To roll back, use **Rollback to v0.58.0** on the Overview tab's Updates
card when a backup is listed there; otherwise reinstall the v0.58.0 ZIP
from the Releases page. Settings and data are kept. Users created by
WP-CLI keep the email they were given.
