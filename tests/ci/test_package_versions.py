"""package-smoke reads every version field from the shipped ZIP (QA-35)."""

import os
from pathlib import Path
import re
import shutil
import subprocess
import tempfile
import unittest
import zipfile


ROOT = Path(__file__).resolve().parents[2]


class PackageVersionsTest(unittest.TestCase):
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
        shutil.copy2(ROOT / "ai-site-connector.php", self.root / "ai-site-connector.php")
        shutil.copytree(ROOT / "includes", self.root / "includes")
        self.zip_path = self.root / "release.zip"
        shutil.copy2(self.release_zip, self.zip_path)
        builder = self.root / "bin/build-release-zip.sh"
        builder.write_text('#!/usr/bin/env bash\nprintf "%s\\n" "$ASC_FIXTURE_ZIP"\n')
        builder.chmod(0o755)

    def rewrite(self, member, pattern, replacement):
        name = f"ai-site-connector/{member}"
        with zipfile.ZipFile(self.zip_path) as source:
            data = source.read(name)
        text, count = re.subn(pattern, replacement, data.decode(), count=1, flags=re.M)
        self.assertEqual(1, count, pattern)
        # Update only this entry with Info-ZIP zip, which copies the other
        # entries' compressed bytes unchanged, so the fixture keeps the real
        # (zopfli) size and the budget check does not fire first.
        stage = Path(tempfile.mkdtemp(dir=self.root))
        target = stage / name
        target.parent.mkdir(parents=True, exist_ok=True)
        target.write_text(text)
        subprocess.run(["zip", "-q", "-X", "-9", str(self.zip_path), name], cwd=stage, check=True)
        shutil.rmtree(stage)

    def smoke(self, *args):
        env = dict(os.environ, ASC_FIXTURE_ZIP=str(self.zip_path))
        return subprocess.run(
            ["bash", str(self.root / "tests/package-smoke.sh"), *args],
            text=True, capture_output=True, env=env,
        )

    def assert_rejected(self, diagnostic, *args):
        result = self.smoke(*args)
        self.assertNotEqual(0, result.returncode, result.stdout)
        self.assertIn(diagnostic, result.stderr)

    def test_stale_header_inside_zip_is_rejected(self):
        # The source tree is untouched, so a source-tree read would pass.
        self.rewrite("ai-site-connector.php", r"^(\s*\*\s*Version:\s*)\S+", r"\g<1>0.0.1")
        self.assert_rejected("Release ZIP header Version is 0.0.1")

    def test_stale_constant_inside_zip_is_rejected(self):
        self.rewrite("ai-site-connector.php",
                     r"(define\( 'AI_SITE_CONNECTOR_VERSION', )'[^']+'", r"\g<1>'0.0.1'")
        self.assert_rejected("Release ZIP AI_SITE_CONNECTOR_VERSION is '0.0.1'")

    def test_stale_stable_tag_inside_zip_is_rejected(self):
        self.rewrite("readme.txt", r"^Stable tag: \S+", "Stable tag: 0.0.1")
        self.assert_rejected("Release ZIP readme.txt Stable tag does not match")

    def test_explicit_version_argument_must_match_zip(self):
        self.assert_rejected("expected 99.0.0", "99.0.0")


if __name__ == "__main__":
    unittest.main()
