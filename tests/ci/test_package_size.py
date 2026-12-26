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
        # Update one entry with Info-ZIP zip, which copies every other entry's
        # compressed bytes unchanged. Rewriting the whole archive with Python's
        # zlib would undo the build's zopfli pass (about 25 KB) and trip the
        # size budget before the check under test runs.
        stage = Path(tempfile.mkdtemp(dir=self.root))
        target = stage / (PREFIX + member)
        target.parent.mkdir(parents=True, exist_ok=True)
        target.write_bytes(data if isinstance(data, bytes) else data.encode())
        subprocess.run(["zip", "-q", "-X", "-9", str(self.zip_path), PREFIX + member],
                       cwd=stage, check=True)
        shutil.rmtree(stage)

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
        # ZIP-BUDGET: repository-only material stays out of the ZIP.
        for member in ("CHANGELOG.md", "SECURITY.md", "languages/ai-site-connector.pot",
                       "scripts/diagnose-hosting-auth.sh", "examples/mcp-server/README.md",
                       "examples/agent-bootstrap-prompt.md"):
            self.assertNotIn(PREFIX + member, names)
        # Runtime and user-facing files still ship.
        for member in ("readme.txt", "LICENSE", "docs/RECOVERY.md", "mu-plugin/site-guard.php",
                       "languages/index.php"):
            self.assertIn(PREFIX + member, names)

    def test_smoke_rejects_readme_md(self):
        self.put("README.md", "# AI Site Connector\n")
        self.assert_rejected("Release ZIP contains unexpected top-level entries:\nREADME.md\n")

    def test_smoke_rejects_runtime_testing_notes(self):
        self.put("docs/RUNTIME_TESTING_REQUIRED.md", "# Runtime testing\n")
        self.assert_rejected("forbidden path matching: ai-site-connector/docs/RUNTIME_TESTING_REQUIRED")

    def test_smoke_rejects_changelog(self):
        self.put("CHANGELOG.md", (ROOT / "CHANGELOG.md").read_text())
        self.assert_rejected("forbidden path matching: ai-site-connector/(CHANGELOG|SECURITY)")

    def test_smoke_rejects_translation_template(self):
        self.put("languages/ai-site-connector.pot", "msgid \"\"\n")
        self.assert_rejected("forbidden path matching: ai-site-connector/languages/")

    def test_smoke_rejects_examples(self):
        self.put("examples/mcp-server/index.mjs", "// bridge\n")
        self.assert_rejected("forbidden path matching: ai-site-connector/(examples|scripts)/")

    def test_smoke_rejects_zip_over_budget(self):
        self.put("assets/padding.bin", os.urandom(600 * 1024))
        self.assert_rejected("the budget is 640 KiB")

    def test_smoke_rejects_long_readme_upgrade_notice(self):
        readme = (ROOT / "readme.txt").read_text()
        extra = "".join(f"= 0.0.{n} =\nOlder notice.\n" for n in range(1, 3))
        self.put("readme.txt", readme.rstrip("\n") + "\n" + extra)
        self.assert_rejected("Upgrade Notice entries; keep the five newest (ZIP-BUDGET)")

    def test_smoke_rejects_long_readme_changelog(self):
        readme = (ROOT / "readme.txt").read_text()
        readme = readme.replace("== Changelog ==\n", "== Changelog ==\n= 9.9.9 =\n* Fake.\n\n", 1)
        self.put("readme.txt", readme)
        self.assert_rejected("Changelog entries; keep the five newest (ZIP-BUDGET)")

    def test_build_keeps_readme_sections_short(self):
        readme = (ROOT / "readme.txt").read_text()
        notices = readme.split("== Upgrade Notice ==", 1)[1]
        self.assertLessEqual(notices.count("\n= "), 5)


if __name__ == "__main__":
    unittest.main()
