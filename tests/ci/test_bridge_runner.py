"""R15QA-03: tests/bridge/run.sh wires the locked SDK into a scratch copy.

Hermetic: a stub npm on PATH stands in for the registry, so this runs
offline and checks the copy and symlink layout, not the SDK itself.
"""

from pathlib import Path
import os
import subprocess
import tempfile
import unittest


ROOT = Path(__file__).resolve().parents[2]

FAKE_NPM = """#!/usr/bin/env bash
set -euo pipefail
cmd="$1"; shift
prefix=""
while [ "$#" -gt 0 ]; do
  if [ "$1" = "--prefix" ]; then prefix="$2"; shift; fi
  shift
done
echo "$cmd $prefix" >> "$FAKE_NPM_LOG"
case "$cmd" in
  ci|install)
    test -f "$prefix/package.json"
    if [ "$cmd" = "ci" ]; then test -f "$prefix/package-lock.json"; fi
    mkdir -p "$prefix/node_modules/@modelcontextprotocol/sdk"
    echo '{"version":"9.9.9-fake"}' > "$prefix/node_modules/@modelcontextprotocol/sdk/package.json"
    ;;
  test)
    test -f "$prefix/index.mjs"
    test -f "$prefix/tests/bridge.test.mjs"
    test -f "$prefix/node_modules/@modelcontextprotocol/sdk/package.json"
    ;;
esac
"""


class BridgeRunnerTest(unittest.TestCase):
    def run_script(self, scratch, *args):
        with tempfile.TemporaryDirectory(dir=ROOT / ".tmp") as tools:
            npm = Path(tools) / "npm"
            npm.write_text(FAKE_NPM)
            npm.chmod(0o755)
            log = Path(tools) / "npm.log"
            env = dict(os.environ, PATH=tools + os.pathsep + os.environ["PATH"],
                       FAKE_NPM_LOG=str(log), ASC_BRIDGE_SCRATCH=scratch)
            env.pop("RUNNER_TEMP", None)
            result = subprocess.run(["bash", "tests/bridge/run.sh", *args], cwd=ROOT, env=env,
                                    capture_output=True, text=True)
            return result, log.read_text() if log.exists() else ""

    def setUp(self):
        (ROOT / ".tmp").mkdir(exist_ok=True)

    def test_locked_mode_uses_npm_ci_with_a_relative_scratch_dir(self):
        with tempfile.TemporaryDirectory(dir=ROOT / ".tmp") as scratch:
            relative = os.path.relpath(scratch, ROOT)
            result, log = self.run_script(relative)
            self.assertEqual(0, result.returncode, result.stdout + result.stderr)
            self.assertIn("ci " + str(Path(scratch).resolve() / "asc-bridge-locked/deps"), log)
            self.assertNotIn("install", log)
            self.assertIn("@modelcontextprotocol/sdk 9.9.9-fake", result.stdout)
        self.assertFalse((ROOT / "examples/mcp-server/node_modules").exists())
        self.assertFalse((ROOT / "examples/mcp-server/package-lock.json").exists())

    def test_latest_mode_resolves_the_shipped_range(self):
        with tempfile.TemporaryDirectory(dir=ROOT / ".tmp") as scratch:
            result, log = self.run_script(scratch, "--latest")
            self.assertEqual(0, result.returncode, result.stdout + result.stderr)
            self.assertIn("install " + str(Path(scratch).resolve() / "asc-bridge-latest"), log)
            self.assertNotIn("ci ", log)

    def test_unknown_argument_is_rejected(self):
        result, _ = self.run_script(str(ROOT / ".tmp"), "--bogus")
        self.assertEqual(2, result.returncode)


if __name__ == "__main__":
    unittest.main()
