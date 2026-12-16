#!/usr/bin/env python3
"""Merge review-lane reports into progress.json and star the top 100.

Usage: python3 docs/development/dashboard/ingest.py REPORT.txt [REPORT.txt ...]
Each report holds a "SUMMARY:" line and a ```json array of items.
Existing item status (picked/running/done) is preserved across re-ingests.
Score = severity weight + 6*value - effort cost; top 100 by score get a star.
Done items starred in the current round keep their star (and take a slot),
so the dashboard's starred-done meter stays within its own set.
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
    s = re.search(r"SUMMARY:\s*(.+?)```json", text, re.S)
    lane = re.sub(r"-\d+$", "", next(iter(json.loads(m.group(1))))["id"])
    if s:
        data.setdefault("review_summaries", {})[lane] = " ".join(s.group(1).split())[:1200]


def score(i):
    return SEV.get(i.get("severity"), 0) + 6 * int(i.get("value", 0)) - EFF.get(i.get("effort"), 5)


dups = data.get("duplicates", {})  # {"dup_id": "kept_id"}
for dup, kept in dups.items():
    if dup in items:
        items[dup]["status"] = "duplicate"
        if not items[dup].get("why", "").startswith("Duplicate"):
            items[dup]["why"] = f"Duplicate of {kept}. " + items[dup].get("why", "")
ROUND = data.get("round", 1)
for i in items.values():
    i.setdefault("round", ROUND)
DONE = ("done", "merged")  # "merged" = shipped via a roadmap PR
CLOSED = ("duplicate",) + DONE
live = sorted((i for i in items.values() if i.get("status") not in CLOSED),
              key=lambda i: (-score(i), i["id"]))
done = sorted((i for i in items.values() if i.get("status") in DONE), key=lambda i: i["id"])
ranked = live + done + [i for i in items.values() if i.get("status") == "duplicate"]


def kept_star(i):
    """A done item keeps its star for the round it was starred in, so the
    "starred items done" meter counts done items against the same set.
    A star with no recorded star_round can't be proven current, so it
    is not sticky (otherwise a round bump would keep every old star)."""
    prev = old.get(i["id"], {})
    return i.get("status") in DONE and prev.get("star") and prev.get("star_round") == ROUND


sticky = {i["id"] for i in done if kept_star(i)}
slots = max(0, 100 - len(sticky))
for n, i in enumerate(ranked, 1):
    i["rank"] = n if i.get("status") not in CLOSED else ""
    i["score"] = score(i)
    i["star"] = i["id"] in sticky or (i.get("status") not in CLOSED and n <= slots)
    if i["star"]:
        i["star_round"] = ROUND  # sticky stars are by definition from this round
    else:
        i.pop("star_round", None)
data["backlog"] = ranked
P.write_text(json.dumps(data, indent=2, ensure_ascii=False) + "\n")
print(f"{len(ranked)} items, {sum(i['star'] for i in ranked)} starred")
