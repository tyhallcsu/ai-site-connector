#!/usr/bin/env python3
"""Enforce per-class line-coverage floors from a PHPUnit Clover report (QA-30).

    bin/check-coverage.py CLOVER.xml [--floors tests/ci/coverage-floors.json]

Each plugin class lives in its own includes/ file, so floors are keyed by the
file path relative to the repository root. The floors file holds:

    {"total": 20.0, "files": {"includes/class-url-guard.php": 80.0},
     "unfloored": ["includes/class-new.php"]}

A listed file that is missing from the report, or below its floor, fails.
So does the total. A file in the report that is neither floored nor listed in
"unfloored" fails too (R14QA-03), so a new class cannot ship without a
decision about its floor; so does a file listed in both. Raise floors as tests
land; never lower one to pass CI.
"""
import argparse
import json
from pathlib import Path
import sys
import xml.etree.ElementTree as ET

ROOT = Path(__file__).resolve().parents[1]


def percent(covered, statements):
    return 100.0 if statements == 0 else 100.0 * covered / statements


def parse_clover(text, root=ROOT):
    """Return ({relative_path: (covered, statements)}, (covered, statements))."""
    tree = ET.fromstring(text)
    project = tree.find('project')
    if project is None:
        raise ValueError('Not a Clover report: no <project> element')
    files = {}
    for node in project.iter('file'):
        metrics = node.find('metrics')
        if metrics is None:
            raise ValueError(f"No <metrics> for {node.get('name')}")
        name = Path(node.get('name', ''))
        try:
            key = name.resolve().relative_to(root.resolve()).as_posix()
        except ValueError:
            key = name.as_posix()
        files[key] = (int(metrics.get('coveredstatements', 0)), int(metrics.get('statements', 0)))
    total = project.find('metrics')
    if total is None:
        raise ValueError('No project-level <metrics> in Clover report')
    return files, (int(total.get('coveredstatements', 0)), int(total.get('statements', 0)))


def check(files, total, floors):
    failures = []
    total_floor = float(floors.get('total', 0))
    total_pct = percent(*total)
    if total_pct + 1e-9 < total_floor:
        failures.append(f'total line coverage {total_pct:.2f}% is below the {total_floor:.2f}% floor')
    for path, floor in sorted(floors.get('files', {}).items()):
        if path not in files:
            failures.append(f'{path}: not in the coverage report (floor {float(floor):.2f}%)')
            continue
        pct = percent(*files[path])
        if pct + 1e-9 < float(floor):
            failures.append(f'{path}: {pct:.2f}% is below its {float(floor):.2f}% floor')
    floored = set(floors.get('files', {}))
    unfloored = set(floors.get('unfloored', []))
    for path in sorted(floored & unfloored):
        failures.append(f'{path}: listed in both "files" and "unfloored"; remove it from "unfloored"')
    for path in sorted(set(files) - floored - unfloored):
        pct = percent(*files[path])
        failures.append(
            f'{path}: {pct:.2f}% has no coverage floor; add it to "files" in '
            f'tests/ci/coverage-floors.json (at or just below {pct:.2f}%) or to "unfloored"'
        )
    return failures


def main(argv=None):
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument('clover')
    parser.add_argument('--floors', default=str(ROOT / 'tests/ci/coverage-floors.json'))
    args = parser.parse_args(argv)
    files, total = parse_clover(Path(args.clover).read_text())
    floors = json.loads(Path(args.floors).read_text())
    for path in sorted(files):
        covered, statements = files[path]
        print(f'{percent(covered, statements):6.2f}%  {covered:5d}/{statements:<5d}  {path}')
    print(f'{percent(*total):6.2f}%  {total[0]:5d}/{total[1]:<5d}  TOTAL')
    failures = check(files, total, floors)
    for failure in failures:
        print(f'COVERAGE FLOOR: {failure}', file=sys.stderr)
    return 1 if failures else 0


if __name__ == '__main__':
    sys.exit(main())
