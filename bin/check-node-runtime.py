#!/usr/bin/env python3
"""Node.js runtime drift check (#560).

The Claude Desktop and Cursor / VS Code connection snippets run
`npx -y mcp-remote`, so the Node.js version the plugin documents for them has
to satisfy mcp-remote's own engines field (when it declares one) and the
engines field of its undici dependency. The in-tree
stdio bridge (examples/mcp-server) is checked separately: its engines field
must not be lower than the MCP SDK's. Claude Code uses the HTTP transport
directly and needs no Node at all, so it is not checked here.

    python3 bin/check-node-runtime.py --registry-json FILE   # offline, recorded facts
    python3 bin/check-node-runtime.py --network              # ask the npm registry (npm view)

Without either option the script refuses to run, so CI never calls the
network by accident. The offline logic is covered by
tests/ci/test_check_node_runtime.py.

Exit codes: 0 consistent, 1 drift found, 2 usage or input error.
"""

import argparse
import json
from pathlib import Path
import re
import subprocess
import sys


ROOT = Path(__file__).resolve().parents[1]

# Files whose desktop setup copy names the minimum Node.js runtime.
DOCUMENTS = (
    "README.md",
    "includes/class-connection-formats.php",
    "includes/admin/class-admin-docs.php",
    "examples/mcp-server/README.md",
)
RUNTIME_RE = re.compile(r"Node\.js (\d+) LTS or later")
VERSION_RE = re.compile(r"^v?(\d+)(?:\.(\d+|x|\*))?(?:\.(\d+|x|\*))?$")


def _version(text):
    match = VERSION_RE.match(text.strip())
    if not match:
        raise ValueError(f"unparseable version: {text!r}")
    parts = [match.group(i) for i in (1, 2, 3)]
    return tuple(int(p) if p and p.isdigit() else 0 for p in parts)


def lower_bound(spec):
    """Lowest Node.js version an npm engines range admits, as (major, minor, patch).

    Supports the forms engines fields use: >=X, >X, ^X, ~X, X, X.x, space
    separated (AND) comparators and || alternatives. Anything without a lower
    bound (an empty range, *, a bare <X) is an error, never a pass.
    """
    alternatives = [alt.strip() for alt in str(spec).split("||")]
    bounds = []
    for alt in alternatives:
        alt = re.sub(r"(>=|<=|>|<|\^|~|=)\s+", r"\1", alt)
        lows = []
        for token in alt.split():
            if token.startswith(("<", "<=")):
                continue
            for prefix in (">=", ">", "^", "~", "="):
                if token.startswith(prefix):
                    token = token[len(prefix):]
                    break
            lows.append(_version(token))
        if not lows:
            raise ValueError(f"no lower bound in engines range {spec!r}")
        bounds.append(max(lows))
    return min(bounds)


def fmt(version):
    return ".".join(str(p) for p in version)


def read_documents(root):
    return {name: (Path(root) / name).read_text(encoding="utf-8") for name in DOCUMENTS}


def documented_major(documents):
    """The single Node.js major named as 'Node.js N LTS or later' across the copy."""
    found = {}
    for name, text in documents.items():
        for major in RUNTIME_RE.findall(text):
            found.setdefault(int(major), []).append(name)
    if not found:
        raise ValueError("no 'Node.js N LTS or later' runtime found in " + ", ".join(documents))
    if len(found) > 1:
        raise ValueError("the documented runtime differs between files: " + json.dumps(found, sort_keys=True))
    return next(iter(found))


def bridge_engines(root):
    package = json.loads((Path(root) / "examples/mcp-server/package.json").read_text(encoding="utf-8"))
    return package["engines"]["node"]


def evaluate(facts, documented, bridge_range):
    """Return a list of drift messages; empty when the documentation holds."""
    errors = []
    remote = facts["mcp_remote"]
    files = "; update " + ", ".join(DOCUMENTS)
    if "engines" not in remote:
        raise ValueError("facts have no mcp_remote.engines (record null when mcp-remote declares none)")
    if remote["engines"]:
        own = lower_bound(remote["engines"])
        if (documented, 0, 0) < own:
            errors.append(
                f"desktop setup copy says Node.js {documented} LTS or later, but mcp-remote {remote['version']} "
                f"declares engines.node {remote['engines']!r}, which needs Node.js {fmt(own)} or later" + files
            )
    engines = facts.get("undici_engines") or []
    if not engines:
        errors.append(f"no undici engines found for mcp-remote {remote['version']} (undici {remote['undici_range']})")
    else:
        required = max(lower_bound(e) for e in engines)
        if (documented, 0, 0) < required:
            errors.append(
                f"desktop setup copy says Node.js {documented} LTS or later, but mcp-remote {remote['version']} "
                f"depends on undici {remote['undici_range']}, which needs Node.js {fmt(required)} or later" + files
            )
    sdk = facts["sdk"]
    sdk_low = lower_bound(sdk["engines"])
    if lower_bound(bridge_range) < sdk_low:
        errors.append(
            f"examples/mcp-server/package.json engines.node is {bridge_range!r}, but @modelcontextprotocol/sdk "
            f"{sdk['version']} (range {sdk['range']}) needs Node.js {fmt(sdk_low)} or later"
        )
    return errors


def _npm_view(*args):
    out = subprocess.run(["npm", "view", *args, "--json"], check=True, capture_output=True, text=True).stdout
    return json.loads(out) if out.strip() else None


def _as_list(value):
    if value is None:
        return []
    return value if isinstance(value, list) else [value]


def registry_facts(root):
    """Network: the current npm registry metadata the documentation depends on."""
    remote_version = _npm_view("mcp-remote", "version")
    undici_range = _npm_view(f"mcp-remote@{remote_version}", "dependencies.undici")
    remote_engines = _npm_view(f"mcp-remote@{remote_version}", "engines.node")
    engines = []
    for row in _as_list(_npm_view(f"undici@{undici_range}", "engines.node")):
        engines.append(row["engines.node"] if isinstance(row, dict) else row)
    package = json.loads((Path(root) / "examples/mcp-server/package.json").read_text(encoding="utf-8"))
    sdk_range = package["dependencies"]["@modelcontextprotocol/sdk"]
    rows = _as_list(_npm_view(f"@modelcontextprotocol/sdk@{sdk_range}", "version"))
    sdk_version = rows[-1]
    sdk_engines = _npm_view(f"@modelcontextprotocol/sdk@{sdk_version}", "engines.node")
    return {
        "mcp_remote": {"version": remote_version, "undici_range": undici_range, "engines": remote_engines},
        "undici_engines": [e for e in engines if e],
        "sdk": {"range": sdk_range, "version": sdk_version, "engines": sdk_engines},
    }


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__.split("\n\n")[0])
    source = parser.add_mutually_exclusive_group()
    source.add_argument("--registry-json", help="recorded registry facts (offline)")
    source.add_argument("--network", action="store_true", help="query the npm registry with npm view")
    parser.add_argument("--root", default=str(ROOT), help=argparse.SUPPRESS)
    args = parser.parse_args(argv)
    if not args.registry_json and not args.network:
        print("check-node-runtime: pass --registry-json FILE (offline) or --network (npm registry)", file=sys.stderr)
        return 2
    try:
        if args.network:
            facts = registry_facts(args.root)
        else:
            facts = json.loads(Path(args.registry_json).read_text(encoding="utf-8"))
        documented = documented_major(read_documents(args.root))
        bridge = bridge_engines(args.root)
        errors = evaluate(facts, documented, bridge)
    except (OSError, ValueError, KeyError, subprocess.CalledProcessError) as error:
        print(f"check-node-runtime: {error}", file=sys.stderr)
        return 2
    print(json.dumps({"documented": f"Node.js {documented} LTS or later", "bridge_engines": bridge, **facts}, indent=2))
    if errors:
        for message in errors:
            print("DRIFT: " + message)
        return 1
    print("OK: documented Node.js runtime satisfies mcp-remote's and its undici dependency's engines; bridge engines match the MCP SDK")
    return 0


if __name__ == "__main__":
    sys.exit(main())
