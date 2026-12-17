# Dev site runbook

The canonical development target is a persistent **local** WordPress driven by
[`bin/dev-site.sh`](../../bin/dev-site.sh). The owner decided against a remote
dev site ([#97](https://github.com/tyhallcsu/ai-site-connector/issues/97),
2026-10-06), so "deployed to dev" always means this local instance.

| Item | Value |
|------|-------|
| URL | http://localhost:8790 (bound to 127.0.0.1 only) |
| Admin | http://localhost:8790/wp-admin/ — user `asc-dev-admin`; password generated at install, stored in `/asc-dev-state/admin-password` inside the containers, never printed |
| Default stack | Docker Compose project `asc-dev`: `wordpress:7.2-php8.2-apache`, `mysql:8.0`, `wordpress:cli-php8.2` (run on demand); configurable below |
| Environment | `WP_ENVIRONMENT_TYPE=local`, `WP_DEBUG` on (log only: `/asc-dev-state/debug.log`), `AI_SITE_CONNECTOR_ALLOW_HTTP`, `DISALLOW_FILE_EDIT`, search engines discouraged |
| Persistence | named volumes `asc-dev_db`, `asc-dev_wp`, `asc-dev_state` (survive `stop`, checkout and worktree changes) |
| Shared with production | nothing: own database, uploads and state; mail is captured, never sent; no webhooks configured |
| Kept apart from tests | disposable test DB `asc-mysql-test` (127.0.0.1:33306) and runtime smoke port 8775 are separate; never `destroy` the dev site as test cleanup |

## Daily use

```bash
bin/dev-site.sh up            # start (first run installs WordPress)
bin/dev-site.sh deploy        # build origin/main from git and install it
bin/dev-site.sh status        # what is deployed: SHA, version, ZIP sha256, previous
bin/dev-site.sh seed          # synthetic fixture content (idempotent)
bin/dev-site.sh stop          # stop; keeps data
```

In a sandbox that blocks the system temp dir, prefix `deploy`/`rollback` with a
writable `TMPDIR` (e.g. the session scratchpad).

## Reproduce another PHP, WordPress or database version

| Variable | Default | Effect |
| --- | --- | --- |
| `ASC_DEV_WP` | `7.2` | WordPress image version: `wordpress:VERSION-phpPHP-apache`. |
| `ASC_DEV_PHP` | `8.2` | PHP image tag for both Apache and the matching `wordpress:cli-phpPHP` image. |
| `ASC_DEV_DB_IMAGE` | `mysql:8.0` | Database image; `mariadb:11.4` uses MariaDB with matching health, dump and restore clients. |
| `ASC_DEV_PORT` | `8790` | Loopback-only published port and installed site URL. |
| `COMPOSE_PROJECT_NAME` | `asc-dev` | Standard Compose override to isolate a reproduction's containers and all three named volumes. |

Use a new project and unused port when changing WordPress versions or
database engines. An existing `wp` volume keeps its installed WordPress core
when its image changes; selecting another image does not downgrade that
core. MySQL and MariaDB must never share a database data volume. A separate
project preserves the canonical dev site's data.

This also applies when the default version moves: a dev site installed from
the 7.1 image stays on WordPress 7.1 after the default became 7.2. To upgrade
its core in place and keep its data:

```bash
bin/dev-site.sh up
mkdir -p .tmp   # snapshot the database first (git-ignored file)
docker compose -f bin/dev-site/compose.yml exec -T db \
  sh /asc-dev-db-client.sh dump > .tmp/pre-wp-7.2.sql
bin/dev-site.sh wp core update --version=7.2
bin/dev-site.sh wp core update-db
bin/dev-site.sh wp core version
```

For example, start an isolated MariaDB reproduction:

```bash
export COMPOSE_PROJECT_NAME=asc-dev-mariadb ASC_DEV_PORT=8791
export ASC_DEV_WP=7.2 ASC_DEV_PHP=8.5 ASC_DEV_DB_IMAGE=mariadb:11.4
bin/dev-site.sh up
bin/dev-site.sh wp core version
bin/dev-site.sh wp eval 'echo PHP_VERSION;'
bin/dev-site.sh wp db query 'SELECT VERSION();'
bin/dev-site.sh stop
```

For a PHP 7.4 reproduction, use another fresh project/port with
`ASC_DEV_WP=6.1 ASC_DEV_PHP=7.4`. Both example WordPress/PHP tag pairs and
matching CLI tags were checked in the [official image registry](https://hub.docker.com/_/wordpress)
on 2026-12-10. Choose a published pair from its tag list; arbitrary
WordPress/PHP combinations may not exist. Old images are for isolated
compatibility testing. Check the actual core/PHP/database versions as above.

Keep the same exported variables for **every** command against that
reproduction, including `deploy`, `rollback`, `wp`, `stop` and any deliberate
`destroy`; a new shell without them targets the default project. The default
project and named volumes remain unchanged. Database backups and restores use
the selected database container's own clients so MariaDB dump headers and
MySQL authentication remain compatible. Do not treat `restore-db` as a
cross-engine migration tool.

`python3 tests/dev-site-config.py` checks default/custom image resolution,
matching web/CLI PHP tags, separate project volumes and both database client
families. It runs only `docker compose config` with an unreachable daemon
address and stubbed clients; it neither pulls images nor starts containers.

## Deploy semantics

- `deploy [REF]` resolves REF (default `origin/main`) to a SHA after `git fetch`.
  The SHA must be an ancestor of `origin/main`; `--allow-unmerged` deploys a
  candidate, and `status` then labels it `UNMERGED`.
- The ZIP is built by that commit's own `bin/build-release-zip.sh` from
  `git archive <sha>` — never from the working tree.
- Before installing, the database is dumped to `/asc-dev-state/backups/`
  (newest 10 kept). Install is `wp plugin install --force --activate`, which
  replaces files like a normal upgrade (no deactivate/activate cycle).
- After installing, every file in `wp-content/plugins/ai-site-connector` is
  compared byte for byte with the ZIP; any difference fails the deploy.
- The artifact is kept at `/asc-dev-state/artifacts/<sha>-<sha256 prefix>.zip`;
  `current.json` and the append-only `deployments.jsonl` record SHA, source,
  version, ZIP sha256, time and the DB snapshot.
- `deploy --release vX.Y.Z` installs the published GitHub asset after checking
  it against GitHub's recorded digest — use it to rehearse upgrades from the
  latest release.
- The version number alone does not identify dev code: unreleased commits on
  `main` carry the last released version. Always quote the SHA.

## Rollback and recovery

- `rollback` reinstalls the previous artifact (checksum re-verified) and
  snapshots the database first. It does **not** restore the database.
- The record only knows about this script's deploys (#166). If the plugin
  changes another way, for example through a WordPress update, `status`
  prints a warning naming both versions. `rollback` then refuses unless you
  pass `--allow-stale-record`. Redeploy to resync.
- `backups` lists snapshots; `restore-db FILE --yes-overwrite-dev-db` restores
  one after taking a fresh snapshot. Only do this when a deploy damaged dev data.
- `destroy --yes-destroy-dev-data` deletes containers and volumes. It is never
  part of routine cleanup.
- **Docker Desktop hangs.** Seen twice: on 2026-10-05 after the disk filled,
  and overnight on 2026-10-06/07 with 50 GiB free. `docker ps` never
  returns, and `docker desktop restart` hangs too. Since #166, every
  command first gives Docker `ASC_DEV_DOCKER_TIMEOUT` seconds (default 15)
  to answer. If it doesn't, the command exits with a pointer here instead
  of hanging. To recover:
  1. Quit Docker Desktop.
  2. If `pgrep -f com.docker.backend` still finds it, stop it with TERM,
     then KILL.
  3. Wait until no `com.docker` processes remain, apart from the privileged
     `com.docker.vmnetd`. Relaunching too early only re-activates the
     exiting instance.
  4. Relaunch with `open -a /Applications/Docker.app`.
  5. Run `bin/dev-site.sh up`, because the dev containers do not restart on
     their own. MySQL recovers from a killed container.
  Restarting Docker also restarts other projects' containers, such as
  `uptime-kuma`, so tell the owner.

## Inspecting the site

- `wp ARGS...` — WP-CLI against the dev site.
- `mail` — outbound mail captured by the dev-only mu-plugin
  `bin/dev-site/mu-plugins/asc-dev-mail-sink.php`.
- `debug-log` — PHP notices/warnings (WP_DEBUG log).
- `logs` — Apache access/error log stream.
- `audit [--no-axe] [OUT_DIR]` — headless Chromium audit of all 11 admin tabs
  at 1280 px and 375 px: page overflow, unlabeled controls, duplicate ids, PHP
  warning text, JS errors, HTTP >= 400, and an axe-core pass over the plugin
  markup of every tab. The axe pass uses the CI gate's policy
  (`tests/a11y/axe-rules.mjs`): WCAG 2.0/2.1 A and AA violations at serious or
  critical impact are findings; axe best-practice rules are printed and stored
  in `report.json` but never fail. Change the blocking impacts with
  `ASC_DEV_AUDIT_AXE_FAIL_ON` (comma-separated, `none` reports only); skip axe
  with `--no-axe` or `ASC_DEV_AUDIT_AXE=0`. Unlike the CI gate (php -S), the
  dev site serves loopback requests like a real host, so every tab renders as
  installed. Screenshots + `report.json` go to OUT_DIR; exit 1 means findings.
  Installs `playwright` and `@axe-core/playwright` (the version pinned in
  `tests/a11y/package.json`) into `ASC_DEV_CACHE` (default
  `~/.cache/asc-dev-site`) on first use.
- `with-admin -- CMD` — runs CMD with `ASC_DEV_URL`, `ASC_DEV_ADMIN_USER` and
  `ASC_DEV_ADMIN_PASSWORD` in its environment, for headless browser journeys.
  Use an isolated headless browser context, never a personal browser profile.

## Fixture content

`seed` creates (once) the `asc-fixture-*` items, all tagged with the
`_asc_dev_fixture` meta key: a page, a published post with one valid and one
broken internal link plus an external link, a draft, and two byte-identical
images (one without alt text). They exist to exercise the inventory, link,
media and duplicate audits.
