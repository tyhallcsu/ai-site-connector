#!/usr/bin/env bash
# D1: personal (non-noreply) email addresses committed to this PUBLIC repo
# via progress.json lanes[].account and the rendered dashboard index.html.
# Exits non-zero while any non-noreply email address is present in the PR's new files.
set -u
cd "$(git rev-parse --show-toplevel)"
hits=$(grep -noE '[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}' \
  progress.json docs/development/dashboard/index.html docs/development/dashboard/BACKLOG.md handoff.md \
  | grep -v 'users.noreply.github.com' | grep -v 'noreply@anthropic.com' || true)
if [ -n "$hits" ]; then
  echo "FAIL: personal email addresses in public repo files:"
  echo "$hits"
  exit 1
fi
echo "OK: no personal email addresses"
