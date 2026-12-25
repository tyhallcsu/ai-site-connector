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
    # R17-01: the GitHub ZIP ships docs/RECOVERY.md only (the Docs tab links
    # GitHub), plus every file a runtime message names by local path.
    # ZIP-BUDGET: the 401 hint links the hosting guide on GitHub, so
    # SECURITY.md and scripts/ no longer ship.
    gh_names = github.namelist()
    gh_docs = sorted(n for n in gh_names if n.startswith(prefix + 'docs/') and not n.endswith('/'))
    assert gh_docs == [prefix + 'docs/RECOVERY.md'], gh_docs
    for local in ('SECURITY.md', 'CHANGELOG.md', 'scripts/', 'examples/', 'languages/ai-site-connector.pot'):
        assert prefix + local not in gh_names, local
    for archive in (github, wporg):
        assert prefix + 'languages/index.php' in archive.namelist()
    assert 'docs/HOSTING_LIMITS.md#host-specific-authentication-playbooks' in github.read(prefix + 'includes/class-diagnostics.php').decode()
    assert 'docs/RECOVERY.md' in github.read(prefix + 'includes/class-updater.php').decode()
print('WordPress.org variant content checks passed.')
PY
php -l build/wporg/ai-site-connector/includes/class-plugin.php
