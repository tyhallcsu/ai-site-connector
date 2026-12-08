"""phpcs.xml.dist enforces the WordPress-Extra families QA-11 enabled.

Runs the real ruleset against fixture plugin code. Needs Composer dev
dependencies, so CI runs it in the coding-standards job; elsewhere it skips.
"""

from pathlib import Path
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
        scratch = ROOT / ".tmp"
        scratch.mkdir(exist_ok=True)
        with tempfile.TemporaryDirectory(dir=scratch) as temp:
            fixture = Path(temp) / "class-fixture.php"
            fixture.write_text(code)
            result = subprocess.run(
                [str(PHPCS), "--standard=" + str(ROOT / "phpcs.xml.dist"), "--report=emacs",
                 "-s", "-q", "--no-cache", str(fixture)],
                text=True, capture_output=True, cwd=ROOT,
            )
        return result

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


if __name__ == "__main__":
    unittest.main()
