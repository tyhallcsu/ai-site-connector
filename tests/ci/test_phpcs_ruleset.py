"""phpcs.xml.dist enforces the WordPress-Extra families QA-11 enabled.

Runs the real ruleset against fixture plugin code. Needs Composer dev
dependencies, so CI runs it in the coding-standards job; elsewhere it skips.
"""

from pathlib import Path
import json
import shutil
import subprocess
import tempfile
import unittest


ROOT = Path(__file__).resolve().parents[2]
PHPCS = ROOT / "vendor/bin/phpcs"

FIXTURE = """<?php
function asc_fixture_lookup( $id ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	return $wpdb->get_row( "SELECT * FROM {$wpdb->posts} WHERE ID = $id" );
}
function asc_fixture_cleanup( $file ) {
	unlink( $file );
}
function asc_fixture_count( $ids ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	return $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE ID IN (%d, %d)", $ids[0] ) );
}
function ascFixtureCamel() {
	return mysqli_connect( 'localhost' );
}
"""


@unittest.skipUnless(PHPCS.exists(), "composer install required")
class PhpcsRulesetTest(unittest.TestCase):
    def sniffs(self, code):
        # stdin with a virtual includes/ path: plugin code, no scratch file.
        return subprocess.run(
            [str(PHPCS), "--standard=" + str(ROOT / "phpcs.xml.dist"), "--report=emacs",
             "-s", "-q", "--no-cache", "--stdin-path=" + str(ROOT / "includes/class-qa11-fixture.php"), "-"],
            input=code, text=True, capture_output=True, cwd=ROOT,
        )

    def test_wpdb_misuse_and_raw_php_io_are_flagged(self):
        result = self.sniffs(FIXTURE)
        self.assertNotEqual(0, result.returncode)
        for sniff in (
            "WordPress.DB.PreparedSQL.InterpolatedNotPrepared",
            "WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber",
            "WordPress.DB.RestrictedFunctions.mysql_mysqli_connect",
            "WordPress.WP.AlternativeFunctions.unlink_unlink",
            "WordPress.NamingConventions.ValidFunctionName.FunctionNameInvalid",
        ):
            with self.subTest(sniff=sniff):
                self.assertIn(sniff, result.stdout)

    def test_clean_fixture_passes(self):
        clean = """<?php
function asc_fixture_lookup( $id ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->posts} WHERE ID = %d", $id ) );
}
"""
        result = self.sniffs(clean)
        self.assertEqual(0, result.returncode, result.stdout)


UNLINK = """<?php
function asc_fixture_cleanup( $file ) {
\tunlink( $file );
}
"""


@unittest.skipUnless(PHPCS.exists(), "composer install required")
class PhpcsExcludeAnchorTest(unittest.TestCase):
    """R4-15: exclude patterns must not match the checkout's own path.

    A worktree named asc3-docs/ (or *-tests/) used to make the unanchored
    docs/* pattern match every file, so phpcs linted nothing and passed.
    """

    def lint_copy(self, checkout_name):
        scratch = ROOT / ".tmp"
        scratch.mkdir(exist_ok=True)
        parent = Path(tempfile.mkdtemp(prefix="phpcs-anchor-", dir=scratch))
        self.addCleanup(shutil.rmtree, parent, True)
        plugin = parent / checkout_name
        for rel, code in {
            "includes/class-fixture.php": UNLINK,
            "docs/fixture.php": UNLINK,
            "tests/fixture.php": UNLINK,
        }.items():
            target = plugin / rel
            target.parent.mkdir(parents=True, exist_ok=True)
            target.write_text(code)
        shutil.copy(ROOT / "phpcs.xml.dist", plugin / "phpcs.xml.dist")
        result = subprocess.run(
            [str(PHPCS), "--standard=phpcs.xml.dist", "--report=json", "-q", "--no-cache",
             "--sniffs=WordPress.WP.AlternativeFunctions"],
            text=True, capture_output=True, cwd=plugin,
        )
        report = json.loads(result.stdout)["files"]
        return {
            str(Path(path).resolve().relative_to(plugin.resolve())): data["errors"] + data["warnings"]
            for path, data in report.items()
        }

    def test_checkout_path_containing_docs_or_tests_is_still_linted(self):
        # A parent dir literally named tests/ is out of reach: PHPCS 3 matches
        # per-rule patterns against the absolute path (see phpcs.xml.dist).
        for name in ("asc3-docs", "asc3-tests", "docs/plugin", "vendor/plugin"):
            with self.subTest(checkout=name):
                found = self.lint_copy(name)
                # Plugin code is linted and the raw unlink() is flagged.
                self.assertGreater(found.get("includes/class-fixture.php", 0), 0, found)
                # The repo's own docs/ dir is still excluded from the run.
                self.assertNotIn("docs/fixture.php", found)
                # tests/ is linted but exempt from AlternativeFunctions.
                self.assertEqual(0, found.get("tests/fixture.php", 0), found)


if __name__ == "__main__":
    unittest.main()
