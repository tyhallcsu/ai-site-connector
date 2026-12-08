#!/usr/bin/env bash
# D1: tests/phpunit/stubs.php declares AI_Site_Connector_Audit_Log::STATUS_FAILURE twice.
# PHP refuses to compile it ("Cannot redefine class constant"), so every PHPUnit test that
# loads the stubs (the whole unit suite, incl. the PR's new CLI tests) dies with a fatal.
# Exits non-zero while the defect exists, zero once fixed.
set -euo pipefail
cd "$(dirname "$0")/../.."
php -l tests/phpunit/stubs.php
