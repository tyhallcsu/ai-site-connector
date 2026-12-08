"""CI workflow policy: concurrency, dependency audits, coverage gate.

Covers QA-33 (cancel superseded PR runs), QA-29 (composer + bridge npm
audits) and QA-30 (coverage floors job gated by ci-gate).
"""

from pathlib import Path
import unittest

import yaml


ROOT = Path(__file__).resolve().parents[2]


def load_workflow():
    return yaml.safe_load((ROOT / ".github/workflows/ci.yml").read_text())


def step_runs(job):
    return "\n".join(str(step.get("run", "")) for step in job["steps"])


class CiWorkflowTest(unittest.TestCase):
    def setUp(self):
        self.workflow = load_workflow()
        self.jobs = self.workflow["jobs"]

    def test_superseded_pull_request_runs_are_cancelled_but_main_is_not(self):
        concurrency = self.workflow.get("concurrency")
        self.assertIsInstance(concurrency, dict, "workflow-level concurrency block")
        self.assertIn("github.event.pull_request.number", concurrency["group"])
        self.assertIn("github.ref", concurrency["group"])
        self.assertEqual("${{ github.event_name == 'pull_request' }}", concurrency["cancel-in-progress"])

    def test_composer_dependencies_are_audited(self):
        self.assertRegex(step_runs(self.jobs["coding-standards"]), r"(?m)^composer audit\b")

    def test_shipped_mcp_bridge_dependencies_are_audited(self):
        runs = step_runs(self.jobs["assets"])
        self.assertIn("cp examples/mcp-server/package.json", runs)
        self.assertIn("--package-lock-only", runs)
        self.assertRegex(runs, r"npm audit [^\n]*--omit=dev[^\n]*--audit-level=")
        self.assertNotIn("npm install --prefix examples/mcp-server --package-lock-only", runs,
                         "audit must not write a lockfile into the shipped directory")

    def test_coverage_job_enforces_floors(self):
        job = self.jobs["coverage"]
        setup = next(step for step in job["steps"] if "setup-php" in str(step.get("uses", "")))
        self.assertEqual("pcov", setup["with"]["coverage"])
        runs = step_runs(job)
        self.assertIn("--coverage-clover /tmp/asc-clover.xml", runs)
        self.assertIn("bin/check-coverage.py /tmp/asc-clover.xml", runs)

    def test_ci_gate_needs_every_other_job(self):
        needs = set(self.jobs["ci-gate"]["needs"])
        self.assertEqual(set(self.jobs) - {"ci-gate"}, needs)


if __name__ == "__main__":
    unittest.main()
