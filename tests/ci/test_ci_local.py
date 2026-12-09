"""bin/ci-local.sh stays in parity with .github/workflows/ci.yml (QA-36)."""

from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest

import yaml


ROOT = Path(__file__).resolve().parents[2]
SCRIPT = ROOT / "bin/ci-local.sh"
# Jobs that need MySQL/WordPress services; RELEASE_CHECKLIST.md covers them.
SERVICE_JOBS = {
    "plugin-check", "zip-install-upgrade", "wordpress-runtime",
    "wordpress-version-compat", "multisite-activation", "admin-a11y",
    "admin-snapshots",
}


def listed_gates():
    out = subprocess.run(["bash", str(SCRIPT), "--list"], text=True, capture_output=True, check=True).stdout
    return [line.split() for line in out.splitlines() if line.strip()]


class CiLocalTest(unittest.TestCase):
    def test_every_service_free_ci_job_has_a_local_gate(self):
        jobs = set(yaml.safe_load((ROOT / ".github/workflows/ci.yml").read_text())["jobs"]) - {"ci-gate"}
        self.assertTrue(SERVICE_JOBS <= jobs, "service job list is stale")
        local = {row[1] for row in listed_gates()}
        self.assertEqual(jobs - SERVICE_JOBS, local)

    def test_gates_run_the_same_commands_as_ci(self):
        script = SCRIPT.read_text()
        for command in (
            "composer validate --strict", "composer audit", "composer lint", "composer phpcs",
            "composer phpstan", "composer test", "bin/check-coverage.py", "tests/security-grep.sh",
            "tests/package-smoke.sh", "tests/wporg-package.sh", "bin/check-includes.sh",
            "bin/check-version.sh", "tests/ci/check-tested-wordpress.py", "tests/dev-site-guard.sh",
            "tests/hosting-auth-hints.sh", "npm test --prefix examples/mcp-server", "npm audit",
            "test_release_*.py", "test_phpcs_*.py",
        ):
            with self.subTest(command=command):
                self.assertIn(command, script)

    def test_failing_gate_fails_the_run_and_stops(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            (root / "bin").mkdir()
            shutil.copy2(SCRIPT, root / "bin/ci-local.sh")
            (root / "bin/check-includes.sh").write_text("#!/usr/bin/env bash\necho broken >&2\nexit 1\n")
            (root / "bin/check-version.sh").write_text("#!/usr/bin/env bash\nexit 0\n")
            result = subprocess.run(
                ["bash", str(root / "bin/ci-local.sh"), "--only", "check-includes", "--only", "check-version"],
                text=True, capture_output=True,
            )
        self.assertEqual(1, result.returncode, result.stdout)
        self.assertRegex(result.stdout, r"FAIL\s+check-includes")
        self.assertRegex(result.stdout, r"SKIP\s+check-version\s+\S+\s+earlier gate failed")
        self.assertIn("Local CI: FAILED", result.stdout)

    def test_unknown_gate_is_rejected(self):
        result = subprocess.run(["bash", str(SCRIPT), "--only", "nope"], text=True, capture_output=True)
        self.assertEqual(2, result.returncode)


if __name__ == "__main__":
    unittest.main()
