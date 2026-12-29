# PHPStan

Run `composer install` and `composer phpstan` from the repository root.
The required CI job analyzes the plugin entry point, uninstall handler, and
every file in `includes/` at level 5 with a PHP 7.4 language target.
The same command then runs `phpstan-level6.neon` for the errors, parameters,
taxonomies and URL guard classes. Level 6 requires typed iterable values and
method parameters/returns; add new small classes to this path list as they
land. The taxonomy results and approved URL/connection pins use concrete
array shapes so field-level regressions can be checked.
The WordPress extension supplies core declarations and dynamic return types;
WP-CLI declarations are loaded separately. The bootstrap only defines path
constants normally calculated by WordPress, so analysis never boots a site.
Both configs cap PHPStan at 4 worker processes with a 1800 s process timeout,
so a pass on a heavily loaded machine has time to finish. This does not change
what is checked.

`baseline.neon` records the findings accepted when the gate was adopted or
when code landed while it was in review. To count them:

```bash
awk '$1 == "count:" { total += $2 } END { print total }' tests/phpstan/baseline.neon
```

Many are defensive compatibility checks that look redundant against current
WordPress stubs (type checks on filter and callback inputs); others need
follow-up investigation (including an undefined admin-page variable and
array-shape mismatches in content updates and usage tracking). The W3TC flush
callables and the guarded Breeze, Solid Security and SiteGround Security
static calls stay in the baseline because those plugin classes are not
available to the analyzer, and declaring stubs for them makes the runtime
guards report as always true. This is a gate against additional findings, not
a claim that all existing code is free of type issues.
Every baseline entry matches an exact message, file, and count. Resolved or changed entries fail the check until removed.

The scoped level-6 pass reuses this baseline without adding suppressions.
It disables only *unmatched* baseline reports because entries for other
classes cannot match its limited paths; the full level-5 pass still checks
every baseline entry. Do not baseline missing iterable types or broaden the
scope by weakening this gate.

When fixing a finding, remove or reduce its matching baseline entry and rerun
`composer phpstan`. Do not regenerate the baseline to accept new errors.
To inspect all existing findings, copy `phpstan.neon`, remove its baseline
include, and run PHPStan against that configuration from this directory.

Analyzer dependencies remain development-only, and these files and the
analyzer cache are excluded from the release ZIP by the existing `tests/`
and `vendor/` exclusions.
