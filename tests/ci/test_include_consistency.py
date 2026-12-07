"""Bootstrap coverage must detect missing, orphaned and duplicated includes."""

from pathlib import Path
import subprocess
import tempfile
import unittest


ROOT = Path(__file__).resolve().parents[2]


class IncludeConsistencyTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        (self.root / "includes").mkdir()
        (self.root / "includes/class-example.php").write_text("<?php\n")
        self.main = self.root / "ai-site-connector.php"
        self.statement = "require_once AI_SITE_CONNECTOR_DIR . 'includes/class-example.php';\n"
        self.main.write_text("<?php\n" + self.statement)

    def check(self):
        return subprocess.run(
            ["bash", str(ROOT / "bin/check-includes.sh"), str(self.root)],
            text=True, capture_output=True,
        )

    def test_matching_files_pass(self):
        self.assertEqual(0, self.check().returncode)

    def test_missing_file_fails(self):
        (self.root / "includes/class-example.php").unlink()
        self.assertNotEqual(0, self.check().returncode)

    def test_orphaned_file_fails(self):
        (self.root / "includes/class-orphan.php").write_text("<?php\n")
        self.assertNotEqual(0, self.check().returncode)

    def test_commented_require_does_not_cover_a_file(self):
        self.main.write_text("<?php\n// " + self.statement)
        self.assertNotEqual(0, self.check().returncode)

    def test_block_commented_require_does_not_cover_a_file(self):
        self.main.write_text("<?php\n/*\n" + self.statement + "*/\n")
        self.assertNotEqual(0, self.check().returncode)

    def test_require_inside_a_string_does_not_cover_a_file(self):
        self.main.write_text('<?php\n$example = "\n' + self.statement + '";\n')
        self.assertNotEqual(0, self.check().returncode)

    def test_multiline_require_with_comments_is_counted(self):
        self.main.write_text(
            "<?php\nrequire_once /* implementation */\nAI_SITE_CONNECTOR_DIR\n"
            ". 'includes/class-example.php';\n"
        )
        self.assertEqual(0, self.check().returncode)

    def test_duplicate_require_fails(self):
        self.main.write_text("<?php\n" + self.statement * 2)
        self.assertNotEqual(0, self.check().returncode)

    def test_conditional_require_is_counted(self):
        self.main.write_text("<?php\nif ( defined( 'WP_CLI' ) ) {\n\t" + self.statement + "}\n")
        self.assertEqual(0, self.check().returncode)


if __name__ == "__main__":
    unittest.main()
