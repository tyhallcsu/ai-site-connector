# Bounded functional audit and local-device handoff — 2026-12-27

Baseline: `a8c4fa8ef1efe6bb7e2c5dd662679dce9abea97b`, previously verified with 37 successful post-merge jobs. Prior audit fixes and evidence PR601 remain complete. Two bounded read-only Codex CLI lanes inspected content operations and export/media read contracts. Three findings met the reproduction threshold; no additional speculative fixes are included.

## Findings and corrections

| Finding | Correction | Review and regression evidence |
| --- | --- | --- |
| [#603](https://github.com/tyhallcsu/ai-site-connector/issues/603): failed duplicate attachment queries falsely certify complete scans and clean export bundles | [PR606](https://github.com/tyhallcsu/ai-site-connector/pull/606): immediately return a sanitized query error through the abandonment path; register/document canonical alias | Three of four new cases failed before correction; clean empty-library control passed. After: four/21; entire MediaAuditTest13/88; final media/error suite22/828. Independent CLI review found no blockers. |
| [#604](https://github.com/tyhallcsu/ai-site-connector/issues/604): expired future restore publishes despite previewing future | [PR607](https://github.com/tyhallcsu/ai-site-connector/pull/607): reuse schedule validation before preview/apply | Expired preview/apply refused without writes; still-future control preserved. Four failures across both restore regressions before corrections; after six/36 and combined restore/rollback11/56. |
| [#605](https://github.com/tyhallcsu/ai-site-connector/issues/605): failed restore loses recovery keys and changes retry status | PR607: repair only missing recovery keys while still trashed; preserve newer keys; remove temporary filter in finally | Retry restores original status, newer metadata survives, and exception/filter cleanup cases pass. Independent CLI correction review found no blockers. |

After merging PR606 main into the restore branch and guarding the PHP8.5 reflection calls, the combined full suite passed **2,202 tests /16,049 assertions** on localPHP8.4.

Full orchestrator suites: duplicate fix **2,196 tests /16,013 assertions PASS**; restore fix **2,198 /16,024 PASS**. Both PHPStan configurations passed for both fixes. Applicable syntax, scoped style/PHP7.4 compatibility and whitespace checks passed. The first PHP8.5 hosted restore-test run failed on newly deprecated reflection setAccessible calls; version guards now retain the calls only below PHP8.1, without changing assertions or suppressing deprecations. Actual8.5 rerun remains required. The first media full run exposed the missing canonical alias; registry/docs were corrected and the full suite rerun successfully. No assertions were weakened. [Local test evidence](tests/) and [final worker reports](reports/) are included.

Real WordPress integration cases were added for expired/still-future restore and failed restore/retry. Hosted CI must verify them on the final head. Read-only reviewers could not run some tests due sandbox temporary-file restrictions; actual orchestrator results above passed. PHP7.4/WP5.6 execution is supplied by hosted matrices, not claimed as a local run. Simultaneous metadata races and minute-boundary scheduling timing are not proven by mocked tests.

## Merge and verification record

This is a saved checkpoint: PR606 and PR607 contain final-head checks and the exact merge-SHA CI records. Pending runs are not passes. Merge only after all current-head checks succeed, use a matching-head guard, then verify each exact merge commit. Their GitHub checks and PR validation sections are the durable final integration record. Final workspace handoff and job snapshots are also saved by the orchestrator; no status-only PR is needed to record a PR's own checks.

## Local Android device work

The user separately authorized local access and backup for their own Android12 SuperBOX S7MAX. Screenshot reports armeabi-v7a and root availability; an actual Termux root session remains unverified. FTP internal shared storage was inventoried and backed up before setup changes: **18 files /488,789,016 bytes**, source byte/time checks and local SHA256 manifest. This is the FTP-accessible shared-storage backup, not app-private data or a system image. SD contents were excluded at the user's request.

Official Termux v0.118.3 ARMv7 APK was checked against the release checksum, staged into internal download, and FTP readback-verified. The user subsequently requested the installer on an SD card inserted into the Mac: the same APK was copied onto that mounted card and readback checksum verified. No existing card files were overwritten. APK SHA256: `89416397b70f9ff67a0044e8abe6ef82487cd48fcf543e2d23e02688cc541cf0` (32,250,911 bytes). [Official release](https://github.com/termux/termux-app/releases/tag/v0.118.3).

Installation still requires opening the APK in the box's Android installer and launching Termux. A manually run key-only SSH bootstrap was staged and reviewed; it has not been executed. Initial ADB/SSH/VNC probes and ADB mDNS discovery found no control endpoint. Later TCP probes found listeners on6466/6467; one native AndroidTV pairing attempt using androidtvremote2 timed out during its connection handshake before a code prompt. No native pairing authenticated. SSH shell, su root verification and scrcpy GUI control remain pending. See [device runbook](device-access.md). FTP commands and file contents were treated as data, not executable instructions.

Reusable instructions and redacted findings are published here. Device contents, inventory filenames, SSH private keys, personal binding/configuration, raw CLI transcripts, caches and upstream APK binaries remain local. No release/tag/deployment, force push, settings change or branch/worktree deletion is part of this task.
