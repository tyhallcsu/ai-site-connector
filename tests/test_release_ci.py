"""Offline regression checks for the release CI polling gate (QA-27)."""

import importlib.util
from pathlib import Path
import unittest
from unittest.mock import patch


SPEC = importlib.util.spec_from_file_location(
    "release_ci", Path(__file__).resolve().parents[1] / "bin/wait-for-release-ci.py"
)
CI = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(CI)


class ReleaseCiTest(unittest.TestCase):
    def run_record(self, **changes):
        record = dict(id=42, head_sha="abc123", head_branch="main", event="push",
                      run_number=7, run_attempt=1, status="completed", conclusion="success")
        record.update(changes)
        return record

    def jobs(self):
        return [dict(name=name, status="completed", conclusion="success") for name in CI.REQUIRED_JOBS]

    def test_pending_run_is_polled_until_success(self):
        with patch.object(CI, "inspect_ci", side_effect=[(False, "queued"), (False, "in_progress"), (True, "success")]) as inspect:
            with patch.object(CI.time, "sleep") as sleep:
                CI.wait_for_ci("example/plugin", "abc123", 60, 5)
        self.assertEqual(3, inspect.call_count)
        self.assertEqual(2, sleep.call_count)

    def test_absent_run_waits_but_times_out(self):
        with patch.object(CI, "api_pages", return_value=[{"workflow_runs": []}]):
            with patch.object(CI.time, "monotonic", side_effect=[0, 30]):
                with self.assertRaisesRegex(RuntimeError, "Timed out"):
                    CI.wait_for_ci("example/plugin", "abc123", 30, 5)

    def test_running_run_does_not_fail(self):
        with patch.object(CI, "api_pages", return_value=[{"workflow_runs": [self.run_record(status="in_progress", conclusion=None)]}]):
            self.assertFalse(CI.inspect_ci("example/plugin", "abc123")[0])

    def test_completed_failure_fails_without_sleep(self):
        with patch.object(CI, "api_pages", return_value=[{"workflow_runs": [self.run_record(conclusion="failure")]}]):
            with patch.object(CI.time, "sleep") as sleep:
                with self.assertRaisesRegex(RuntimeError, "finished with failure"):
                    CI.wait_for_ci("example/plugin", "abc123", 60, 5)
        sleep.assert_not_called()

    def test_all_pages_and_required_jobs_must_succeed(self):
        responses = [[{"workflow_runs": [self.run_record()]}], [{"jobs": self.jobs()}, {"jobs": [dict(name="PHP 8.5 syntax", status="completed", conclusion="failure")]}]]
        with patch.object(CI, "api_pages", side_effect=responses):
            with self.assertRaisesRegex(RuntimeError, "PHP 8.5 syntax"):
                CI.inspect_ci("example/plugin", "abc123")

    def test_missing_or_skipped_gate_is_rejected(self):
        for jobs in (self.jobs()[1:], [dict(job, conclusion="skipped") for job in self.jobs()]):
            with self.subTest(jobs=jobs):
                with patch.object(CI, "api_pages", side_effect=[[{"workflow_runs": [self.run_record()]}], [{"jobs": jobs}]]):
                    with self.assertRaisesRegex(RuntimeError, "CI gate"):
                        CI.inspect_ci("example/plugin", "abc123")

    def test_latest_ci_run_and_all_jobs_pass(self):
        runs = [self.run_record(run_number=6, conclusion="failure"), self.run_record()]
        with patch.object(CI, "api_pages", side_effect=[[{"workflow_runs": runs}], [{"jobs": self.jobs()}]]) as api:
            self.assertTrue(CI.inspect_ci("example/plugin", "abc123")[0])
        self.assertIn("actions/workflows/ci.yml/runs?head_sha=abc123&branch=main&event=push", api.call_args_list[0].args[0])

    def test_other_commit_or_pull_request_cannot_satisfy_gate(self):
        runs = [self.run_record(head_sha="wrong"), self.run_record(event="pull_request"), self.run_record(head_branch="feature")]
        with patch.object(CI, "api_pages", return_value=[{"workflow_runs": runs}]):
            self.assertFalse(CI.inspect_ci("example/plugin", "abc123")[0])


if __name__ == "__main__":
    unittest.main()
