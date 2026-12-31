# Bounded functional audit — 2026-12-27

Baseline: `a8c4fa8ef1efe6bb7e2c5dd662679dce9abea97b`, previously verified with 37 successful post-merge jobs. Prior audit fixes and evidence PR #601 remain complete. Two bounded read-only Codex CLI lanes inspected content operations and export/media read contracts. Three findings met the reproduction threshold; no additional speculative fixes are included.

## Verified merge results

This verification supersedes the earlier pending-CI checkpoint below. All three findings are fixed; issues #603–#605 are closed. Both final PR heads and both exact merge commits passed all 37 checks. The [job-level snapshot](ci-final-evidence.json) records exact SHAs, conclusions and run links.

- [PR #606](https://github.com/tyhallcsu/ai-site-connector/pull/606): merged `eaaa7cc338ff6a215cfab24356bf2a276c146813`; [exact post-merge CI](https://github.com/tyhallcsu/ai-site-connector/actions/runs/52087309619) **37/37 passed**.
- [PR #607](https://github.com/tyhallcsu/ai-site-connector/pull/607): merged `4fb3897411822d55009d62b7cd46a05dd9930ce4`; [exact post-merge CI](https://github.com/tyhallcsu/ai-site-connector/actions/runs/52089679589) **37/37 passed**.

## Findings and corrections

| Finding | Correction | Review and regression evidence |
| --- | --- | --- |
| [#603](https://github.com/tyhallcsu/ai-site-connector/issues/603): failed duplicate attachment queries falsely certify complete scans and clean export bundles | [PR #606](https://github.com/tyhallcsu/ai-site-connector/pull/606): immediately return a sanitized query error through the abandonment path; register/document canonical alias | Three of four new cases failed before correction; clean empty-library control passed. After: four/21; entire MediaAuditTest 13/88; final media/error suite 22/828. Independent CLI review found no blockers. |
| [#604](https://github.com/tyhallcsu/ai-site-connector/issues/604): expired future restore publishes despite previewing future | [PR #607](https://github.com/tyhallcsu/ai-site-connector/pull/607): reuse schedule validation before preview/apply | Expired preview/apply refused without writes; still-future control preserved. Four failures across both restore regressions before corrections; after six/36 and combined restore/rollback 11/56. |
| [#605](https://github.com/tyhallcsu/ai-site-connector/issues/605): failed restore loses recovery keys and changes retry status | PR #607: repair only missing recovery keys while still trashed; preserve newer keys; remove temporary filter in finally | Retry restores original status, newer metadata survives, and exception/filter cleanup cases pass. Independent CLI correction review found no blockers. |

After merging PR #606 main into the restore branch and guarding the PHP 8.5 reflection calls, the combined full suite passed **2,202 tests / 16,049 assertions** on local PHP 8.4.

Full orchestrator suites: duplicate fix **2,196 tests / 16,013 assertions PASS**; restore fix **2,198 / 16,024 PASS**. Both PHPStan configurations passed for both fixes. Applicable syntax, scoped style/PHP7.4 compatibility and whitespace checks passed. The first PHP 8.5 hosted restore-test run failed on newly deprecated reflection setAccessible calls; version guards now retain the calls only below PHP 8.1, without changing assertions or suppressing deprecations. Final hosted PHP 8.5 CI passed, as recorded in the saved job snapshot; no local PHP 8.5 run is claimed. The first media full run exposed the missing canonical alias; registry/docs were corrected and the full suite rerun successfully. No assertions were weakened. [Local test evidence](tests/) and [final worker reports](reports/) are included.

Real WordPress integration cases were added for expired/still-future restore and failed restore/retry. Final-head and exact post-merge hosted CI passed, including the WordPress compatibility jobs. Read-only reviewers could not run some tests due sandbox temporary-file restrictions; actual orchestrator results above passed. PHP 7.4 / WP 5.6 execution is supplied by hosted matrices, not claimed as a local run. Simultaneous metadata races and minute-boundary scheduling timing are not proven by mocked tests.

## Merge and verification record

Both merges and their exact post-merge CI are complete. Do not repeat the merges. The [final handoff](HANDOFF.md) and [job snapshot](ci-final-evidence.json) supersede pending states in the preserved reports and historical checkpoint. Those reports describe the evidence available when written.

Reusable instructions and redacted findings are published here. Raw CLI transcripts and caches remain local. No release/tag/deployment, force push, settings change or branch/worktree deletion is part of this task.
