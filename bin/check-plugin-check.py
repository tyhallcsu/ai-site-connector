#!/usr/bin/env python3
"""Block new Plugin Check findings against a bounded, file-specific baseline."""
import argparse
from collections import Counter
import html
import json
import os
from pathlib import Path
import re


def identity(file, finding):
    if finding['type'] not in ('ERROR', 'WARNING'):
        raise ValueError('Unexpected finding type')
    # PCP embeds source line numbers in messages; source movement is not debt.
    message = re.sub(r'\bline \d+\b', 'line <n>', html.unescape(finding['message']))
    return (file, finding['type'], finding['code'], message)


def parse_report(text):
    findings = Counter()
    file = None
    complete = False
    for line in text.splitlines():
        line = line.strip()
        if not line:
            continue
        if line.startswith('FILE: ') and file is None:
            file = line[6:]
            if file.startswith('/') or '..' in Path(file).parts:
                raise ValueError('Report paths must be relative to the plugin')
        elif line.startswith('[') and file:
            rows = json.loads(line)
            if not isinstance(rows, list) or not rows:
                raise ValueError('Expected a nonempty findings array')
            for finding in rows:
                findings[identity(file, finding)] += 1
            file = None
            complete = True
        elif line == 'Success: Checks complete. No errors found.' and not complete and file is None:
            complete = True
        else:
            raise ValueError(f'Unexpected or incomplete report content: {line}')
    if not complete or file is not None:
        raise ValueError('Plugin Check report is missing or incomplete')
    return findings


def compare(report, baseline):
    allowed = Counter()
    for row in baseline['findings']:
        key = identity(row['file'], row)
        if key in allowed or not isinstance(row['count'], int) or row['count'] < 1 or not row['reason']:
            raise ValueError('Invalid or duplicate baseline entry')
        allowed[key] = row['count']
    return report - allowed, allowed - report


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('report', type=Path)
    parser.add_argument('--baseline', type=Path, default=Path('tests/ci/plugin-check-baseline.json'))
    args = parser.parse_args()
    findings = parse_report(args.report.read_text())
    added, removed = compare(findings, json.loads(args.baseline.read_text()))
    totals = Counter()
    for key, count in findings.items():
        totals[key[1]] += count
    lines = ['## WordPress.org Plugin Check', '',
             f"Errors: {totals['ERROR']}; warnings: {totals['WARNING']}; new findings: {sum(added.values())}.",
             'Existing baseline entries are technical debt, not WordPress.org approval.', '']
    for label, rows in [('NEW (blocking)', added), ('Resolved baseline debt (remove when reviewed)', removed)]:
        for (file, kind, code, message), count in sorted(rows.items()):
            lines.append(f'- {label}: {file}: {kind} {code} x{count}: {message}')
    output = '\n'.join(lines) + '\n'
    print(output)
    if os.environ.get('GITHUB_STEP_SUMMARY'):
        with open(os.environ['GITHUB_STEP_SUMMARY'], 'a') as summary:
            summary.write(output)
    return bool(added)


if __name__ == '__main__':
    try:
        raise SystemExit(main())
    except (OSError, ValueError, KeyError, TypeError) as error:
        raise SystemExit(f'Plugin Check baseline failed closed: {error}')
