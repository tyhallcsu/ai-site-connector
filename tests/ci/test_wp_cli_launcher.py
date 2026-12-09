"""R4-16: tests/wp-cli.sh keeps WP-CLI's own deprecations out of stdout.

WP-CLI 2.12 on PHP 8.5 prints deprecation notices from inside its phar onto
stdout, which broke every jq check in runtime-smoke.sh and
zip-upgrade-smoke.sh. A fake wp phar stands in for WP-CLI here: it raises a
deprecation from inside the phar, then includes a "plugin" file on disk that
raises one too, then prints JSON.
"""

from pathlib import Path
import json
import shutil
import subprocess
import tempfile
import unittest


ROOT = Path(__file__).resolve().parents[2]

# Like the real wp-cli phar: the stub only boots code stored inside the phar.
STUB = """<?php
Phar::mapPhar( 'wp-cli.phar' );
include 'phar://wp-cli.phar/boot.php';
__HALT_COMPILER();
"""

BOOT = """<?php
trigger_error( 'asc-from-wp-cli-phar', E_USER_DEPRECATED );
if ( getenv( 'ASC_FAKE_PLUGIN' ) ) {
\trequire getenv( 'ASC_FAKE_PLUGIN' );
}
echo json_encode( array( 'ok' => true ) ), "\\n";
"""

PLUGIN = """<?php
trigger_error( 'asc-from-plugin', E_USER_DEPRECATED );
"""


@unittest.skipUnless(shutil.which("php") and shutil.which("bash"), "php and bash required")
class WpCliLauncherTest(unittest.TestCase):
    def setUp(self):
        scratch = ROOT / ".tmp"
        scratch.mkdir(exist_ok=True)
        self.dir = Path(tempfile.mkdtemp(prefix="wp-cli-launcher-", dir=scratch))
        self.addCleanup(shutil.rmtree, self.dir, True)
        self.phar = self.dir / "wp.phar"
        build = (
            "$p = new Phar( $argv[1] );"
            "$p->addFromString( 'boot.php', file_get_contents( $argv[3] ) );"
            "$p->setStub( file_get_contents( $argv[2] ) );"
        )
        boot = self.dir / "boot.php"
        boot.write_text(BOOT)
        stub = self.dir / "stub.php"
        stub.write_text(STUB)
        subprocess.run(
            ["php", "-d", "phar.readonly=0", "-r", build, str(self.phar), str(stub), str(boot)],
            check=True, capture_output=True,
        )
        self.plugin = self.dir / "plugin.php"
        self.plugin.write_text(PLUGIN)

    def run_wp(self, plugin=False):
        env = {
            "PATH": "/usr/bin:/bin:" + str(Path(shutil.which("php")).parent),
            "WP_CLI_BIN": str(self.phar),
            "HOME": str(self.dir),
        }
        if plugin:
            env["ASC_FAKE_PLUGIN"] = str(self.plugin)
        # display_errors/log_errors pinned so the result does not depend on php.ini.
        script = (
            'source "$1"; '
            'php() { command php -d display_errors=1 -d log_errors=1 -d error_log= '
            '-d error_reporting=-1 "$@"; }; '
            "wp_cli_php --version"
        )
        return subprocess.run(
            ["bash", "-c", script, "bash", str(ROOT / "tests/wp-cli.sh")],
            text=True, capture_output=True, env=env,
        )

    def test_wp_cli_deprecations_do_not_reach_stdout(self):
        result = self.run_wp()
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual({"ok": True}, json.loads(result.stdout))
        self.assertNotIn("asc-from-wp-cli-phar", result.stdout + result.stderr)

    def test_plugin_deprecations_are_not_hidden(self):
        result = self.run_wp(plugin=True)
        self.assertNotIn("asc-from-wp-cli-phar", result.stdout + result.stderr)
        # Still reported (displayed and logged), so the smoke checks see it.
        self.assertIn("asc-from-plugin", result.stdout)
        self.assertIn("asc-from-plugin", result.stderr)

    def test_smoke_scripts_use_the_shared_launcher(self):
        for name in ("runtime-smoke.sh", "zip-upgrade-smoke.sh"):
            with self.subTest(script=name):
                text = (ROOT / "tests" / name).read_text()
                self.assertIn('source "$ROOT_DIR/tests/wp-cli.sh"', text)
                self.assertIn("wp_cli_php", text)
                self.assertNotIn('"$WP_CLI_BIN"', text)


if __name__ == "__main__":
    unittest.main()
