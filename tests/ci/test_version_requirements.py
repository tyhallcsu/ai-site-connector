"""Minimum platform requirements must agree across metadata and CI."""

from pathlib import Path
import re
import shutil
import subprocess
import tempfile
import unittest


ROOT = Path(__file__).resolve().parents[2]


class VersionRequirementsTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        for name in (
            "bin/check-version.sh", "ai-site-connector.php", "readme.txt",
            "examples/mcp-server/package.json", "composer.json", "composer.lock", "phpcs.xml.dist",
            "tests/phpstan/phpstan.neon", ".github/workflows/ci.yml",
        ):
            target = self.root / name
            target.parent.mkdir(parents=True, exist_ok=True)
            shutil.copy2(ROOT / name, target)

    def check(self):
        return subprocess.run(
            ["bash", str(self.root / "bin/check-version.sh")],
            text=True, capture_output=True,
        )

    def test_consistent_metadata_passes(self):
        self.assertEqual(0, self.check().returncode)

    def test_each_configuration_mismatch_fails(self):
        cases = (
            ("readme.txt", r"Requires at least: [^\n]+", "Requires at least: 99.0", "Requires at least"),
            ("readme.txt", r"Requires PHP: [^\n]+", "Requires PHP: 99.0", "Requires PHP"),
            ("composer.json", r'"php": "[^"]+"', '"php": ">=99.0"', "require.php"),
            ("composer.lock", r'("platform": \{\s*)"php": "[^"]+"', r'\g<1>"php": ">=99.0"', "platform.php"),
            ("phpcs.xml.dist", r'name="minimum_supported_wp_version" value="[^"]+"',
             'name="minimum_supported_wp_version" value="99.0"', "minimum_supported_wp_version"),
            ("phpcs.xml.dist", r'name="testVersion" value="[^"]+"',
             'name="testVersion" value="99.0-"', "testVersion"),
            ("tests/phpstan/phpstan.neon", r"phpVersion: \d+", "phpVersion: 990000", "phpVersion"),
        )
        for name, pattern, replacement, diagnostic in cases:
            with self.subTest(config=name, field=diagnostic):
                path = self.root / name
                original = path.read_text()
                mutated, count = re.subn(pattern, replacement, original)
                self.assertEqual(1, count)
                path.write_text(mutated)
                result = self.check()
                self.assertNotEqual(0, result.returncode)
                self.assertIn(diagnostic, result.stderr)
                path.write_text(original)

    def test_each_ci_minimum_mismatch_fails(self):
        path = self.root / ".github/workflows/ci.yml"
        original = path.read_text()
        for job, key in (("php-lint", "php"), ("phpunit", "php"), ("wordpress-version-compat", "wp")):
            with self.subTest(job=job):
                pattern = rf"(  {job}:.*?\n\s+{key}: \[')[^']+"
                mutated, count = re.subn(pattern, r"\g<1>99.0", original, count=1, flags=re.S)
                self.assertEqual(1, count)
                path.write_text(mutated)
                result = self.check()
                self.assertNotEqual(0, result.returncode)
                self.assertIn(f"CI {job} minimum", result.stderr)
                path.write_text(original)

    def test_missing_header_requirement_fails(self):
        path = self.root / "ai-site-connector.php"
        path.write_text(re.sub(r"^.*Requires PHP:.*\n", "", path.read_text(), flags=re.M))
        result = self.check()
        self.assertNotEqual(0, result.returncode)
        self.assertIn("Missing or invalid Requires at least / Requires PHP", result.stderr)


if __name__ == "__main__":
    unittest.main()
