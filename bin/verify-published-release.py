#!/usr/bin/env python3
"""Verify public release assets against their checksums and a fresh tag build."""

import argparse
import hashlib
import json
from pathlib import Path
import re
import subprocess
import sys
import tempfile
import time
from urllib.error import HTTPError, URLError
from urllib.request import Request, urlopen


ROOT = Path(__file__).resolve().parents[1]


def download(url):
    # Deliberately unauthenticated: installed updaters must be able to read
    # the same metadata, assets and readme without a GitHub credential.
    for attempt in range(5):
        try:
            request = Request(url, headers={"User-Agent": "AI-Site-Connector-release-verification"})
            with urlopen(request, timeout=30) as response:
                return response.read()
        except (HTTPError, URLError, TimeoutError):
            if attempt == 4:
                raise
            time.sleep(5)


def release_assets(release, repository, tag):
    if release.get("tag_name") != tag or release.get("draft") is not False:
        raise RuntimeError("The public release is missing or has the wrong tag.")
    if release.get("prerelease") is not ("-" in tag):
        raise RuntimeError("The release prerelease flag does not match its tag.")
    if not release.get("published_at"):
        raise RuntimeError("The release has no publication timestamp.")
    version = tag[1:]
    names = [f"ai-site-connector-v{version}.zip", f"ai-site-connector-wporg-v{version}.zip"]
    expected = names + [name + ".sha256" for name in names]
    assets = {}
    for name in expected:
        matches = [asset for asset in release.get("assets", []) if asset.get("name") == name]
        url = f"https://github.com/{repository}/releases/download/{tag}/{name}"
        if len(matches) != 1 or matches[0].get("browser_download_url") != url:
            raise RuntimeError(f"Missing, duplicate, or invalid public release asset: {name}")
        assets[name] = url
    return assets


def verify_archive(name, archive, checksum, rebuilt):
    match = re.fullmatch(rb"([0-9a-fA-F]{64}) [ *]" + re.escape(name.encode()) + rb"\r?\n?", checksum)
    if not match:
        raise RuntimeError(f"Invalid SHA-256 file or package filename: {name}")
    actual = hashlib.sha256(archive).hexdigest()
    if actual != match[1].decode().lower():
        raise RuntimeError(f"Published checksum mismatch: {name}")
    if archive != rebuilt:
        raise RuntimeError(f"Published asset differs from the tag rebuild: {name}")
    print(f"Verified {name}: {actual}")


def verify_release(repository, tag, commit):
    if not re.fullmatch(r"v[0-9]+\.[0-9]+\.[0-9]+(?:-[A-Za-z0-9.]+)?", tag):
        raise RuntimeError("A version tag is required.")
    for revision in ("HEAD", f"refs/tags/{tag}^{{commit}}"):
        resolved = subprocess.check_output(["git", "rev-parse", revision], cwd=ROOT, text=True).strip()
        if resolved != commit:
            raise RuntimeError(f"{revision} does not match the published commit {commit}.")
    metadata = download(f"https://api.github.com/repos/{repository}/releases/tags/{tag}")
    release = json.loads(metadata)
    assets = release_assets(release, repository, tag)
    readme = download(f"https://raw.githubusercontent.com/{repository}/{tag}/readme.txt")
    if readme != (ROOT / "readme.txt").read_bytes():
        raise RuntimeError("The updater's public tagged readme differs from the checkout.")

    with tempfile.TemporaryDirectory(prefix="asc-published-release-") as directory:
        directory = Path(directory)
        (directory / "release.json").write_bytes(metadata)
        (directory / "readme.txt").write_bytes(readme)
        subprocess.run(["php", str(ROOT / "tests/verify-release-updater.php"), str(directory), tag], check=True)
        for wporg in (False, True):
            command = ["bash", str(ROOT / "bin/build-release-zip.sh")]
            if wporg:
                command.append("--wporg")
            command.append(tag[1:])
            rebuilt = Path(subprocess.check_output(command, cwd=ROOT, text=True).strip())
            name = rebuilt.name
            archive = download(assets[name])
            checksum = download(assets[name + ".sha256"])
            (directory / name).write_bytes(archive)
            (directory / (name + ".sha256")).write_bytes(checksum)
            verify_archive(name, archive, checksum, rebuilt.read_bytes())
    print(f"Published release {tag} matches {commit}; updater metadata and both variants verified.")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("repository")
    parser.add_argument("tag")
    parser.add_argument("commit")
    args = parser.parse_args()
    try:
        verify_release(args.repository, args.tag, args.commit)
    except (RuntimeError, ValueError, OSError, subprocess.CalledProcessError) as error:
        print(f"Published release verification failed: {error}", file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main())
