# ai-site-connector-mcp (optional local stdio bridge)

> **Most users should skip this folder.** Go to **Tools → AI Site Connector → Credentials** in WP-Admin, generate an Application Password, and paste the **Claude Desktop (MCP)** or **Cursor / VS Code (MCP)** tab into your tool's MCP config. As of v0.9.1 those tabs emit a config that uses the community [`mcp-remote`](https://www.npmjs.com/package/mcp-remote) package to call this plugin's HTTP MCP endpoint directly — no path to fill in, no `npm install`, no env vars. Paste, restart, done. Requires Node.js 22 LTS or later on the machine running Claude Desktop / Cursor: current `mcp-remote` depends on `undici` 7.30+, which needs Node.js 20.18.1 or newer, so it does not run on Node 18 (and Node 18 and 20 are end-of-life). Claude Code needs no Node at all: use the **Claude Code (CLI)** tab, which connects over HTTP directly.
>
> This folder is the **advanced fallback** for cases where `mcp-remote` doesn't fit:
>
> - The site you want to expose isn't reachable over the public internet from the machine running Claude Desktop / Cursor (air-gapped LAN, VPN-only, on-prem behind a corporate proxy).
> - You want to hand-modify the bridge logic before traffic hits the plugin (debugging, custom logging).
> - Your AI tool refuses to spawn `npx` and you need a fully pre-resolved local command.

## What this bridge does

A small Node.js stdio MCP server that forwards `tools/list` and every `tools/call` to the plugin's HTTP MCP endpoint (`POST /wp-json/ai-site-connector/v1/mcp`, or the pack's `mcp_endpoint`) via Basic Auth. The tool list comes from the site itself, so every tool the plugin offers (including safe content update and rollback) is available with its real schema. Functionally equivalent to `npx -y mcp-remote <url> --header Authorization:Basic ...`, but the source is in-tree so you can clone, modify, and run it locally. `npm test` runs the bridge contract test against a mock server.

If the site answers `tools/list` with something that is not a valid catalog (a maintenance or proxy HTML page, invalid JSON, or a result without a `tools` array), the bridge returns a short JSON-RPC error instead of an empty tool list, and does not echo the response body or your credentials. Non-2xx HTTP responses also return a concise error with the HTTP status, without copying the JSON response body. The JSON-RPC reply must use version `2.0`, identify the matching request, and contain exactly one result or error. Valid protocol errors with a null ID remain errors; extra error data is not copied into messages. A genuinely empty `tools` array is still reported as an empty catalog.

## Requirements

- Node.js 22 LTS or later recommended. This bridge has its own dependency range, separate from `mcp-remote`: `package.json` declares `engines.node` `>=18` because that is what `@modelcontextprotocol/sdk` declares, and the contract test passes on Node 18, 20, 22 and 24. Node 18 and 20 are end-of-life, so use a supported LTS.
- `@modelcontextprotocol/sdk` (installed via `npm install` in this directory)

`python3 bin/check-node-runtime.py --network` compares these requirements with the npm registry (for both `mcp-remote` and this bridge's SDK); CI runs only its offline fixture tests.

## Install

```bash
cd examples/mcp-server
npm install
```

## Configure

Set environment variables — the legacy shape:

```bash
export WORDPRESS_SITE_URL="https://example.com"
export WORDPRESS_USERNAME="ai-agent"
export WORDPRESS_APPLICATION_PASSWORD="XXXX XXXX XXXX XXXX XXXX XXXX"
```

Or point at a connection-pack JSON file:

```bash
export AI_SITE_CONNECTOR_PACK="/Users/you/secrets/ai-agent-pack.json"
```

(The pack JSON wins if set.)

## Run standalone (smoke test)

```bash
node index.mjs
```

The process will sit on stdin and emit nothing — that's correct. Pipe MCP JSON-RPC requests in on stdin to drive it manually.

## Wire into Claude Desktop (advanced — only if you really need the local bridge)

Add to `~/Library/Application Support/Claude/claude_desktop_config.json` (macOS) or `%APPDATA%\Claude\claude_desktop_config.json` (Windows). Replace the `args` path with the **actual absolute path on this machine** where you cloned the repo:

```json
{
  "mcpServers": {
    "example.com": {
      "command": "node",
      "args": ["/replace/with/absolute/path/to/ai-site-connector/examples/mcp-server/index.mjs"],
      "env": {
        "WORDPRESS_SITE_URL":             "https://example.com",
        "WORDPRESS_USERNAME":             "ai-agent",
        "WORDPRESS_APPLICATION_PASSWORD": "XXXX XXXX XXXX XXXX XXXX XXXX"
      }
    }
  }
}
```

Restart Claude Desktop. Every tool the site offers appears in the tool picker. The list comes from the site itself (`tools/list`), including `wp_update_content` / `wp_rollback_content` for safe edits.

For 99% of installs this is overkill — the `mcp-remote` config from the plugin's Credentials tab does the same job without the path edit.

## Wire into Cursor

`.cursor/mcp.json` in your project root, same shape as the Claude Desktop block above (same caveat about the absolute path).

## Tools

This server forwards every call to the PHP-side `AI_Site_Connector_MCP_Server` class. See [`includes/class-mcp-server.php`](../../includes/class-mcp-server.php) for the canonical tool descriptors. The two sides must stay in sync — add new tools in both places.

## `mcp-remote` (recommended) vs this bridge (advanced)

| Concern | `mcp-remote` from the plugin tab | This bundled bridge |
|---|---|---|
| Install steps | none — `npx -y` resolves it | clone repo + `npm install` in this folder |
| Path in config | none | absolute path to `index.mjs` |
| Outbound HTTP from operator's laptop | required to reach the site | also required (the bridge just relocates the HTTP call) |
| Modifiable / inspectable | no (community package) | yes (in-tree source) |
| Best for | 99% of installs | air-gapped via tunnel, debugging, hand-modified workflows |

## License

MIT, same as the parent plugin.
