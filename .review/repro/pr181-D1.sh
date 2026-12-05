#!/usr/bin/env bash
# D1: PR removed `private $downloads` from UpdaterTest but setUp() still assigns
# $this->downloads. On PHP >= 8.2 that is a dynamic-property deprecation, which
# beStrictAboutOutputDuringTests turns into 24 risky tests, so the CI gate
# (grep '^OK (N tests,') fails. Exits non-zero while the defect exists.
set -o pipefail
cd "$(dirname "$0")/../.." || exit 2
[ -x vendor/bin/phpunit ] || composer install --no-interaction -q || exit 2
php -r 'exit(PHP_VERSION_ID >= 80200 ? 0 : 3);' || { echo "needs PHP >= 8.2 to reproduce"; exit 2; }
out="$(vendor/bin/phpunit --configuration tests/phpunit/phpunit.xml --filter UpdaterTest 2>&1)"
echo "$out" | tail -3
echo "$out" | grep -Eq '^OK \([1-9][0-9]* tests?,'
