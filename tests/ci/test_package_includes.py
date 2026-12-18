"""Regression coverage for source-derived ZIP completeness checks."""

import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest
import zipfile


ROOT = Path(__file__).resolve().parents[2]


class PackageIncludesTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.release_zip = subprocess.check_output(
            ["bash", str(ROOT / "bin/build-release-zip.sh")], text=True
        ).strip()

    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        (self.root / "tests").mkdir()
        (self.root / "bin").mkdir()
        shutil.copy2(ROOT / "tests/package-smoke.sh", self.root / "tests/package-smoke.sh")
        shutil.copytree(ROOT / "includes", self.root / "includes")
        self.zip_path = self.root / "release.zip"
        shutil.copy2(self.release_zip, self.zip_path)
        builder = self.root / "bin/build-release-zip.sh"
        builder.write_text('#!/usr/bin/env bash\nprintf "%s\\n" "$ASC_FIXTURE_ZIP"\n')
        builder.chmod(0o755)

    def assert_missing(self, name, prefix="includes/"):
        env = dict(os.environ, ASC_FIXTURE_ZIP=str(self.zip_path))
        result = subprocess.run(
            ["bash", str(self.root / "tests/package-smoke.sh")],
            text=True, capture_output=True, env=env,
        )
        self.assertNotEqual(0, result.returncode)
        self.assertIn(f"Release ZIP missing required file: ai-site-connector/{prefix}{name}", result.stderr)

    def drop_from_zip(self, filename):
        with zipfile.ZipFile(self.zip_path) as source:
            entries = [(info, source.read(info.filename)) for info in source.infolist()
                       if info.filename != filename]
        with zipfile.ZipFile(self.zip_path, "w") as target:
            for info, data in entries:
                target.writestr(info, data)

    def test_missing_url_guard_is_rejected(self):
        self.drop_from_zip("ai-site-connector/includes/class-url-guard.php")
        self.assert_missing("class-url-guard.php")

    def test_missing_site_guard_template_is_rejected(self):
        # R17QA-03: without the template the mu-plugin guard never installs.
        self.drop_from_zip("ai-site-connector/mu-plugin/site-guard.php")
        self.assert_missing("site-guard.php", prefix="mu-plugin/")

    def test_new_include_is_required_without_updating_manifest(self):
        (self.root / "includes/class-future-fixture.php").write_text("<?php\n")
        self.assert_missing("class-future-fixture.php")


if __name__ == "__main__":
    unittest.main()
