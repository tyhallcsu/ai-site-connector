#!/usr/bin/env bash
# D1: progress.json says "Round 2 complete: all 13 lanes merged" and marks #208 done,
# yet backlog items shipped by merged PRs (#208: COMPAT-06, SEC-28, API-29; #200: API-32)
# are still "running". Exits non-zero while any of them is not "done".
set -euo pipefail
python3 - <<'PY'
import json, sys
d = json.load(open("progress.json"))
want = {"COMPAT-06", "SEC-28", "API-29", "API-32"}
bad = [(x["id"], x.get("status")) for x in d["backlog"] if x.get("id") in want and x.get("status") != "done"]
if bad:
    print("FAIL: merged items not marked done:", bad); sys.exit(1)
print("ok")
PY
