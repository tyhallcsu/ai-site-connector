"""Regression coverage for the per-class coverage floor gate (QA-30)."""

import importlib.util
import json
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest


ROOT = Path(__file__).resolve().parents[2]
SCRIPT = ROOT / "bin/check-coverage.py"
spec = importlib.util.spec_from_file_location("check_coverage", SCRIPT)
check_coverage = importlib.util.module_from_spec(spec)
spec.loader.exec_module(check_coverage)


def clover(files):
    rows = "".join(
        f'<file name="{ROOT / path}"><class name="X"><metrics statements="{s}" coveredstatements="{c}"/></class>'
        f'<metrics statements="{s}" coveredstatements="{c}"/></file>'
        for path, (c, s) in files.items()
    )
    covered = sum(c for c, _ in files.values())
    statements = sum(s for _, s in files.values())
    return (f'<?xml version="1.0"?><coverage><project>{rows}'
            f'<metrics files="{len(files)}" statements="{statements}" coveredstatements="{covered}"/>'
            f'</project></coverage>')


REPORT = {
    "includes/class-url-guard.php": (80, 100),
    "includes/class-wp-cli.php": (0, 400),
}


class CheckCoverageTest(unittest.TestCase):
    def run_gate(self, floors, report=REPORT):
        with tempfile.TemporaryDirectory() as temp:
            report_path = Path(temp) / "clover.xml"
            floors_path = Path(temp) / "floors.json"
            report_path.write_text(clover(report))
            floors_path.write_text(json.dumps(floors))
            return subprocess.run(
                [sys.executable, "-B", str(SCRIPT), str(report_path), "--floors", str(floors_path)],
                text=True, capture_output=True,
            )

    def test_paths_are_relative_to_the_repository(self):
        files, total = check_coverage.parse_clover(clover(REPORT))
        self.assertEqual((80, 100), files["includes/class-url-guard.php"])
        self.assertEqual((80, 500), total)

    def test_floors_met_passes(self):
        result = self.run_gate({
            "total": 16,
            "files": {"includes/class-url-guard.php": 80},
            "unfloored": ["includes/class-wp-cli.php"],
        })
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertIn("80.00%", result.stdout)

    def test_reported_file_without_floor_or_unfloored_entry_fails(self):
        # R14QA-03: a new includes/ class must not pass the gate unlisted.
        result = self.run_gate({"files": {"includes/class-url-guard.php": 80}})
        self.assertEqual(1, result.returncode)
        self.assertIn("includes/class-wp-cli.php: 0.00% has no coverage floor", result.stderr)
        self.assertNotIn("includes/class-url-guard.php: 80.00% has no coverage floor", result.stderr)

    def test_file_both_floored_and_unfloored_fails(self):
        result = self.run_gate({
            "files": {"includes/class-url-guard.php": 80},
            "unfloored": ["includes/class-url-guard.php", "includes/class-wp-cli.php"],
        })
        self.assertEqual(1, result.returncode)
        self.assertIn('includes/class-url-guard.php: listed in both "files" and "unfloored"', result.stderr)

    def test_class_below_floor_fails(self):
        result = self.run_gate({"files": {"includes/class-url-guard.php": 80.5}})
        self.assertEqual(1, result.returncode)
        self.assertIn("includes/class-url-guard.php: 80.00% is below its 80.50% floor", result.stderr)

    def test_total_below_floor_fails(self):
        result = self.run_gate({"total": 17})
        self.assertEqual(1, result.returncode)
        self.assertIn("total line coverage 16.00%", result.stderr)

    def test_listed_class_missing_from_report_fails(self):
        result = self.run_gate({"files": {"includes/class-removed.php": 10}})
        self.assertEqual(1, result.returncode)
        self.assertIn("includes/class-removed.php: not in the coverage report", result.stderr)

    def test_committed_floors_name_existing_files(self):
        floors = json.loads((ROOT / "tests/ci/coverage-floors.json").read_text())
        self.assertGreater(float(floors["total"]), 0)
        self.assertTrue(floors["files"])
        for path, floor in floors["files"].items():
            with self.subTest(path=path):
                self.assertTrue((ROOT / path).is_file())
                self.assertTrue(0 < float(floor) <= 100)

    def test_every_covered_file_has_a_floor_or_is_listed_as_unfloored(self):
        # Mirrors the <coverage><include> list in tests/phpunit/phpunit.xml (R14QA-03).
        floors = json.loads((ROOT / "tests/ci/coverage-floors.json").read_text())
        covered = {path.relative_to(ROOT).as_posix() for path in (ROOT / "includes").rglob("*.php")}
        covered |= {"ai-site-connector.php", "uninstall.php"}
        floored = set(floors["files"])
        unfloored = set(floors.get("unfloored", []))
        self.assertIn("includes/mcp/class-mcp-completions.php", floored)
        self.assertEqual(set(), floored & unfloored, "floored files must leave unfloored")
        self.assertEqual(set(), covered - floored - unfloored, "add a floor or an unfloored entry")
        for path in unfloored:
            with self.subTest(path=path):
                self.assertTrue((ROOT / path).is_file())


if __name__ == "__main__":
    unittest.main()
