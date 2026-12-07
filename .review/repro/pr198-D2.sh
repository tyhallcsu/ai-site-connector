#!/usr/bin/env bash
# pr198-D2: ingest.py's kept_star() defaults a missing star_round to the CURRENT
# round. The committed progress.json has no star_round on any item, so after the
# next round bump (round=3) every round-2 done item keeps its star forever:
# the new round's top 100 starts with ~91 already-done stars and only ~9 slots.
set -euo pipefail
REPO="$(cd "$(dirname "$0")/../.." && pwd)"
W="$(mktemp -d "${TMPDIR:-/tmp}/d2.XXXXXX")"
mkdir -p "$W/docs/development/dashboard"
python3 - "$REPO/progress.json" "$W/progress.json" <<'PY'
import json, sys
d = json.load(open(sys.argv[1]))
d["round"] = d.get("round", 1) + 1  # start the next round
json.dump(d, open(sys.argv[2], "w"), indent=2)
PY
cp "$REPO/docs/development/dashboard/ingest.py" "$W/docs/development/dashboard/"
python3 "$W/docs/development/dashboard/ingest.py" >/dev/null
python3 - "$W/progress.json" <<'PY'
import json, sys
d = json.load(open(sys.argv[1]))
b = d["backlog"]
stale = [i["id"] for i in b if i.get("star") and i.get("status") == "done"]
open_star = sum(1 for i in b if i.get("star") and i.get("status") != "done")
print(f"round {d['round']}: {len(stale)} done items from earlier rounds still starred; {open_star} open items starred")
sys.exit(1 if stale else 0)
PY
