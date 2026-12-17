"""R5UX-29: the release notes point to the built-in rollback first.

Renders the footer that release-zip.yml appends to every release body and
checks that the Rollback line names the one-click rollback on the Overview
tab, keeps the reinstall-the-previous-ZIP fallback, explains what a
withdrawn release looks like, and never contains the withdraw marker itself
(the updater would treat every release as withdrawn).
"""

from pathlib import Path
import os
import re
import subprocess
import tempfile
import unittest

import yaml


ROOT = Path(__file__).resolve().parents[2]
WORKFLOW = ".github/workflows/release-zip.yml"


def notes_step_script():
    data = yaml.safe_load((ROOT / WORKFLOW).read_text())
    step = next(s for s in data["jobs"]["build"]["steps"] if s.get("name") == "Checksum and release notes")
    return step["run"]


def footer_block(script):
    match = re.search(r"(?ms)^\{\n(.*?)^\} >> build/release-notes\.md$", script)
    assert match, "release notes footer block not found"
    return "{\n" + match.group(1) + "} > \"$OUT\"\n"


def withdrawn_marker():
    php = (ROOT / "includes/class-updater.php").read_text()
    match = re.search(r"const WITHDRAWN_MARKER = '/(.+?)/i';", php)
    assert match, "WITHDRAWN_MARKER not found in class-updater.php"
    return re.compile(match.group(1).replace(r"\-", "-"), re.I)


class ReleaseNotesFooterTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        script = footer_block(notes_step_script())
        with tempfile.TemporaryDirectory() as tmp:
            out = Path(tmp) / "footer.md"
            env = dict(os.environ, v="9.9.9", OUT=str(out), GITHUB_REPOSITORY="example/ai-site-connector")
            subprocess.run(["bash", "-euc", script], check=True, env=env)
            cls.footer = out.read_text()

    def line(self, prefix):
        found = [l for l in self.footer.splitlines() if l.startswith(prefix)]
        self.assertEqual(1, len(found), "expected one line starting with " + prefix + ":\n" + self.footer)
        return found[0]

    def test_rollback_line_points_to_the_one_click_rollback(self):
        line = self.line("**Rollback:**")
        self.assertIn("Overview", line)
        self.assertIn("Updates card", line)
        self.assertIn("backups available for rollback", line)
        self.assertIn("Rollback to v", line)
        self.assertIn("one click", line)

    def test_rollback_line_keeps_the_zip_fallback(self):
        line = self.line("**Rollback:**")
        self.assertIn("reinstall the previous release ZIP from the Releases page", line)
        self.assertIn("WordPress.org variant", line)
        self.assertIn("Data and settings are preserved", line)
        self.assertLess(line.index("Overview"), line.index("reinstall the previous release ZIP"),
                        "the built-in rollback comes first, the ZIP is the fallback")

    def test_withdrawn_line_describes_the_marker_and_its_effect(self):
        line = self.line("**If this release is withdrawn:**")
        self.assertIn("docs/RELEASE_CHECKLIST.md", line)
        self.assertIn("Withdrawn by the maintainer", line)
        self.assertIn("not withdrawn", line)
        self.assertIn("rollback above", line)

    def test_footer_never_marks_the_release_withdrawn(self):
        self.assertIsNone(withdrawn_marker().search(self.footer),
                          "the footer must not contain the updater's withdraw marker")

    def test_marker_pattern_is_live(self):
        # Guards the previous test against a regex that silently matches nothing.
        self.assertIsNotNone(withdrawn_marker().search("ai-site-connector: withdrawn broken"))

    def test_other_footer_lines_are_unchanged(self):
        self.assertIn("ai-site-connector-v9.9.9.zip", self.line("**Install / upgrade:**"))
        self.assertIn("ai-site-connector-wporg-v9.9.9.zip", self.line("**WordPress.org variant:**"))
        self.assertIn("--repo example/ai-site-connector --source-ref refs/tags/v9.9.9", self.line("**Provenance:**"))


if __name__ == "__main__":
    unittest.main()
