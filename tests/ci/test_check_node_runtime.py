"""#560: offline tests for bin/check-node-runtime.py (Node runtime drift check).

Only fixtures are used here. The script reaches the npm registry only when it
is run by hand with --network.
"""

import importlib.util
import json
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest


ROOT = Path(__file__).resolve().parents[2]
SCRIPT = ROOT / "bin/check-node-runtime.py"
FIXTURES = ROOT / "tests/ci/fixtures/node-runtime"
spec = importlib.util.spec_from_file_location("check_node_runtime", SCRIPT)
check = importlib.util.module_from_spec(spec)
spec.loader.exec_module(check)


def load(name):
    return json.loads((FIXTURES / name).read_text())


class LowerBoundTest(unittest.TestCase):
    def test_common_engine_forms(self):
        self.assertEqual((20, 18, 1), check.lower_bound(">=20.18.1"))
        self.assertEqual((18, 0, 0), check.lower_bound(">= 18"))
        self.assertEqual((18, 14, 1), check.lower_bound(">=18.14.1"))
        self.assertEqual((20, 0, 0), check.lower_bound("^20"))
        self.assertEqual((22, 12, 0), check.lower_bound("22.12.x"))
        self.assertEqual((18, 17, 0), check.lower_bound("^18.17.0 || >=20.5.0"))
        self.assertEqual((20, 9, 0), check.lower_bound(">=20 <21 >=20.9.0"))

    def test_exclusive_lower_bounds(self):
        self.assertEqual((23, 0, 0), check.lower_bound(">22"))
        self.assertEqual((22, 1, 0), check.lower_bound(">22.0"))
        self.assertEqual((22, 0, 1), check.lower_bound(">22.0.0"))

    def test_satisfies_full_range(self):
        # Codex review of R48QA-02: comparing only the lowest admitted version
        # let disjoint ranges and exclusive bounds pass.
        node22 = (22, 0, 0)
        self.assertFalse(check.satisfies("^20.0.0 || >=24.0.0", node22))
        self.assertFalse(check.satisfies(">22", node22))
        self.assertFalse(check.satisfies(">=22.0.1", node22))
        self.assertFalse(check.satisfies("^20", node22))
        self.assertFalse(check.satisfies(">=18 <22", node22))
        self.assertTrue(check.satisfies(">=22", node22))
        self.assertTrue(check.satisfies(">=20.18.1", node22))
        self.assertTrue(check.satisfies("^20 || ^22", node22))
        self.assertTrue(check.satisfies(">=18 <=22", node22))
        self.assertTrue(check.satisfies("22.x", node22))
        self.assertFalse(check.satisfies("~22.1", node22))

    def test_unparseable_engine_is_an_error_not_a_pass(self):
        for spec in ("", "*", "latest", "<20", ">=24 <22"):
            with self.assertRaises(ValueError, msg=spec):
                check.lower_bound(spec)


class DocumentedRuntimeTest(unittest.TestCase):
    def test_reads_the_repository_copy(self):
        self.assertEqual(22, check.documented_major(check.read_documents(ROOT)))

    def test_mismatched_or_missing_copy_is_an_error(self):
        docs = {"a": "Requires Node.js 22 LTS or later.", "b": "Requires Node.js 24 LTS or later."}
        with self.assertRaises(ValueError):
            check.documented_major(docs)
        with self.assertRaises(ValueError):
            check.documented_major({"a": "Requires Node 18+."})

    def test_readme_is_checked(self):
        # R48QA-02: README.md names the desktop runtime too.
        self.assertIn("README.md", check.DOCUMENTS)
        docs = check.read_documents(ROOT)
        self.assertRegex(docs["README.md"], check.RUNTIME_RE)
        docs["README.md"] = docs["README.md"].replace("Node.js 22 LTS or later", "Node.js 18 LTS or later")
        with self.assertRaisesRegex(ValueError, "README.md"):
            check.documented_major(docs)

    def test_bridge_engines_in_repository(self):
        self.assertEqual(">=18", check.bridge_engines(ROOT))


class EvaluateTest(unittest.TestCase):
    def test_recorded_registry_snapshot_passes(self):
        self.assertEqual([], check.evaluate(load("registry-2026-12-26.json"), 22, ">=18"))

    def test_node_18_documentation_fails_against_the_recorded_snapshot(self):
        errors = check.evaluate(load("registry-2026-12-26.json"), 18, ">=18")
        self.assertEqual(1, len(errors))
        self.assertIn("20.18.1", errors[0])
        self.assertIn("mcp-remote 0.19.1", errors[0])

    def test_newer_undici_requirement_fails(self):
        errors = check.evaluate(load("registry-undici-needs-24.json"), 22, ">=18")
        self.assertEqual(1, len(errors))
        self.assertIn("24.3.0", errors[0])

    def test_mcp_remote_own_engines_fails(self):
        # R48QA-02: mcp-remote raising its own engines floor is drift even
        # when its undici range still passes.
        errors = check.evaluate(load("registry-mcp-remote-needs-24.json"), 22, ">=18")
        self.assertEqual(1, len(errors))
        self.assertIn("24.1.0", errors[0])
        self.assertIn("engines.node", errors[0])

    def test_mcp_remote_disjoint_or_exclusive_engines_fail(self):
        facts = load("registry-2026-12-26.json")
        for engines in ("^20.0.0 || >=24.0.0", ">22"):
            facts["mcp_remote"]["engines"] = engines
            self.assertEqual(1, len(check.evaluate(facts, 22, ">=18")), engines)

    def test_undici_disjoint_engines_fail(self):
        facts = load("registry-2026-12-26.json")
        facts["undici_engines"] = [">=20.18.1", "^20.18.1 || >=24"]
        self.assertEqual(1, len(check.evaluate(facts, 22, ">=18")))

    def test_mcp_remote_own_engines_below_documented_passes(self):
        facts = load("registry-2026-12-26.json")
        facts["mcp_remote"]["engines"] = ">=18"
        self.assertEqual([], check.evaluate(facts, 22, ">=18"))

    def test_missing_mcp_remote_engines_key_is_an_error(self):
        facts = load("registry-2026-12-26.json")
        del facts["mcp_remote"]["engines"]
        with self.assertRaises(ValueError):
            check.evaluate(facts, 22, ">=18")

    def test_desktop_drift_names_the_documents(self):
        for fixture in ("registry-undici-needs-24.json", "registry-mcp-remote-needs-24.json"):
            errors = check.evaluate(load(fixture), 22, ">=18")
            for name in check.DOCUMENTS:
                self.assertIn(name, errors[0], fixture)

    def test_bridge_engines_below_the_sdk_fails(self):
        errors = check.evaluate(load("registry-sdk-needs-20.json"), 22, ">=18")
        self.assertEqual(1, len(errors))
        self.assertIn("examples/mcp-server/package.json", errors[0])

    def test_empty_undici_engines_is_an_error(self):
        facts = load("registry-2026-12-26.json")
        facts["undici_engines"] = []
        self.assertEqual(1, len(check.evaluate(facts, 22, ">=18")))


class CommandLineTest(unittest.TestCase):
    def run_script(self, *args):
        return subprocess.run([sys.executable, "-B", str(SCRIPT), *args],
                              capture_output=True, text=True, cwd=ROOT)

    def test_offline_snapshot_run_passes(self):
        result = self.run_script("--registry-json", str(FIXTURES / "registry-2026-12-26.json"))
        self.assertEqual(0, result.returncode, result.stdout + result.stderr)
        self.assertIn("OK", result.stdout)

    def test_drifted_snapshot_exits_non_zero(self):
        result = self.run_script("--registry-json", str(FIXTURES / "registry-undici-needs-24.json"))
        self.assertEqual(1, result.returncode, result.stdout + result.stderr)
        self.assertIn("DRIFT:", result.stdout)
        self.assertIn("README.md", result.stdout)

    def test_mcp_remote_engines_snapshot_exits_non_zero(self):
        result = self.run_script("--registry-json", str(FIXTURES / "registry-mcp-remote-needs-24.json"))
        self.assertEqual(1, result.returncode, result.stdout + result.stderr)
        self.assertIn("includes/class-connection-formats.php", result.stdout)

    def test_no_source_refuses_instead_of_calling_the_network(self):
        result = self.run_script()
        self.assertEqual(2, result.returncode)
        self.assertIn("--network", result.stderr)


if __name__ == "__main__":
    unittest.main()
