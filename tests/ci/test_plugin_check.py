"""The baseline must block new errors, warnings and malformed reports."""
import importlib.util
import json
from pathlib import Path
import unittest

spec = importlib.util.spec_from_file_location('plugin_check', Path(__file__).resolve().parents[2] / 'bin/check-plugin-check.py')
check = importlib.util.module_from_spec(spec)
spec.loader.exec_module(check)


class PluginCheckTests(unittest.TestCase):
    def setUp(self):
        self.row = dict(type='ERROR', code='Example.Code', message='Assigned at line 12.', count=1, file='includes/example.php', reason='Existing debt')
        self.baseline = {'findings': [self.row]}

    def report(self, rows=None, file='includes/example.php'):
        return check.parse_report('FILE: ' + file + '\n' + json.dumps(rows or [self.row]))

    def test_existing_findings_and_line_movement_pass(self):
        row = dict(self.row, message='Assigned at line 100.')
        self.assertFalse(check.compare(self.report([row]), self.baseline)[0])

    def test_new_code_file_message_type_and_count_fail(self):
        for field, value in [('code', 'New.Code'), ('type', 'WARNING'), ('message', 'Different issue')]:
            with self.subTest(field=field):
                self.assertTrue(check.compare(self.report([dict(self.row, **{field: value})]), self.baseline)[0])
        self.assertTrue(check.compare(self.report(file='includes/new.php'), self.baseline)[0])
        self.assertTrue(check.compare(self.report([self.row, self.row]), self.baseline)[0])

    def test_empty_truncated_or_infrastructure_error_report_fails(self):
        for report in ['', 'FILE: includes/example.php', 'FILE: includes/example.php\n[', 'Error: MySQL unavailable', '[]']:
            with self.subTest(report=report), self.assertRaises(ValueError):
                check.parse_report(report)

    def test_removed_findings_pass_and_are_reported(self):
        report = check.parse_report('Success: Checks complete. No errors found.')
        added, removed = check.compare(report, self.baseline)
        self.assertFalse(added)
        self.assertEqual(sum(removed.values()), 1)
