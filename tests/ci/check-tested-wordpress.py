#!/usr/bin/env python3
"""Require an explicit runtime matrix row for the readme's Tested up to."""

import re
import sys
from pathlib import Path

import yaml


def check_tested_wordpress(workflow_path, readme_path):
    workflow = yaml.safe_load(Path(workflow_path).read_text())
    match = re.search(r"^Tested up to:\s*(\S+)\s*$", Path(readme_path).read_text(), re.M)
    if not match:
        raise ValueError("readme.txt must declare Tested up to")
    tested = match.group(1)
    matrix = workflow["jobs"]["wordpress-version-compat"]["strategy"]["matrix"]
    versions = {str(version) for version in matrix.get("wp", [])}
    versions.update(str(row["wp"]) for row in matrix.get("include", []) if "wp" in row)
    if tested not in versions:
        raise ValueError(f"Tested up to {tested} needs an explicit WordPress runtime matrix row")
    print(f"Tested up to {tested} has an explicit WordPress runtime matrix row.")


if __name__ == "__main__":
    try:
        check_tested_wordpress(
            sys.argv[1] if len(sys.argv) > 1 else ".github/workflows/ci.yml",
            sys.argv[2] if len(sys.argv) > 2 else "readme.txt",
        )
    except (ValueError, KeyError) as error:
        sys.exit(str(error))
