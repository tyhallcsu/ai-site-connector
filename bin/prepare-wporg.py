#!/usr/bin/env python3
"""Remove GitHub-only translations and documentation from a staged WP.org build."""
import re
import sys
from pathlib import Path


def replace_once(text, pattern, replacement):
    result, count = re.subn(pattern, replacement, text, flags=re.DOTALL)
    if count != 1:
        raise ValueError(f"Expected exactly one WP.org transform match, found {count}: {pattern}")
    return result


def prepare(stage):
    plugin = stage / 'includes/class-plugin.php'
    source = plugin.read_text()
    source = replace_once(source, r"\t\tadd_action\( 'init', array\( __CLASS__, 'load_textdomain' \) \);\n", '')
    source = replace_once(source, r'\t/\*\*\n\t \* Load translations shipped in languages/.*?\n\t}\n\n', '')
    plugin.write_text(source)
    readme = stage / 'readme.txt'
    readme.write_text(replace_once(
        readme.read_text(), r'\*\*GitHub \(plugin updates\)\*\*\n.*?(?=\*\*Cloudflare \(optional cache purge\)\*\*)',
        'Plugin updates and translations are provided by WordPress.org. This build does not contact GitHub for updates.\n\n',
    ))


if __name__ == '__main__':
    prepare(Path(sys.argv[1]))
