#!/usr/bin/env bash
# pr198-D1: dashboard "starred items done" counts ALL done items (191) against the
# 100 starred, so the headline reads 191 / 100 and the meter is 191% wide.
# ingest.py now un-stars done items, so the numerator can never be starred.
set -euo pipefail
REPO="$(cd "$(dirname "$0")/../.." && pwd)"
W="$(mktemp -d "${TMPDIR:-/tmp}/d1.XXXXXX")"
mkdir -p "$W/docs/development/dashboard"
cp "$REPO/progress.json" "$W/progress.json"
cp "$REPO/docs/development/dashboard/ingest.py" "$REPO/docs/development/dashboard/build.py" "$W/docs/development/dashboard/"
python3 "$W/docs/development/dashboard/ingest.py" >/dev/null
python3 "$W/docs/development/dashboard/build.py" >/dev/null
for f in "$REPO/docs/development/dashboard/index.html" "$W/docs/development/dashboard/index.html"; do
python3 - "$f" <<'PY'
import re, sys
h = open(sys.argv[1], encoding="utf-8").read()
m = re.search(r'starred items done</div>\s*<div class="big">(\d+)<small> / (\d+)</small>.*?width:(\d+)%', h, re.S)
done, stars, pct = map(int, m.groups())
print(f"{sys.argv[1]}: {done} / {stars}, meter {pct}%")
sys.exit(1 if done > stars or pct > 100 else 0)
PY
done
