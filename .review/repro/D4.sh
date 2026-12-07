#!/usr/bin/env bash
# D4: route docblock omits registered GET /mcp and DELETE /mcp, so the PR's
# own route-documentation integration cases fail. Non-zero while it does.
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/../.."
php .review/repro/D4.php
