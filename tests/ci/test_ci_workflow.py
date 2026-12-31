"""CI workflow policy: concurrency, dependency audits, coverage gate.

Covers QA-33 (cancel superseded PR runs), R49QA-01 (main runs keyed by
commit SHA so a later merge cannot cancel a release commit's pending run),
QA-29 (composer + bridge npm audits), QA-30 (coverage floors job gated by ci-gate), R4-02 (axe job
fails on serious/critical), R4-03 (admin HTML snapshots in CI) and
R5UX-06 (axe job installs locked dependencies and is time-bounded),
R15QA-01 (PHPUnit surfaces deprecations), R15QA-03 (bridge contract test
uses a committed lock) and R15QA-04 (every tests/js test runs in CI).
"""

from pathlib import Path
import fnmatch
import json
import re
import shlex
import unittest
import xml.etree.ElementTree as ET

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
        group = concurrency["group"]
        self.assertIn("github.event.pull_request.number", group)
        self.assertEqual("${{ github.event_name == 'pull_request' }}", concurrency["cancel-in-progress"])

    def test_main_push_runs_never_share_a_concurrency_group(self):
        # R49QA-01: GitHub cancels a pending run when a newer one joins the
        # same group, even with cancel-in-progress false. Non-PR runs must be
        # keyed by commit SHA, never by the shared refs/heads/main ref.
        group = self.workflow["concurrency"]["group"]
        self.assertEqual(
            "ci-${{ github.workflow }}-${{ github.event.pull_request.number || github.sha }}",
            group,
        )
        self.assertNotRegex(group, r"github\.ref\b")
        self.assertNotIn("github.head_ref", group)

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

    def test_admin_a11y_fails_on_serious_and_critical_violations(self):
        # R4-02: the axe job gates, it no longer only reports.
        job = self.jobs["admin-a11y"]
        smoke = next(step for step in job["steps"] if "tests/runtime-smoke.sh" in str(step.get("run", "")))
        env = smoke.get("env", {})
        self.assertEqual("1", str(env.get("ASC_A11Y")))
        fail_on = {impact.strip() for impact in str(env.get("ASC_A11Y_FAIL_ON", "serious,critical")).split(",")}
        self.assertNotIn("none", fail_on)
        self.assertLessEqual({"serious", "critical"}, fail_on)

    def test_admin_a11y_installs_locked_dependencies(self):
        # R5UX-06: a new axe or Playwright release must not change the gate.
        job = self.jobs["admin-a11y"]
        runs = step_runs(job)
        self.assertNotIn("--no-package-lock", runs)
        self.assertNotRegex(runs, r"npm install\b[^\n]*tests/a11y")
        self.assertRegex(runs, r"(?m)^npm ci --prefix tests/a11y\b")
        self.assertIn("node --test tests/a11y/login.test.mjs", runs)

        package = json.loads((ROOT / "tests/a11y/package.json").read_text())
        lock = json.loads((ROOT / "tests/a11y/package-lock.json").read_text())
        self.assertEqual(package["dependencies"], lock["packages"][""]["dependencies"],
                         "tests/a11y/package-lock.json is stale; run npm install --package-lock-only in tests/a11y")
        for name, spec in package["dependencies"].items():
            with self.subTest(dependency=name):
                self.assertRegex(spec, r"^\d+\.\d+\.\d+$", "pin an exact version, not a range")
                self.assertEqual(spec, lock["packages"]["node_modules/" + name]["version"])
        self.assertIn("node_modules/axe-core", lock["packages"], "axe-core itself must be locked")

        node = next(step for step in job["steps"] if "actions/setup-node" in str(step.get("uses", "")))
        self.assertRegex(str(node["with"]["node-version"]), r"^\d+\.\d+")
        self.assertEqual("tests/a11y/package-lock.json", node["with"]["cache-dependency-path"])

    def test_admin_a11y_caches_chromium_per_playwright_version(self):
        job = self.jobs["admin-a11y"]
        cache = next((step for step in job["steps"]
                      if "actions/cache" in str(step.get("uses", ""))
                      and "ms-playwright" in str(step.get("with", {}).get("path", ""))), None)
        self.assertIsNotNone(cache, "cache ~/.cache/ms-playwright so Chromium is not re-downloaded")
        self.assertIn("env.PLAYWRIGHT_VERSION", cache["with"]["key"])
        self.assertIn("playwright install --with-deps chromium", step_runs(job))

    def test_admin_a11y_is_time_bounded(self):
        job = self.jobs["admin-a11y"]
        self.assertIsInstance(job.get("timeout-minutes"), int)
        self.assertLessEqual(job["timeout-minutes"], 30)
        for step in job["steps"]:
            run = str(step.get("run", ""))
            if re.search(r"npm ci|playwright install|runtime-smoke\.sh|node --test", run):
                with self.subTest(step=step.get("name")):
                    self.assertIsInstance(step.get("timeout-minutes"), int)
                    self.assertLess(step["timeout-minutes"], job["timeout-minutes"])

    def test_admin_a11y_login_waits_long_enough_and_retries(self):
        script = (ROOT / "tests/a11y/admin-a11y.mjs").read_text()
        self.assertIn("from './login.mjs'", script)
        self.assertNotRegex(script, r"waitForURL\(/wp-admin/\)", "bare 30 s waitForURL flaked (R5UX-06)")

    def test_admin_a11y_runner_and_apt_sources_are_pinned(self):
        job = self.jobs["admin-a11y"]
        self.assertEqual("ubuntu-24.04", job["runs-on"])
        self.assertIn("sudo rm -f /etc/apt/sources.list.d/microsoft-prod.list", step_runs(job))

    def test_admin_snapshots_are_compared_on_a_fresh_site(self):
        # R4-03: the snapshot harness runs in CI and never rewrites snapshots there.
        runs = step_runs(self.jobs["admin-snapshots"])
        self.assertRegex(runs, r"(?m)^bash tests/admin-snapshot\.sh --install$")
        self.assertNotIn("--update", runs)

    def test_phpunit_turns_deprecations_into_failures(self):
        # R15QA-01: setup-php's production php.ini drops E_DEPRECATED, and
        # PHPUnit 9.6 does not convert deprecations by default.
        root = ET.parse(ROOT / "tests/phpunit/phpunit.xml").getroot()
        for attribute in ("convertErrorsToExceptions", "convertWarningsToExceptions",
                          "convertNoticesToExceptions", "convertDeprecationsToExceptions"):
            with self.subTest(attribute=attribute):
                self.assertEqual("true", root.get(attribute))
        ini = {node.get("name"): node.get("value") for node in root.iter("ini")}
        self.assertEqual("-1", ini.get("error_reporting"), "report every level, whatever php.ini says")
        self.assertIn("composer test", step_runs(self.jobs["phpunit"]))
        self.assertLessEqual({"8.4", "8.5"}, set(self.jobs["phpunit"]["strategy"]["matrix"]["php"]))

    def test_phpunit_memory_limit_does_not_depend_on_php_ini(self):
        # The suite peaks above PHP's default 128M, so a host without a
        # custom php.ini died with a fatal error part way through.
        root = ET.parse(ROOT / "tests/phpunit/phpunit.xml").getroot()
        ini = {node.get("name"): node.get("value") for node in root.iter("ini")}
        self.assertEqual("1G", ini.get("memory_limit"))
        # phpunit.xml wins over php.ini, so it must not lower the coverage job's limit.
        setup = [step["with"]["ini-values"] for step in self.jobs["coverage"]["steps"]
                 if "ini-values" in step.get("with", {})]
        self.assertEqual(1, len(setup))
        self.assertIn("memory_limit=" + ini["memory_limit"], setup[0])

    def test_every_js_unit_test_runs_in_ci(self):
        # R15QA-04: a new tests/js/*.test.mjs must not be skipped silently.
        runs = step_runs(self.jobs["assets"])
        patterns = []
        for line in runs.splitlines():
            line = line.strip()
            if line.startswith("node --test "):
                patterns.extend(shlex.split(line)[2:])
        tests = sorted(path.relative_to(ROOT).as_posix() for path in (ROOT / "tests/js").glob("*.test.mjs"))
        self.assertTrue(tests, "tests/js has no *.test.mjs files")
        for test in tests:
            with self.subTest(test=test):
                self.assertTrue(any(fnmatch.fnmatchcase(test, pattern) for pattern in patterns),
                                test + " is not run by the assets job (node --test)")
        self.assertIn("node --test tests/js/*.test.mjs", runs, "discover by glob, not a hand-written list")
        self.assertIn("shopt -s failglob", runs, "an empty glob must fail, not pass")

    def test_bridge_contract_test_installs_locked_sdk(self):
        # R15QA-03: no unpinned SDK in a required job, no lockfile in the shipped dir.
        runs = step_runs(self.jobs["assets"])
        self.assertRegex(runs, r"(?m)^bash tests/bridge/run\.sh$")
        self.assertNotIn("--no-package-lock", runs)
        self.assertNotRegex(runs, r"npm (install|ci)\b[^\n]*examples/mcp-server")
        self.assertFalse((ROOT / "examples/mcp-server/package-lock.json").exists(),
                         "the shipped bridge directory must not carry a lockfile")

        script = (ROOT / "tests/bridge/run.sh").read_text()
        self.assertIn('npm ci --prefix "$work/deps"', script)
        self.assertIn("tests/bridge/package-lock.json", script)

        shipped = json.loads((ROOT / "examples/mcp-server/package.json").read_text())
        package = json.loads((ROOT / "tests/bridge/package.json").read_text())
        lock = json.loads((ROOT / "tests/bridge/package-lock.json").read_text())
        self.assertEqual(set(shipped["dependencies"]), set(package["dependencies"]),
                         "tests/bridge must lock exactly the bridge's runtime dependencies")
        self.assertEqual(package["dependencies"], lock["packages"][""]["dependencies"],
                         "tests/bridge/package-lock.json is stale; run npm install --package-lock-only in tests/bridge")
        for name, spec in package["dependencies"].items():
            with self.subTest(dependency=name):
                self.assertRegex(spec, r"^\d+\.\d+\.\d+$", "pin an exact version, not a range")
                self.assertEqual(spec, lock["packages"]["node_modules/" + name]["version"])
                shipped_range = shipped["dependencies"][name]
                match = re.fullmatch(r"\^(\d+)\.\d+\.\d+", shipped_range)
                self.assertIsNotNone(match, "examples/mcp-server range changed; update this check")
                self.assertEqual(match.group(1), spec.split(".")[0],
                                 "locked SDK must satisfy the shipped " + shipped_range + " range")

    def test_ci_gate_needs_every_other_job(self):
        needs = set(self.jobs["ci-gate"]["needs"])
        self.assertEqual(set(self.jobs) - {"ci-gate"}, needs)


if __name__ == "__main__":
    unittest.main()
