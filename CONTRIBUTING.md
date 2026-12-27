# Contributing

Read [the operating brief](docs/development/OPERATING_BRIEF.md) for repository
conventions. Keep production PHP compatible with PHP 7.4 and WordPress 5.6,
follow WordPress Coding Standards, and put behavior shared by REST, MCP and
WP-CLI in a service class. Use synthetic fixtures (`example.com`,
`TEST_FAKE_KEY`); never commit credentials or customer exports.

## Choose the test layer

| Layer | Location / command | Use it for |
| --- | --- | --- |
| Unit, with WP_Mock | `tests/phpunit/test-*.php`; `composer test` | Pure transformations, validation, error branches and calls whose WordPress dependencies can be explicitly mocked. No WordPress install or database is loaded. |
| Real WordPress integration | `tests/integration/test-*.php`; runner below | Registered REST routes and schemas, capabilities, queries, options/transients, hooks, filesystem exports and REST/MCP/service parity. Use real WordPress behavior instead of reimplementing it in mocks. |
| Multisite | `tests/multisite/*.php`; CI's Multisite activation job | Site/network scope, switching blogs, network activation and shared credentials. Add the new file's `wp eval-file` invocation to that job; these files are not automatically discovered. |
| Runtime smoke | `bash tests/runtime-smoke.sh` | End-to-end installation, HTTP authentication and WP-CLI output/exit status. It also runs the integration suite across the CI WordPress/PHP matrix. |
| Admin HTML snapshots | `bash tests/admin-snapshot.sh --install` | Proving an admin page change leaves every tab and flash notice byte-identical (normalised nonces, ids, dates and plugin/WordPress/PHP/theme versions). `--install` builds a fresh site on the pinned WordPress version (needs a disposable MySQL; `WP_DIR=<wp>` reuses an existing site instead); `--update` rewrites `tests/admin-snapshots/html/` when a change to the markup is intended. Runs in CI as the `Admin HTML snapshots` job; see TESTING_CHECKLIST.md. |
| Packaging / upgrade smoke | `bash tests/package-smoke.sh`; `tests/zip-upgrade-smoke.sh ZIP` | Release ZIP contents, clean activation and upgrades using the shipped artifact. |

Add a regression assertion that fails before the fix. Prefer the smallest
layer that exercises the defect; authentication, schema validation and
WordPress persistence usually need integration coverage. `rest_do_request()`
is in-process: it does not prove HTTP header forwarding or Application
Password transport. Put those checks in runtime smoke.

## Write an integration case

The runner discovers every `test-*.php` in `tests/integration/`. Each file
registers named cases with `asc_it()`; the callback throws on failure.
For example, a case in `test-content-inventory.php` can verify a draft survives
an inventory read:

```php
asc_it(
	'inventory: reading a draft preserves its status',
	function () {
		$id = asc_it_post( array( 'post_status' => 'draft' ) );
		try {
			$response = asc_it_rest(
				'GET',
				'/export/content-inventory',
				array( 'status' => 'draft', 'after_id' => $id - 1, 'limit' => 1 )
			);
			asc_assert_same( 200, $response->get_status(), 'inventory status' );
			$data = $response->get_data();
			asc_assert_same( $id, $data['items'][0]['id'], 'draft returned' );
			asc_assert_same( 'draft', get_post_status( $id ), 'draft unchanged' );
		} finally {
			wp_delete_post( $id, true );
		}
	}
);
```

Use `asc_assert( $condition, $message )` or
`asc_assert_same( $expected, $actual, $message )` for useful failure output.
[The harness](tests/integration/bootstrap.php) also supplies:

- `asc_it_as_user( $user_id, $fn )` to restore the previous user automatically;
  create users with `asc_it_user( $role )` and delete them in `finally`.
- `asc_it_with_filter( $hook, $callback, $fn, $priority, $accepted_args )` to
  attach a temporary filter and always remove it, including on failure.
- `asc_it_with_permissions( $overrides, $fn )` to restore tool permissions.
- `asc_it_mcp_call( $tool, $arguments )` for decoded MCP tool results, and
  `asc_it_db_fingerprint()` for before/after read-only or dry-run assertions.

Every case owns its fixtures and cleans posts, users, files, options and
transients in `finally`. Restore changed globals and custom registrations.
Do not depend on another case's execution order, a particular numeric ID,
network access, or an installed third-party plugin. Test denial and malformed
input as well as success; test read-only/dry-run calls for zero mutation.

Run against an already prepared **disposable** WordPress installation with
the current plugin code installed and activated:

```bash
ASC_IT_FILTER='inventory:' wp eval-file \
  /path/to/disposable-wp/wp-content/plugins/ai-site-connector/tests/integration/run.php \
  --path=/path/to/disposable-wp --user=admin
```

`ASC_IT_FILTER` is a case-sensitive substring of the case name; omit it for
all cases. Zero selected cases or any failure exits nonzero. The runtime
smoke script prepares its own site and **drops/recreates `WP_DB_NAME`**; use
only a disposable database. Never point it at the persistent dev site's
volumes or a customer database. CI supplies MySQL, WordPress and WP-CLI; a
local integration run requires those services/tools already available.

## Local checks before a PR

```bash
composer install
composer lint
composer phpcs
composer phpstan
composer test
bash tests/security-grep.sh
mkdir -p .tmp
TMPDIR="$PWD/.tmp" bash tests/package-smoke.sh
bash bin/check-version.sh
rm -rf build
```

After changing the tool catalog, tool permissions or WP-CLI commands, run
`php bin/generate-features-doc.php` and commit `docs/FEATURES.md` (CI runs it
with `--check` and fails when the file is stale).

For new or changed translatable strings, run `composer make-pot` using
WP-CLI 2.12.0, commit `languages/ai-site-connector.pot`, then run
`bin/make-pot.sh --check` (the same normalization CI uses). Keep runtime
behavior, route documentation and OpenAPI contracts in sync. Report which
checks actually ran and any unavailable integration environment in the PR;
CI's `CI gate` must be green on the current PR head.

## Run the CI-only checks locally

`bin/ci-local.sh` runs the gates that need no database. The three CI jobs
that need WordPress and MySQL run with one more command:

```bash
bin/ci-local-wp.sh                         # integration, snapshots, plugin-check
bin/ci-local-wp.sh --only snapshots        # one check (repeatable)
bin/ci-local-wp.sh --only integration --only plugin-check
```

- `integration`: `tests/runtime-smoke.sh` on the latest WordPress, including
  the in-WordPress suite in `tests/integration` (CI "WordPress runtime smoke").
- `snapshots`: `tests/admin-snapshot.sh --install` against
  `tests/admin-snapshots/html/` (CI "Admin HTML snapshots").
- `plugin-check`: Plugin Check 2.2.0 on the WordPress.org ZIP, compared with
  `tests/ci/plugin-check-baseline.json` (CI "Official Plugin Check").

It starts a throwaway MySQL (`docker run --rm mysql:8.0` on a free local
port; without Docker, a Homebrew `mysqld` with its datadir under `.tmp/`;
force one with `--db docker|homebrew`) and stops and removes it on exit.
Scratch files and the WP-CLI download cache stay under `.tmp/ci-local-wp/`,
each run's logs under `.tmp/ci-local-wp/logs/<run id>/`. Each check prints
one `PASS`/`FAIL` line and the script exits 0 only when all of them passed
(1 on a failure, 2 on a setup error). It needs `php`, `wp`, `mysql`,
`mysqladmin`, `jq`, `rsync`, `curl`, `unzip`, `python3` and the network.
Docker Desktop adds about 2 ms to every query, so a full run takes about
12 minutes (integration about 10, CI's 3); start it where a 10-minute tool
timeout will not kill it. A run killed with SIGKILL cannot clean up; the
next run stops the MySQL container it left behind and removes its run
directory. The OpenAPI validation step that follows the smoke in CI runs
only when `openapi-spec-validator` (`tests/openapi/requirements.txt`) is
installed; otherwise the log says it was skipped.

## Dev dependencies and drift

`composer.lock` is committed, so PR and main CI install exactly the locked
dev tooling (PHPStan, WordPress/WP-CLI stubs, WPCS, PHPUnit, WP_Mock) and an
upstream release can no longer break every open PR. `config.platform.php` is
`7.4.33`, so one lock installs on every PHP version in the CI matrix
(7.4 through 8.5); do not remove that setting. The release ZIP excludes
`composer.json` and `composer.lock`.

- `composer install` uses the lock. To bump a tool, run
  `composer update <vendor/package>` and commit `composer.json` (if the range
  changed) together with `composer.lock`. `composer validate --strict` in CI
  fails when the lock is out of date with `composer.json`.
- Dependabot (`composer` ecosystem, weekly) opens PRs that bump the lock;
  they go through the same CI as any other PR.
- The official Plugin Check version is pinned in `.github/workflows/ci.yml`.
- The stdio MCP bridge contract test installs `@modelcontextprotocol/sdk`
  from `tests/bridge/package-lock.json` with `npm ci` (`bash tests/bridge/run.sh`).
  The repository's `examples/mcp-server/package.json` keeps its `^1` range and gets
  no lockfile. To bump the tested SDK, change the exact version in
  `tests/bridge/package.json` and run
  `npm install --package-lock-only --ignore-scripts` in `tests/bridge`.
- `.github/workflows/dependency-drift.yml` runs every Monday (and on manual
  dispatch): PHPStan and PHPCS after `composer update` (latest allowed
  versions, lock ignored), Plugin Check at its latest version on the
  latest WordPress, and the bridge contract test against the newest SDK the
  shipped range allows (`bash tests/bridge/run.sh --latest`), and
  `python3 bin/check-node-runtime.py --network`, which checks the documented
  Node.js runtime against the latest `mcp-remote` and MCP SDK on the npm
  registry (#560). On failure it opens, or comments on, the issue titled
  "CI drift: latest dev dependencies or WordPress fail checks"; the next
  passing run closes it. Fix drift on a branch by bumping the lock, the
  Plugin Check pin, `tests/ci/plugin-check-baseline.json`, the bridge
  lock in `tests/bridge/` or the documented Node.js version.
