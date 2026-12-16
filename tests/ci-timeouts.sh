#!/usr/bin/env bash
# Fails if any job in .github/workflows/*.yml lacks a job-level timeout-minutes.
set -euo pipefail
cd "$(dirname "$0")/.."
fail=0
for f in .github/workflows/*.yml; do
	awk -v file="$f" '
		/^jobs:/ { injobs = 1; next }
		injobs && /^[^ #]/ { injobs = 0 }
		injobs && /^  [A-Za-z0-9_-]+:[ ]*$/ {
			if (job != "" && !has) { print file ": job " job " has no timeout-minutes"; bad = 1 }
			job = $1; has = 0; next
		}
		injobs && /^    timeout-minutes:/ { has = 1 }
		END {
			if (job != "" && !has) { print file ": job " job " has no timeout-minutes"; bad = 1 }
			exit bad
		}
	' "$f" || fail=1
done
if [ "$fail" -ne 0 ]; then exit 1; fi
echo "ci-timeouts: every workflow job sets timeout-minutes"
