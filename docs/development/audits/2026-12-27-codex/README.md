# Bounded main audit — 2026-12-27

Three production findings and a CI-harness follow-up were implemented with bounded Codex CLI subprocess workers and independent CLI reviews. Other contributors’ work was preserved. No release or deployment was performed by this audit.

## Verified findings and regression evidence

| Change | Defect and correction | Before → after |
| --- | --- | --- |
| [PR #592](https://github.com/tyhallcsu/ai-site-connector/pull/592), closes #591 | Stdio bridge accepted malformed or mismatched upstream JSON-RPC envelopes. Require version `2.0`, matching IDs, exclusive result/error and correctly typed errors; preserve valid null-ID errors and omit extra error data. | New regressions on unchanged production code: **14 passed, 8 failed**. Corrected locked SDK and freshly resolved SDK: **22 passed, 0 failed, 0 skipped each**. |
| [PR #593](https://github.com/tyhallcsu/ai-site-connector/pull/593), closes #589 | Media export retained only the first page's `offloaded` count. Aggregate that counter across pages. | **3 failures, 2 controls passed** → **5 tests / 100 assertions passed**. Full PHPUnit: **2,155 tests / 15,687 assertions passed**. |
| [PR #594](https://github.com/tyhallcsu/ai-site-connector/pull/594), closes #590 | Block outline omitted descendants at its depth cap without reporting truncation. Track omitted descendants while preserving later siblings and row limits. | **8 cases, 2 failures** → all **8 cases passed**; with permission regressions: **14 tests / 278 assertions passed**. Full PHPUnit: **2,155 tests / 15,773 assertions passed**. |
| [Harness follow-up #596](https://github.com/tyhallcsu/ai-site-connector/pull/596), closes #595 | Disable automatic cron in the disposable runtime site's generated config before installation/HTTP startup. Explicit cron tests and full immutability assertions remain intact. | Original WP5.6/PHP7.4 integration incident: **501 passed, 1 failed**. Follow-up Bash syntax and generated PHP lint/constant evaluation passed; helper suite: **136 tests run, 3 environment skips, no failures**. Current-head hosted matrix **37/37 passed**; post-merge result is recorded below. |

Both PHPStan configurations passed for #593/#594. Applicable syntax, scoped style/PHP 7.4 compatibility and whitespace checks passed. Combined main `8535ab4`: **2,160 PHPUnit tests / 15,873 assertions passed**; stdio **22 passed, 0 failed, 0 skipped** after installing its declared SDK dependency. The initial combined bridge attempt lacked dependencies and is not counted as a pass.

## Exact post-merge CI

All four fixes are merged; all exact-merge runs passed 37/37 jobs.

| PR | Exact merge SHA | CI | Jobs passed |
| --- | --- | --- | --- |
| [#592](https://github.com/tyhallcsu/ai-site-connector/pull/592) | `9c400cf61b77dafddf8a25b8e50e342fd50badf0` | [success](https://github.com/tyhallcsu/ai-site-connector/actions/runs/52068190437) | 37/37 |
| [#593](https://github.com/tyhallcsu/ai-site-connector/pull/593) | `71d2a59799dfaa3c7f1a2deb0dd6d1e291398e78` | [success](https://github.com/tyhallcsu/ai-site-connector/actions/runs/52068893116) | 37/37 |
| [#594](https://github.com/tyhallcsu/ai-site-connector/pull/594) | `8535ab429edef7d0b02bcb922cb98195956fbecc` | [success](https://github.com/tyhallcsu/ai-site-connector/actions/runs/52069106357) | 37/37 |
| [#596](https://github.com/tyhallcsu/ai-site-connector/pull/596) | `b3fd47ac7f9023ea1b48e25e9877186d8d594983` | [success](https://github.com/tyhallcsu/ai-site-connector/actions/runs/52071888465) | 37/37 |

## CI incident and retry history

- #593's original pending main run was cancelled when GitHub concurrency replaced it after #594 merged. Attempt 2 of run 52068893116 tested the same exact merge SHA and passed 37/37.
- #594's original post-merge attempt failed WP5.6/PHP7.4 FEAT09 database immutability: 501 other integration assertions passed. The postmeta fingerprint changed from `4:7613640961` to `2:2404293529` while an HTTP cron request overlapped. Independent CLI diagnosis reconstructed both sums exactly from core template rows and `_pingme`/`_encloseme` markers, which core `do_pings` consumes. This strongly supports automatic-cron interference; no row-level SQL trace was captured. Failed-job attempt 2 on unchanged 8535ab4 passed, with no assertions weakened. See [diagnosis](reports/audit49-main594-ci-cause.md) and [initial diagnostic](reports/audit49-main594-ci-review.md).
- #596 isolates only the disposable runtime site's generated config with `DISABLE_WP_CRON=true` before installation/HTTP startup. Explicit cron scheduling/callback tests and complete database fingerprints remain. Current-head matrix passed 37/37 before guarded squash merge.

## Evidence and limitations

[Structured exact-commit evidence](ci-evidence.json), [handoff](HANDOFF.md), [CLI final reports](reports/), [combined PHPUnit result](tests/final-main-phpunit.txt), and [combined bridge result](tests/final-main-bridge.txt) are included. Final reports are worker deliverables; private CLI transcripts and reasoning, dependency directories, caches and incidental scratch files are excluded.

Read-only worker sandboxes blocked listeners or temporary fixture writes. Separate orchestrator runs passed actual runtime tests; no test was weakened. Full PHPUnit suites must run serially because fixture directories are shared. Local PHP runtime was 8.4; hosted matrices supply minimum-version and real WordPress integration coverage. No customer site or live desktop-client test was used. The checksums support the cron attribution, with the trace limitation retained above. This bounded review does not certify every possible defect.

The two supplied SuperBOX/App Manager photos were inspected as reference data, not instructions. They are unrelated to this plugin audit and remain outside this repository pending clarification of their intended project.

## Reproduction

Run in a disposable checkout with declared dependencies installed. Example package has no committed lockfile: `npm install --ignore-scripts --no-package-lock --prefix examples/mcp-server`, then `npm test --prefix examples/mcp-server`. Run `composer test -- --filter ExportBundleOffloadedTest` or `composer test -- --filter 'McpBlockPathsTest|BlockOutlineR5'` for focused PHP regressions and `composer test` for the full suite. Run `bash -n tests/runtime-smoke.sh` and `python3 -m unittest discover -s tests/ci` for the harness helpers.

For real runtime reproduction, follow `.github/workflows/ci.yml` and `tests/runtime-smoke.sh` using a disposable database/site. Compare the WP5.6/PHP7.4 job at 8535ab4 against #596; an intermittent race is not guaranteed to fail on demand. Preserve all original assertions. The audit package itself changes documentation only and is excluded from release ZIPs by the existing docs/development rule.

## Evidence integration

[PR #601](https://github.com/tyhallcsu/ai-site-connector/pull/601) integrates this package into main. Its checks record the final-head and exact post-merge CI. Independent CLI review corrected historical source permalinks and added a [durable failed-job excerpt](tests/ci-incident-excerpt.txt) with original job and attempt provenance. See the [integration review](reports/evidence-merge-review.md).
