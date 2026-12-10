"""The release ZIP leaves out files nothing reads at runtime (R5-09)."""

import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest
import zipfile


ROOT = Path(__file__).resolve().parents[2]
PREFIX = "ai-site-connector/"


class PackageSizeTest(unittest.TestCase):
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

    def names(self):
        with zipfile.ZipFile(self.release_zip) as archive:
            return set(archive.namelist())

    def put(self, member, data):
        name = PREFIX + member
        with zipfile.ZipFile(self.zip_path) as source:
            entries = [(info, source.read(info.filename)) for info in source.infolist()
                       if info.filename != name]
        with zipfile.ZipFile(self.zip_path, "w", zipfile.ZIP_DEFLATED) as target:
            for info, payload in entries:
                target.writestr(info, payload)
            target.writestr(name, data)

    def assert_rejected(self, diagnostic):
        env = dict(os.environ, ASC_FIXTURE_ZIP=str(self.zip_path))
        result = subprocess.run(
            ["bash", str(self.root / "tests/package-smoke.sh")],
            text=True, capture_output=True, env=env,
        )
        self.assertNotEqual(0, result.returncode, result.stdout)
        self.assertIn(diagnostic, result.stderr)

    def test_build_leaves_out_dev_only_docs(self):
        names = self.names()
        self.assertNotIn(PREFIX + "README.md", names)
        self.assertNotIn(PREFIX + "docs/RUNTIME_TESTING_REQUIRED.md", names)
        # Runtime and user-facing files still ship.
        for member in ("readme.txt", "LICENSE", "CHANGELOG.md", "SECURITY.md",
                       "docs/RECOVERY.md", "scripts/diagnose-hosting-auth.sh",
                       "examples/mcp-server/README.md"):
            self.assertIn(PREFIX + member, names)

    def test_build_ships_latest_changelog_section_only(self):
        with zipfile.ZipFile(self.release_zip) as archive:
            shipped = archive.read(PREFIX + "CHANGELOG.md").decode()
        source = (ROOT / "CHANGELOG.md").read_text()
        headings = [line for line in shipped.splitlines() if line.startswith("## [") and line[4:5].isdigit()]
        first = next(line for line in source.splitlines() if line.startswith("## [") and line[4:5].isdigit())
        self.assertEqual([first], headings)
        self.assertIn("https://github.com/tyhallcsu/ai-site-connector/blob/main/CHANGELOG.md", shipped)
        self.assertLess(len(shipped), len(source))

    def test_smoke_rejects_readme_md(self):
        self.put("README.md", "# AI Site Connector\n")
        self.assert_rejected("Release ZIP contains unexpected top-level entries:\nREADME.md\n")

    def test_smoke_rejects_runtime_testing_notes(self):
        self.put("docs/RUNTIME_TESTING_REQUIRED.md", "# Runtime testing\n")
        self.assert_rejected("forbidden path matching: ai-site-connector/docs/RUNTIME_TESTING_REQUIRED")

    def test_smoke_rejects_full_changelog(self):
        self.put("CHANGELOG.md", (ROOT / "CHANGELOG.md").read_text())
        self.assert_rejected("release sections; the build ships the latest one only (R5-09)")

    def test_smoke_rejects_zip_over_budget(self):
        self.put("assets/padding.bin", os.urandom(600 * 1024))
        self.assert_rejected("the budget is 576 KiB")


if __name__ == "__main__":
    unittest.main()
