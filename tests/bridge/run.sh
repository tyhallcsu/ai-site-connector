#!/usr/bin/env bash
# R15QA-03: run the stdio MCP bridge contract test against a reproducible
# dependency tree.
#
#   bash tests/bridge/run.sh            # locked: npm ci from tests/bridge/package-lock.json
#   bash tests/bridge/run.sh --latest   # drift canary: newest SDK that examples/mcp-server/package.json allows
#
# The bridge is copied to a scratch directory first, so no node_modules or
# lockfile is ever written into the shipped examples/mcp-server directory.
# Scratch root: ASC_BRIDGE_SCRATCH, else $RUNNER_TEMP, else ./.tmp.
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
mode="locked"
case "${1:-}" in
	"") ;;
	--latest) mode="latest" ;;
	*) echo "usage: bash tests/bridge/run.sh [--latest]" >&2; exit 2 ;;
esac

scratch_root="${ASC_BRIDGE_SCRATCH:-${RUNNER_TEMP:-$ROOT_DIR/.tmp}}"
work="$scratch_root/asc-bridge-$mode"
rm -rf "$work"
mkdir -p "$work"
# Absolute, so the node_modules symlink below resolves from inside $work.
work="$(cd "$work" && pwd)"
cp "$ROOT_DIR/examples/mcp-server/package.json" "$ROOT_DIR/examples/mcp-server/index.mjs" "$work/"
cp -R "$ROOT_DIR/examples/mcp-server/tests" "$work/tests"

if [ "$mode" = "locked" ]; then
	mkdir -p "$work/deps"
	cp "$ROOT_DIR/tests/bridge/package.json" "$ROOT_DIR/tests/bridge/package-lock.json" "$work/deps/"
	npm ci --prefix "$work/deps" --ignore-scripts --no-audit --no-fund
	ln -s "$work/deps/node_modules" "$work/node_modules"
else
	npm install --prefix "$work" --no-package-lock --ignore-scripts --no-audit --no-fund
fi

sdk_pkg="$work/node_modules/@modelcontextprotocol/sdk/package.json"
echo "bridge contract test ($mode): @modelcontextprotocol/sdk $(node -p 'require(process.argv[1]).version' "$sdk_pkg")"
npm test --prefix "$work"
