#!/usr/bin/env bash
# Validate the two published variants independently (OPS-23).
set -euo pipefail
ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT_DIR"
github_zip="$(bin/build-release-zip.sh)"
wporg_zip="$(bin/build-release-zip.sh --wporg)"
python3 - "$github_zip" "$wporg_zip" <<'PY'
import sys
from zipfile import ZipFile

with ZipFile(sys.argv[1]) as github, ZipFile(sys.argv[2]) as wporg:
    prefix = 'ai-site-connector/'
    gh_plugin = github.read(prefix + 'includes/class-plugin.php').decode()
    wp_plugin = wporg.read(prefix + 'includes/class-plugin.php').decode()
    assert 'load_plugin_textdomain(' in gh_plugin
    assert "'load_textdomain'" in gh_plugin
    assert 'load_textdomain' not in wp_plugin
    assert '**GitHub (plugin updates)**' in github.read(prefix + 'readme.txt').decode()
    readme = wporg.read(prefix + 'readme.txt').decode()
    assert '**GitHub (plugin updates)**' not in readme
    assert 'AI_SITE_CONNECTOR_UPDATE_DISABLE' not in readme
    assert 'Plugin updates and translations are provided by WordPress.org.' in readme
    assert '**Cloudflare (optional cache purge)**' in readme
    assert '**Audit-log webhook (optional)**' in readme
    assert github.read(prefix + 'readme.txt') != wporg.read(prefix + 'readme.txt')
    assert not any(name.endswith('.sh') for name in wporg.namelist())
    for name in wporg.namelist():
        relative = name.removeprefix(prefix)
        assert not relative.startswith(('scripts/', 'examples/', 'docs/'))
        assert relative not in ('README.md', 'CHANGELOG.md', 'SECURITY.md')
    assert prefix + 'LICENSE' in wporg.namelist()
print('WordPress.org variant content checks passed.')
PY
php -l build/wporg/ai-site-connector/includes/class-plugin.php
