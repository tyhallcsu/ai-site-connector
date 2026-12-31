"""Offline consistency checks for the status record: progress.json, the dashboard and handoff.md.

A PR recorded as merged in one place must not be listed as open or blocked in another. The checks
read only the record itself, not git history, so a later merge cannot turn CI red.
"""

import html
import json
from pathlib import Path
import re
import unittest


ROOT = Path(__file__).resolve().parents[2]
RECORD = json.loads((ROOT / "progress.json").read_text(encoding="utf-8"))
PAGE = (ROOT / "docs/development/dashboard/index.html").read_text(encoding="utf-8")
HANDOFF = (ROOT / "handoff.md").read_text(encoding="utf-8")
FINISHED = ("merged", "done")


def merged_prs():
    """PRs the record gives a merge commit for."""
    found = {r["pr"] for r in RECORD["roadmap"] if r.get("pr") and r.get("sha")}
    for lane in RECORD["lanes"]:
        found.update(int(n) for n in re.findall(r"PR #(\d+) merged", lane.get("result", "")))
    return found


def newest_handoff_block():
    return re.split(r"^## ", HANDOFF.split("<!-- autonomous-run:start -->", 1)[1], flags=re.M)[1]


def listed_open(text):
    """PR numbers the text calls open, including ranges such as '#1-#3 are open'."""
    found = set()
    for first, last in re.findall(r"#(\d+)(?:-#(\d+))? (?:is|are) (?:open|blocked)", text):
        found.update(range(int(first), int(last or first) + 1))
    return found


class StatusRecordTest(unittest.TestCase):
    def test_roadmap_does_not_list_merged_prs_as_open(self):
        merged = merged_prs()
        stale = [r["id"] for r in RECORD["roadmap"] if r.get("pr") in merged and r["status"] not in FINISHED]
        self.assertEqual([], stale)

    def test_state_does_not_call_merged_prs_open(self):
        self.assertEqual(set(), listed_open(RECORD["state"]) & merged_prs())

    def test_state_does_not_call_finished_items_proposed(self):
        finished = {r["id"] for r in RECORD["roadmap"] if r["status"] in FINISHED}
        for clause in re.findall(r"[^.]*\bstays? proposed", RECORD["state"]):
            self.assertEqual(set(), set(re.findall(r"[A-Z0-9]+-[A-Z0-9]+", clause)) & finished)

    def test_newest_handoff_block_does_not_list_merged_prs_as_open(self):
        block = newest_handoff_block()
        open_list = re.search(r"^- \*\*Open:\*\*(.*?)(?=^- |\Z)", block, re.M | re.S)
        listed = {int(n) for n in re.findall(r"#(\d+)", open_list[1])} if open_list else set()
        self.assertEqual(set(), (listed | listed_open(block)) & merged_prs())

    def test_dashboard_matches_the_record(self):
        self.assertIn(f"<h1>{html.escape(RECORD['headline'])}</h1>", PAGE)
        self.assertIn(html.escape(RECORD["state"]), PAGE)
        rows = re.findall(r'<tr><td class="id"><b>(.*?)</b></td>.*?<span class="chip ">\S+ (.*?)</span></td></tr>', PAGE)
        expected = [(html.escape(r["id"]), r["status"]) for r in RECORD["roadmap"]]
        self.assertEqual(sorted(expected), sorted(rows))  # the page groups rows by area


if __name__ == "__main__":
    unittest.main()
