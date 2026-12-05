#!/usr/bin/env bash
# D1: WP-CLI machine output must survive --quiet (QAL-02). Exits non-zero while it does not.
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/../.."
php .review/repro/D1.php
