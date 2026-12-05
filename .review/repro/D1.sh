#!/usr/bin/env bash
# Exits 1 while a legacy all-invalid IP allowlist is silently wiped (fail-open).
php "$(dirname "$0")/D1.php"
