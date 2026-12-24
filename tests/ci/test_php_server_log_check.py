"""R16QA-02: tests/php-server-log-check.sh fails runtime-smoke.sh on PHP
deprecations, warnings and errors that the php -S server logged from plugin
code, and on nothing else.

runtime-smoke.sh runs it on the php -S log once every HTTP check has passed;
these cases pin what counts as a failure without a WordPress install.
"""

from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest


ROOT = Path(__file__).resolve().parents[2]
SCRIPT = ROOT / "tests" / "php-server-log-check.sh"
SMOKE = ROOT / "tests" / "runtime-smoke.sh"
PLUGIN = "/tmp/asc-wp.abc123/wp-content/plugins/ai-site-connector"
STAMP = "[Thu Dec 17 22:32:56 2026]"

CLEAN = f"""{STAMP} PHP 8.5.0 Development Server (http://127.0.0.1:8765) started
{STAMP} 127.0.0.1:54753 Accepted
{STAMP} 127.0.0.1:54753 [200]: GET /wp-json/ai-site-connector/v1/health
{STAMP} 127.0.0.1:54753 Closing
"""


@unittest.skipUnless(shutil.which("bash"), "bash required")
class PhpServerLogCheckTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.dir = Path(self.tmp.name)
        self.empty_allow = self.dir / "allow-empty.txt"
        self.empty_allow.write_text("# comments only\n\n")

    def tearDown(self):
        self.tmp.cleanup()

    def run_check(self, log_text, allowlist=None):
        log = self.dir / "server.log"
        log.write_text(log_text)
        allow = allowlist if allowlist is not None else self.empty_allow
        return subprocess.run(
            ["bash", str(SCRIPT), str(log), str(allow)],
            capture_output=True,
            text=True,
            check=False,
        )

    def test_clean_log_passes(self):
        result = self.run_check(CLEAN)
        self.assertEqual(result.returncode, 0, result.stderr)

    def test_plugin_issues_fail(self):
        for kind in ("Deprecated", "Warning", "Notice", "Fatal error", "Parse error"):
            with self.subTest(kind=kind):
                line = f"{STAMP} PHP {kind}:  asc-test in {PLUGIN}/includes/class-mcp-server.php on line 12"
                result = self.run_check(CLEAN + line + "\n")
                self.assertEqual(result.returncode, 1, result.stdout)
                self.assertIn("class-mcp-server.php on line 12", result.stderr)

    def test_installed_site_guard_issues_fail(self):
        # R17QA-03: the guard runs from mu-plugins, outside the plugin dir.
        guard = "/tmp/asc-wp.abc123/wp-content/mu-plugins/ai-site-connector-site-guard.php"
        for kind in ("Deprecated", "Warning", "Fatal error"):
            with self.subTest(kind=kind):
                line = f"{STAMP} PHP {kind}:  asc-test in {guard} on line 42"
                result = self.run_check(CLEAN + line + "\n")
                self.assertEqual(result.returncode, 1, result.stdout)
                self.assertIn("ai-site-connector-site-guard.php on line 42", result.stderr)

    def test_other_mu_plugins_pass(self):
        line = f"{STAMP} PHP Warning:  other in /tmp/asc-wp.abc123/wp-content/mu-plugins/host-cache.php on line 3\n"
        result = self.run_check(CLEAN + line)
        self.assertEqual(result.returncode, 0, result.stderr)

    def test_uncaught_exception_path_form_fails(self):
        line = f"{STAMP} PHP Fatal error:  Uncaught TypeError: x in {PLUGIN}/includes/class-rest-api.php:88"
        result = self.run_check(CLEAN + line + "\n")
        self.assertEqual(result.returncode, 1)

    def test_core_and_other_plugin_lines_pass(self):
        lines = (
            f"{STAMP} PHP Deprecated:  core thing in /tmp/asc-wp.abc123/wp-includes/functions.php on line 6121\n"
            f"{STAMP} PHP Warning:  other in /tmp/asc-wp.abc123/wp-content/plugins/ai-site-connector-extra/x.php on line 3\n"
        )
        result = self.run_check(CLEAN + lines)
        self.assertEqual(result.returncode, 0, result.stderr)

    def test_allowlist_skips_matching_lines_only(self):
        allow = self.dir / "allow.txt"
        allow.write_text("# known third-party noise\nvendor/acme/lib\\.php\n")
        noise = f"{STAMP} PHP Deprecated:  old in {PLUGIN}/vendor/acme/lib.php on line 4\n"
        self.assertEqual(self.run_check(CLEAN + noise, allow).returncode, 0)
        real = f"{STAMP} PHP Warning:  real in {PLUGIN}/includes/class-admin-page.php on line 9\n"
        result = self.run_check(CLEAN + noise + real, allow)
        self.assertEqual(result.returncode, 1)
        self.assertIn("class-admin-page.php", result.stderr)
        self.assertNotIn("vendor/acme", result.stderr)

    def test_invalid_allowlist_pattern_is_an_error(self):
        allow = self.dir / "allow-bad.txt"
        allow.write_text("[\n")
        line = f"{STAMP} PHP Warning:  real in {PLUGIN}/includes/class-admin-page.php on line 9\n"
        result = self.run_check(CLEAN + line, allow)
        self.assertEqual(result.returncode, 2, result.stdout)
        self.assertIn("invalid pattern", result.stderr)

    def test_missing_log_is_an_error(self):
        result = subprocess.run(
            ["bash", str(SCRIPT), str(self.dir / "nope.log")],
            capture_output=True,
            text=True,
            check=False,
        )
        self.assertEqual(result.returncode, 2)

    def test_default_allowlist_has_no_active_entries(self):
        allow = ROOT / "tests" / "runtime-smoke-log-allowlist.txt"
        active = [
            ln for ln in allow.read_text().splitlines()
            if ln.strip() and not ln.lstrip().startswith("#")
        ]
        self.assertEqual(active, [], "add allowlist entries deliberately, with a tracking issue")

    def test_runtime_smoke_runs_the_check_and_logs_errors(self):
        smoke = SMOKE.read_text()
        self.assertIn('tests/php-server-log-check.sh" "$SMOKE_TMP/asc-runtime-server.log"', smoke)
        self.assertIn("php -d log_errors=1 -d error_log= -S", smoke)
        check_at = smoke.index("php-server-log-check.sh")
        self.assertLess(check_at, smoke.index('echo "WordPress runtime smoke test passed."'))


if __name__ == "__main__":
    unittest.main()
