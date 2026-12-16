#!/usr/bin/env bash
# D1: round 9 is reported done (headline, handoff, roadmap all "merged"), but the
# 11 round-9 backlog entries in progress.json are still "running", so the dashboard
# shows "11 running" and starred-done stays at 74 (not counting round 9).
set -u
cd "$(git rev-parse --show-toplevel)"
python3 - <<'PY'
import json, sys
d = json.load(open("progress.json"))
road = {r["id"]: r for r in d["roadmap"]}
bad = [b["id"] for b in d["backlog"]
       if b.get("round") == 9 and b.get("status") != "merged"
       and road.get(b["id"], {}).get("status") == "merged"]
html = open("docs/development/dashboard/index.html", encoding="utf-8").read()
stale_html = "🔄 11 running" in html
if bad or stale_html:
    print("FAIL: backlog round-9 items not merged though roadmap says merged:", bad)
    print("FAIL: dashboard shows running KPI:", stale_html)
    sys.exit(1)
print("OK")
PY
