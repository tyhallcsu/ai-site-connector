#!/usr/bin/env bash
# D3: README route tables omit registered GET /mcp and DELETE /mcp, so the PR's
# own route-documentation integration case fails. Non-zero while it does.
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/../.."
php .review/repro/D3.php
