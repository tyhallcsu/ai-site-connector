#!/usr/bin/env bash
# D2: route docblock omits registered POST /media/upload and POST /media/metadata,
# so the PR's own route-documentation integration case fails. Non-zero while it does.
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/../.."
php .review/repro/D2.php
