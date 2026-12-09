"""Admin HTML snapshots stay release-independent (R4-03).

tests/admin-snapshot.sh compares the rendered admin screens with
tests/admin-snapshots/html/. Release- and machine-varying strings are
replaced with placeholders by tests/admin-snapshots/render.php, so a version
bump must not change any committed snapshot.
"""

from pathlib import Path
import re
import unittest


ROOT = Path(__file__).resolve().parents[2]
SNAP_DIR = ROOT / "tests/admin-snapshots/html"
RENDER = ROOT / "tests/admin-snapshots/render.php"


def plugin_version():
    match = re.search(r"define\(\s*'AI_SITE_CONNECTOR_VERSION',\s*'([^']+)'", (ROOT / "ai-site-connector.php").read_text())
    return match.group(1)


class AdminSnapshotsTest(unittest.TestCase):
    def snapshots(self):
        files = sorted(SNAP_DIR.glob("*.html"))
        self.assertGreater(len(files), 20, "admin snapshots missing")
        return files

    def test_snapshots_carry_no_release_version(self):
        # Asset ?ver=, GitHub blob/tag links, the Overview version cell and the
        # Diagnostics report all printed the release before normalisation.
        release_shapes = re.compile(
            r"\?ver=\d+\.\d+|/blob/v\d|/tag/v\d|<code>\d+\.\d+\.\d+</code>|installed version \(\d"
            r"|&quot;version&quot;: &quot;\d"
        )
        for path in self.snapshots():
            with self.subTest(snapshot=path.name):
                text = path.read_text()
                self.assertNotIn(plugin_version(), text)
                self.assertIsNone(release_shapes.search(text))

    def test_snapshots_use_the_version_placeholders(self):
        joined = "\n".join(path.read_text() for path in self.snapshots())
        for placeholder in ("{PLUGIN_VERSION}", "{WP_VERSION}", "{PHP_VERSION}", "{THEME_VERSION}"):
            with self.subTest(placeholder=placeholder):
                self.assertIn(placeholder, joined)

    def test_renderer_normalises_versions_and_seeds_the_update_cache(self):
        source = RENDER.read_text()
        self.assertIn("AI_SITE_CONNECTOR_VERSION => '{PLUGIN_VERSION}'", source)
        self.assertIn("AI_Site_Connector_Updater::TRANSIENT_KEY", source)


if __name__ == "__main__":
    unittest.main()
