# PHPStan

Run `composer install` and `composer phpstan` from the repository root.
The required CI job analyzes the plugin entry point, uninstall handler, and
every file in `includes/` at level 5 with a PHP 7.4 language target.
The WordPress extension supplies core declarations and dynamic return types;
WP-CLI declarations are loaded separately. The bootstrap only defines path
constants normally calculated by WordPress, so analysis never boots a site.

`baseline.neon` records 83 existing findings at adoption. Many are defensive
compatibility checks that look redundant against current WordPress stubs;
others need follow-up investigation (including an undefined admin-page
variable and array-shape mismatches in content updates and usage tracking).
This is a gate against additional findings, not a claim that all existing
code is free of type issues. Every baseline entry matches an exact message,
file, and count. Resolved or changed entries fail the check until removed.

When fixing a finding, remove or reduce its matching baseline entry and rerun
`composer phpstan`. Do not regenerate the baseline to accept new errors.
To inspect all existing findings, copy `phpstan.neon`, remove its baseline
include, and run PHPStan against that configuration from this directory.

Analyzer dependencies remain development-only, and these files and the
analyzer cache are excluded from the release ZIP by the existing `tests/`
and `vendor/` exclusions.
