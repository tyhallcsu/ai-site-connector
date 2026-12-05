#!/usr/bin/env python3
"""Merge review-lane reports into progress.json and star the top 100.

Usage: python3 docs/development/dashboard/ingest.py REPORT.txt [REPORT.txt ...]
Each report holds a "SUMMARY:" line and a ```json array of items.
Existing item status (picked/running/done) is preserved across re-ingests.
Score = severity weight + 6*value - effort cost; top 100 by score get a star.
"""
import json
import pathlib
import re
import sys

ROOT = pathlib.Path(__file__).resolve().parents[3]
P = ROOT / "progress.json"
SEV = {"P0": 40, "P1": 30, "P2": 15, "P3": 5}
EFF = {"S": 0, "M": 5, "L": 12}

data = json.loads(P.read_text())
old = {i["id"]: i for i in data.get("backlog", [])}
items = dict(old)
for path in sys.argv[1:]:
    text = pathlib.Path(path).read_text()
    m = re.search(r"```json\s*(\[.*?\])\s*```", text, re.S)
    if not m:
        print(f"no json in {path}", file=sys.stderr)
        continue
    for it in json.loads(m.group(1)):
        prev = old.get(it["id"], {})
        it["status"] = prev.get("status", "proposed")
        items[it["id"]] = it
    s = re.search(r"SUMMARY:\s*(.+?)(?:\n\s*\n|\n\d\.|\n```)", text, re.S)
    lane = re.sub(r"-\d+$", "", next(iter(json.loads(m.group(1))))["id"])
    if s:
        data.setdefault("review_summaries", {})[lane] = " ".join(s.group(1).split())


def score(i):
    return SEV.get(i.get("severity"), 0) + 6 * int(i.get("value", 0)) - EFF.get(i.get("effort"), 5)


ranked = sorted(items.values(), key=lambda i: (-score(i), i["id"]))
for n, i in enumerate(ranked, 1):
    i["rank"] = n
    i["score"] = score(i)
    i["star"] = n <= 100
data["backlog"] = ranked
P.write_text(json.dumps(data, indent=2, ensure_ascii=False) + "\n")
print(f"{len(ranked)} items, {sum(i['star'] for i in ranked)} starred")
