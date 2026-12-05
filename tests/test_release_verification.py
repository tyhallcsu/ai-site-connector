"""Offline regression checks for published-release verification (OPS-15)."""

import hashlib
import importlib.util
import json
from pathlib import Path
import re
import subprocess
import tempfile
import unittest
from unittest.mock import patch


ROOT = Path(__file__).resolve().parents[1]
SPEC = importlib.util.spec_from_file_location("release_verification", ROOT / "bin/verify-published-release.py")
VERIFY = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(VERIFY)
REPOSITORY = "tyhallcsu/ai-site-connector"
TAG = "v1.2.3"
NAME = "ai-site-connector-v1.2.3.zip"
README = "Stable tag: 1.2.3\nRequires at least: 5.6\nRequires PHP: 7.4\nTested up to: 7.0\n"


def release():
    names = [NAME, "ai-site-connector-wporg-v1.2.3.zip"]
    return dict(tag_name=TAG, draft=False, prerelease=False, published_at="2026-01-01T00:00:00Z",
                assets=[dict(name=name, browser_download_url=f"https://github.com/{REPOSITORY}/releases/download/{TAG}/{name}")
                        for name in names + [name + ".sha256" for name in names]])


class ReleaseVerificationTest(unittest.TestCase):
    def test_both_variants_and_checksums_are_required(self):
        data = release()
        self.assertEqual(4, len(VERIFY.release_assets(data, REPOSITORY, TAG)))
        for index in range(4):
            data = release()
            del data["assets"][index]
            with self.assertRaisesRegex(RuntimeError, "asset"):
                VERIFY.release_assets(data, REPOSITORY, TAG)

    def test_wrong_tag_draft_prerelease_or_unpublished_is_rejected(self):
        for changes in (dict(tag_name="v9.9.9"), dict(draft=True), dict(prerelease=True), dict(published_at=None)):
            with self.subTest(changes=changes):
                with self.assertRaises(RuntimeError):
                    VERIFY.release_assets(dict(release(), **changes), REPOSITORY, TAG)

    def test_external_asset_or_duplicate_name_is_rejected(self):
        for external in (True, False):
            data = release()
            if external:
                data["assets"][0]["browser_download_url"] = "https://example.org/plugin.zip"
            else:
                data["assets"].append(data["assets"][0])
            with self.assertRaisesRegex(RuntimeError, "asset"):
                VERIFY.release_assets(data, REPOSITORY, TAG)

    def test_checksum_and_rebuilt_bytes_must_both_match(self):
        archive = b"synthetic zip bytes"
        checksum = (hashlib.sha256(archive).hexdigest() + "  " + NAME + "\n").encode()
        VERIFY.verify_archive(NAME, archive, checksum, archive)
        for actual, digest, rebuilt in ((b"tampered", checksum, archive), (archive, b"invalid", archive),
                                        (archive, checksum.replace(NAME.encode(), b"wrong.zip"), archive),
                                        (archive, checksum, b"different tagged build")):
            with self.assertRaises(RuntimeError):
                VERIFY.verify_archive(NAME, actual, digest, rebuilt)

    def test_wrong_checked_out_commit_fails_before_network_or_build(self):
        with patch.object(VERIFY.subprocess, "check_output", return_value="wrong\n"):
            with patch.object(VERIFY, "download") as download:
                with self.assertRaisesRegex(RuntimeError, "does not match"):
                    VERIFY.verify_release(REPOSITORY, TAG, "expected")
        download.assert_not_called()

    def test_full_verification_downloads_and_compares_both_builds(self):
        readme = (ROOT / "readme.txt").read_bytes()
        version = re.search(rb"^Stable tag: (.+)$", readme, re.MULTILINE)[1].decode().strip()
        tag = "v" + version
        metadata = json.loads(json.dumps(release()).replace("1.2.3", version))
        metadata["prerelease"] = "-" in tag
        names = [f"ai-site-connector-v{version}.zip", f"ai-site-connector-wporg-v{version}.zip"]
        downloads = {
            f"https://api.github.com/repos/{REPOSITORY}/releases/tags/{tag}": json.dumps(metadata).encode(),
            f"https://raw.githubusercontent.com/{REPOSITORY}/{tag}/readme.txt": readme,
        }
        with tempfile.TemporaryDirectory() as directory:
            for name in names:
                archive = ("synthetic " + name).encode()
                Path(directory, name).write_bytes(archive)
                url = f"https://github.com/{REPOSITORY}/releases/download/{tag}/{name}"
                downloads[url] = archive
                downloads[url + ".sha256"] = (hashlib.sha256(archive).hexdigest() + "  " + name + "\n").encode()

            def output(command, **kwargs):
                if command[0] == "git":
                    return "abc123\n"
                name = names[1] if "--wporg" in command else names[0]
                return str(Path(directory, name)) + "\n"

            with patch.object(VERIFY, "download", side_effect=lambda url: downloads[url]) as fetch:
                with patch.object(VERIFY.subprocess, "check_output", side_effect=output) as commands:
                    VERIFY.verify_release(REPOSITORY, tag, "abc123")
            self.assertEqual(6, fetch.call_count)
            self.assertEqual(4, commands.call_count)

    def updater_result(self, data, readme=README):
        with tempfile.TemporaryDirectory() as directory:
            Path(directory, "release.json").write_text(json.dumps(data))
            Path(directory, "readme.txt").write_text(readme)
            return subprocess.run(["php", str(ROOT / "tests/verify-release-updater.php"), directory, TAG], capture_output=True, text=True)

    def test_real_updater_accepts_public_metadata_and_requirements(self):
        result = self.updater_result(release())
        self.assertEqual(0, result.returncode, result.stderr)

    def test_real_updater_rejects_missing_checksum_and_wrong_readme(self):
        data = release()
        data["assets"] = data["assets"][:2]
        result = self.updater_result(data)
        self.assertNotEqual(0, result.returncode)
        self.assertIn("no_release_checksum", result.stderr)
        result = self.updater_result(release(), README.replace("1.2.3", "1.2.2"))
        self.assertNotEqual(0, result.returncode)
        self.assertIn("wrong stable tag", result.stderr)


if __name__ == "__main__":
    unittest.main()
