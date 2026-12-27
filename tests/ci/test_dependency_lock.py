"""R5-04: reproducible dev dependencies in PR/main CI, drift caught off-path.

PR and main CI install the committed composer.lock (resolved for the
minimum supported PHP), and a weekly workflow runs PHPStan and Plugin Check
with the latest dependencies and files an issue when they fail.
"""

from pathlib import Path
import json
import re
import subprocess
import unittest

import yaml


ROOT = Path(__file__).resolve().parents[2]


def load_yaml(relative):
    data = yaml.safe_load((ROOT / relative).read_text())
    # PyYAML (YAML 1.1) parses the bare key "on" as boolean True.
    if isinstance(data, dict) and True in data and "on" not in data:
        data["on"] = data.pop(True)
    return data


def step_runs(job):
    return "\n".join(str(step.get("run", "")) for step in job["steps"])


class ComposerLockTest(unittest.TestCase):
    def setUp(self):
        self.composer = json.loads((ROOT / "composer.json").read_text())

    def test_lock_file_exists_and_is_not_gitignored(self):
        self.assertTrue((ROOT / "composer.lock").is_file(), "composer.lock must be committed")
        ignored = subprocess.run(
            ["git", "check-ignore", "-q", "composer.lock"],
            cwd=ROOT, check=False,
        )
        self.assertNotEqual(0, ignored.returncode, ".gitignore must not ignore composer.lock")

    def test_lock_resolves_for_minimum_supported_php(self):
        minimum = re.search(r"(\d+\.\d+)", self.composer["require"]["php"]).group(1)
        platform = self.composer.get("config", {}).get("platform", {}).get("php", "")
        self.assertTrue(
            platform.startswith(minimum + "."),
            "config.platform.php must pin the minimum PHP (%s) so one lock installs on the whole matrix" % minimum,
        )
        lock = json.loads((ROOT / "composer.lock").read_text())
        self.assertEqual(platform, lock.get("platform-overrides", {}).get("php"),
                         "composer.lock was not resolved with config.platform.php")

    def test_every_dev_requirement_is_locked(self):
        lock = json.loads((ROOT / "composer.lock").read_text())
        locked = {pkg["name"] for pkg in lock.get("packages-dev", []) + lock.get("packages", [])}
        missing = set(self.composer.get("require-dev", {})) - locked
        self.assertFalse(missing, "dev requirements missing from composer.lock: %s" % sorted(missing))


class CiUsesLockTest(unittest.TestCase):
    def setUp(self):
        self.jobs = load_yaml(".github/workflows/ci.yml")["jobs"]

    def test_ci_installs_from_lock_and_never_updates(self):
        installing = [name for name, job in self.jobs.items() if "composer install" in step_runs(job)]
        self.assertTrue(installing)
        for name, job in self.jobs.items():
            runs = step_runs(job)
            self.assertNotRegex(runs, r"composer update\b", "%s must not resolve fresh dependencies" % name)
            self.assertNotIn("rm composer.lock", runs)
            self.assertNotIn("rm -f composer.lock", runs)

    def test_composer_cache_is_keyed_on_lock(self):
        for name, job in self.jobs.items():
            for step in job["steps"]:
                key = str(step.get("with", {}).get("key", ""))
                if "-composer-" in key:
                    self.assertIn("hashFiles('composer.lock')", key, name)

    def test_lock_freshness_is_validated(self):
        self.assertIn("composer validate --strict", step_runs(self.jobs["coding-standards"]))

    def test_plugin_check_version_is_pinned_in_ci(self):
        self.assertRegex(step_runs(self.jobs["plugin-check"]),
                         r"wp plugin install plugin-check --version=\d+\.\d+\.\d+")


class DriftWorkflowTest(unittest.TestCase):
    def setUp(self):
        self.workflow = load_yaml(".github/workflows/dependency-drift.yml")
        self.jobs = self.workflow["jobs"]

    def test_runs_weekly_and_on_demand_only(self):
        triggers = self.workflow["on"]
        self.assertEqual({"schedule", "workflow_dispatch"}, set(triggers))
        self.assertTrue(triggers["schedule"][0]["cron"])

    def test_phpstan_runs_against_latest_dependencies(self):
        runs = step_runs(self.jobs["phpstan-latest"])
        self.assertRegex(runs, r"(?m)^composer update\b")
        self.assertIn("composer phpstan", runs)

    def test_plugin_check_runs_unpinned_on_latest_wordpress(self):
        runs = step_runs(self.jobs["plugin-check-latest"])
        self.assertIn("wp plugin install plugin-check --activate", runs)
        self.assertNotIn("plugin-check --version", runs)
        self.assertRegex(runs, r"wp core download --path")
        self.assertNotRegex(runs, r"wp core download[^\n]*--version")
        self.assertIn("bin/check-plugin-check.py", runs)

    def test_bridge_contract_test_runs_against_latest_sdk(self):
        # R15QA-03: PR CI pins the SDK; the weekly canary resolves the newest.
        runs = step_runs(self.jobs["bridge-latest"])
        self.assertRegex(runs, r"(?m)^bash tests/bridge/run\.sh --latest$")

    def test_node_runtime_check_runs_against_the_npm_registry(self):
        # R47QA-02: the #560 drift check must query live npm metadata, not
        # only the recorded fixtures the PR tests use.
        job = self.jobs["node-runtime-latest"]
        uses = [str(step.get("uses", "")) for step in job["steps"]]
        self.assertTrue(any(use.startswith("actions/setup-node@") for use in uses), uses)
        self.assertTrue(any(use.startswith("actions/checkout@") for use in uses), uses)
        self.assertRegex(step_runs(job), r"(?m)^python3 bin/check-node-runtime\.py --network$")

    def test_report_covers_every_drift_job(self):
        # R47QA-02: a job in needs but missing from the issue body or the
        # all-green condition would close the issue while it still fails.
        report = self.jobs["report"]
        env = report["steps"][0]["env"]
        runs = step_runs(report)
        condition = next(line for line in runs.splitlines() if line.strip().startswith("if [ \"$"))
        for job in report["needs"]:
            with self.subTest(job=job):
                names = [name for name, value in env.items() if value == "${{ needs.%s.result }}" % job]
                self.assertEqual(1, len(names), "report env must map needs.%s.result once" % job)
                self.assertIn('[ "$%s" = "success" ]' % names[0], condition)
                self.assertRegex(runs, r"(?m)^\s*- .+: \$%s$" % names[0])

    def test_failures_open_or_update_an_issue(self):
        self.assertEqual({"contents": "read"}, self.workflow["permissions"])
        report = self.jobs["report"]
        self.assertEqual("always()", report["if"])
        self.assertEqual(set(self.jobs) - {"report"}, set(report["needs"]))
        runs_env = report["steps"][0]["env"]
        for job in report["needs"]:
            with self.subTest(job=job):
                self.assertIn("needs.%s.result" % job, " ".join(map(str, runs_env.values())))
        self.assertEqual({"issues": "write"}, report["permissions"])
        runs = step_runs(report)
        self.assertIn("gh issue create", runs)
        self.assertIn("gh issue comment", runs)
        self.assertIn("gh issue close", runs)


class DependabotTest(unittest.TestCase):
    def test_dependabot_bumps_composer_lock(self):
        config = load_yaml(".github/dependabot.yml")
        ecosystems = {update["package-ecosystem"]: update for update in config["updates"]}
        self.assertIn("composer", ecosystems)
        self.assertNotEqual("widen", ecosystems["composer"].get("versioning-strategy"))


if __name__ == "__main__":
    unittest.main()
