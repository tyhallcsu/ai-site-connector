#!/usr/bin/env bash
# D1: the CI structure job runs `python3 -B -m unittest discover -s tests/ci -p 'test_*.py'`.
# At the PR head (after merging origin/main, which added the service-backed
# admin-a11y job), two new tests from this PR fail, so the structure job and ci-gate go red.
set -uo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/../.." || exit 2
python3 -B -m unittest discover -s tests/ci -p 'test_ci_*.py'
