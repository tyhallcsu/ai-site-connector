Changed only [tests/runtime-smoke.sh:163](https://github.com/tyhallcsu/ai-site-connector/blob/b3fd47ac7f9023ea1b48e25e9877186d8d594983/tests/runtime-smoke.sh#L163): added `DISABLE_WP_CRON = true` to generated config before server startup/HTTP, with a comment explaining the publication-marker race.

The cause notes’ exact checksum match supports `do_pings` deleting `_pingme`/`_encloseme` between snapshots. Explicit cron scheduling/callback tests and full immutability assertions remain unchanged.

Verification passed:

- Bash syntax checks.
- Generated PHP lint and evaluation confirming the constant is strictly `true`.
- CI helper suite: 136 tests, 3 skipped.
- `git diff --check`.

No brittle regression added; existing helpers lack a startup/config execution contract. Full runtime smoke was not run. No commits, remote writes, deployments, global services, or agents.
