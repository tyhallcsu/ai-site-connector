#!/usr/bin/env bash
# PR 227 D1: deactivation leaves legacy per-row webhook delivery events scheduled.
# Needs WordPress core (default /Users/tylerhall/Downloads/wordpress-6.8.1/wordpress, override WP_CORE).
set -euo pipefail
exec php "$(dirname "$0")/pr227-D1.php"
