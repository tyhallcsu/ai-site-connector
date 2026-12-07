# Release notes — v0.16.1

A patch release: the "MCP (all tools)" scope preset (SEC-24, #222) and build
and CI dependency updates (#212–#217). No database changes.

The full itemised list is in [`CHANGELOG.md`](../CHANGELOG.md).

## Before you upgrade

- **Existing passwords are not changed.** A password scoped only to
  `POST /ai-site-connector/v1/mcp` is still refused on every tool call.
  Generate a new one with the "MCP (all tools)" preset.
- **Correction to 0.16.0.** Its changelog said scoped MCP-only passwords
  work through the inner REST dispatch (SEC-24). That was not shipped in
  0.16.0; this release is the fix.

## What's new

- **Credentials tab:** the "MCP (all tools)" REST scope preset stores the MCP
  endpoint plus every route the MCP tools and resources call, so an MCP-only
  password works (#222).
- An unknown preset in the form is refused rather than saving an
  unrestricted password (#222).
- `ai_site_connector_scope_presets` entries may carry `id` and `scopes` to
  store several scopes from one checkbox (#222).

## Developer

`php-stubs/wp-cli-stubs` ^3.0 (#212); `actions/upload-artifact` 7.0.2
(#213), `actions/checkout` 7.0.1 (#214), `actions/cache` 6.1.0 (#215),
`actions/setup-python` 7.1.0 (#216) and `softprops/action-gh-release` 3.0.5
(#217).

## Upgrade and rollback

Download `ai-site-connector-v0.16.1.zip` from the release and upload it
under Plugins → Add New → Upload, or let the built-in updater install it.
Check it against the attached `.sha256`.

To roll back, reinstall the v0.16.0 ZIP from the Releases page. Settings
and data are kept.
