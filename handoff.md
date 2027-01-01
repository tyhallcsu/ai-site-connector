# Handoff — AI Site Connector

<!-- autonomous-run:start -->
## Round 62 done, no release cut (2027-01-01 08:35 MST)

- **Audit:** main 8e5f9e9, 4 read-only lanes (asc62-audit-sec, asc62-audit-api, asc62-audit-ux, asc62-audit-qa). 12 findings: 0 P1, 5 P2, 7 P3. All fixed.
- **Round 62 fixes (merged, main CI green):**
  - #689 R62API-01, R62QA-02 asc62-api1 (a17098a).
  - #690 R62QA-04, R62QA-05 asc62-qa2 (518866c).
  - #692 R62UX-01, R62UX-02 asc62-ux1 (a020362).
  - #693 R62QA-01, R62QA-03 asc62-qa1 (381171f).
  - #694 R62API-02, R62SEC-03 asc62-api2 (c5bbc7b).
  - #691 R62SEC-01, R62SEC-02 asc62-sec1 (c484ff1).
- **Release:** none cut this round; Tyler tags releases only when he asks. The latest release is v0.74.0 (#688, 8e5f9e9), published after the "Round 61 done" block below was written.
- **State:** no lanes running.
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo) and DX-01.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).

## Round 61 done, no release cut (2027-01-01 04:46 MST)

- **Audit:** main 778471c, 4 read-only lanes (asc61-audit-sec, asc61-audit-api, asc61-audit-ux, asc61-audit-qa). 9 findings: 0 P1, 5 P2, 4 P3. All fixed.
- **Round 61 fixes (merged, main CI green):**
  - #681 R61UX-04 asc61-ux2 (f1d75e4).
  - #682 R61SEC-01 asc61-sec1 (f3df63c).
  - #683 R61API-02 asc61-api2 (70ef408).
  - #684 R61UX-03 asc61-ux1 (ebfcac5).
  - #686 R61QA-01, R61UX-01, R61QA-02, R61UX-02 asc61-qa1 (904a9f0).
  - #685 R61API-01 asc61-api1 (ab79226).
- **Release:** none cut this round; Tyler tags releases only when he asks. The latest release is v0.73.0 (#680, 778471c), published after the "Round 60 done" block below was written.
- **State:** no lanes running.
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo) and DX-01.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).

## Round 60 done, no release cut (2026-12-31 20:48 MST)

- **Audit:** main 8eee764, 4 read-only lanes (asc60-audit-sec, asc60-audit-api, asc60-audit-ux, asc60-audit-qa). 13 findings: 0 P1, 3 P2, 10 P3. All fixed.
- **Round 60 fixes (merged, main CI green):**
  - #673 R60API-06, R60UX-01 asc60-ux1 (f1fff9b).
  - #674 R60UX-02, R60UX-03 asc60-ux2 (4cd0a31).
  - #675 R60API-01, R60API-05 asc60-api1 (7f2487f).
  - #676 R60API-03, R60SEC-01 asc60-api3 (8656b28).
  - #677 R60QA-01, R60QA-02, R60QA-03 asc60-qa1 (dad5fff).
  - #678 R60API-02, R60API-04 asc60-api2 (9fffea5).
- **Release:** none cut this round; Tyler tags releases only when he asks. The latest release is v0.72.0 (#672, 8eee764), published after the "Round 59 done" block below was written.
- **State:** no lanes running.
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo) and DX-01.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).

## Round 59 done, no release cut (2026-12-31 17:40 MST)

- **Audit:** main 2461ca2, 4 read-only lanes (asc59-audit-sec, asc59-audit-api, asc59-audit-ux, asc59-audit-qa). 10 findings: 0 P1, 2 P2, 8 P3. All fixed.
- **Round 59 fixes (merged, main CI green):**
  - #665 R59API-02, R59API-03 asc59-api2 (cf7361d).
  - #666 R59UX-01, R59UX-02 asc59-ux1 (aaeca9c).
  - #668 R59QA-02 asc59-qa1 (9ad1354).
  - #667 R59UX-03 asc59-ux2 (82a9523).
  - #670 R59QA-01, R59QA-03 asc59-qa2 (7178715).
  - #669 R59API-01, R59API-04 asc59-api1 (2e4c767).
- **Release:** none cut this round; Tyler tags releases only when he asks.
- **Drift:** issue #649 is closed.
- **State:** no lanes running.
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo) and DX-01.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).

## v0.71.0 released, round 59 in progress (2026-12-31 16:08 MST)

Updates the "Round 58 done" block below, which was written before the release.

- **Release:** v0.70.0 was cut after round 57 and v0.71.0 after round 58 (#664, 2461ca2; published 2026-12-31T21:03:42Z).
- **Merged since round 57:** #650 round 57 status (13cf36b), #652 PHPStan limits for a busy machine (e715809), #661 unrelated notes removed (f554ef8), #662 dependency drift fix (8ad0115).
- **Round 59 merged:** #665 (cf7361d), #666 (aaeca9c), #668 (9ad1354).
- **Open:** #667, #669 and #670.
- **Drift:** issue #649 closes itself on the next passing drift run.
- **ZIP-BUDGET:** no longer proposed; the budget was raised to 768 KiB (#557).
- **Pause (history):** the external drive that holds the worktrees hung on 2026-12-29 and the Mac was restarted on 2026-12-30. Round 58 landing finished on 2026-12-31.
- **Cleanup:** 213 local branches with merged PRs deleted. Each tip was contained in its merged PR's head.

## Round 58 done, no release cut (2026-12-31 13:04 MST)

- **Audit:** main 9715c12, 4 read-only lanes (asc58-audit-sec, asc58-audit-api, asc58-audit-ux, asc58-audit-qa). 14 findings: 0 P1, 6 P2, 8 P3. All fixed.
- **Round 58 fixes (merged, main CI green):**
  - #654 R58SEC-01 asc58-sec1 (d58b66b).
  - #655 R58SEC-02 asc58-sec2 (56ee256).
  - #656 R58API-03 asc58-api1 (2c4be8d).
  - #657 R58API-01, R58API-02, R58QA-01, R58UX-01, R58API-06, R58UX-02, R58UX-03, R58UX-04 asc58-api2 (b753a60).
  - #658 R58API-04 asc58-api3 (818e905).
  - #659 R58API-05, R58QA-02 asc58-api4 (ce99924).
- **Release:** none cut this round; Tyler tags releases only when he asks.
- **State:** no lanes running.
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo), DX-01 and ZIP-BUDGET.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).

## Round 57 done, no release cut (2026-12-28 14:16 MST)

- **Audit:** main 23b098a, 4 read-only lanes (asc57-audit-sec, asc57-audit-api, asc57-audit-ux, asc57-audit-qa). 13 findings: 0 P1, 8 P2, 5 P3. All fixed.
- **Round 57 fixes (merged, main CI green):**
  - #643 R57UX-01, R57UX-02 asc57-ux1 (4ace2b0).
  - #644 R57UX-04, R57UX-06 asc57-ux2 (cecdfd6).
  - #645 R57SEC-01, R57SEC-02 asc57-sec1 (968645d).
  - #646 R57API-02, R57API-03 asc57-api1 (eae48de).
  - #647 R57API-01, R57UX-03, R57QA-01 asc57-api2 (a61dbfe).
  - #648 R57API-04, R57UX-05 asc57-api3 (ec512b4).
- **Release:** none cut this round; Tyler tags releases only when he asks.
- **State:** no lanes running.
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo), DX-01 and ZIP-BUDGET.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).

## Round 56 done, no release cut (2026-12-27 21:45 MST)

- **Audit:** main 00e13b3, 4 read-only lanes (asc56-audit-sec, asc56-audit-api, asc56-audit-ux, asc56-audit-qa). 4 findings: 0 P1, 3 P2, 1 P3. All fixed.
- **Round 56 fixes (merged, main CI green):**
  - #636 R56UX-01 asc56-ux1 (1c650a8).
  - #637 R56API-01 asc56-api1 (1783f81).
  - #638 R56QA-01 asc56-qa1 (17b4c41).
  - #639 R56SEC-01 asc56-sec1 (f60ef33).
- **Release:** none cut this round; Tyler tags releases only when he asks.
- **State:** no lanes running.
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo), DX-01 and ZIP-BUDGET.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).

## Round 55 done, no release cut (2026-12-27 19:47 MST)

- **Audit:** main cd6f9ad, 4 read-only lanes (asc55-audit-sec, asc55-audit-api, asc55-audit-ux, asc55-audit-qa). 3 findings: 0 P1, 2 P2, 1 P3. All fixed.
- **Round 55 fixes (merged, main CI green):**
  - #633 R55UX-01 asc55-ux1 (4dcdffa).
  - #632 R55QA-01, R55API-01 asc55-qa1 (37317e7).
- **Release:** none cut this round; Tyler tags releases only when he asks.
- **State:** no lanes running.
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo), DX-01 and ZIP-BUDGET.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).

## Round 54 done, no release cut (2026-12-27 17:39 MST)

- **Audit:** main bafc60f, 4 read-only lanes (asc54-audit-sec, asc54-audit-api, asc54-audit-ux, asc54-audit-qa). 1 finding: 0 P1, 0 P2, 1 P3. Fixed.
- **Round 54 fixes (merged, main CI green):**
  - #629 R54QA-01 asc54-qa1 (407d518).
- **Release:** none cut this round; Tyler tags releases only when he asks.
- **State:** no lanes running.
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo), DX-01 and ZIP-BUDGET.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).

## Round 53 done, no release cut (2026-12-27 16:24 MST)

- **Audit:** main c577cc7, 4 read-only lanes (asc53-audit-sec, asc53-audit-api, asc53-audit-ux, asc53-audit-qa). 5 findings: 0 P1, 1 P2, 4 P3. All fixed.
- **Round 53 fixes (merged, main CI green):**
  - #626 R53UX-01 R53API-01 R53QA-01 R53QA-02 R53UX-02 asc53-ux1 (d5bf739).
- **Release:** none cut this round; Tyler tags releases only when he asks.
- **State:** no lanes running.
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo), DX-01 and ZIP-BUDGET.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).

## Round 52 done, no release cut (2026-12-27 13:20 MST)

- **Audit:** main ba551cd, 4 read-only lanes (asc52-audit-sec, asc52-audit-api, asc52-audit-ux, asc52-audit-qa). 1 finding: 0 P1, 0 P2, 1 P3. Fixed.
- **Round 52 fixes (merged, main CI green):**
  - #623 R52UX-01 asc52-ux1 (7f5ac1d).
- **Release:** none cut this round; Tyler tags releases only when he asks.
- **State:** no lanes running.
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo), DX-01 and ZIP-BUDGET.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).

## Round 51 done, no release cut (2026-12-27 06:29 MST)

- **Audit:** main 79d0c59, 4 read-only lanes (asc51-audit-sec, asc51-audit-api, asc51-audit-ux, asc51-audit-qa). 2 findings: 0 P1, 2 P2, 0 P3. All fixed.
- **Round 51 fixes (merged one at a time, main CI green):**
  - #620 R51QA-01 asc51-qa1 (452cbfa).
  - #619 R51QA-02 asc51-qa2 (e3c7847).
- **Release:** none cut this round; Tyler tags releases only when he asks.
- **State:** no lanes running.
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo), DX-01 and ZIP-BUDGET.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).

## Round 50 done, no release cut (2026-12-27 04:45 MST)

- **Audit:** main a8c4fa8, 4 read-only lanes (asc50-audit-sec, asc50-audit-api, asc50-audit-ux, asc50-audit-qa). 6 findings: 0 P1, 2 P2, 4 P3. All fixed.
- **Round 50 fixes (merged one at a time, main CI green):**
  - #611 R50UX-01 asc50-ux1 (a1f4295).
  - #609 R50QA-01 asc50-qa1 (7c367bc).
  - #613 R50SEC-01 asc50-sec1 (f581353).
  - #612 R50API-01 asc50-api1 (3b8272f).
  - #610 R50API-02 asc50-api2 (bdf69b3).
  - #608 R50UX-02 asc50-ux2 (9d80651).
- **Release:** none cut this round; Tyler tags releases only when he asks.
- **State:** no lanes running.
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo), DX-01 and ZIP-BUDGET.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).

## Codex functional follow-up — final handoff (2026-12-27 UTC)

PR #606 merged as `eaaa7cc338ff6a215cfab24356bf2a276c146813`; PR #607 merged as `4fb3897411822d55009d62b7cd46a05dd9930ce4`. Each final PR head and each exact merge commit passed **37/37 checks**. Issues #603, #604 and #605 are closed. These merges are complete; do not repeat them.

The combined full suite passed **2,202 tests / 16,049 assertions on local PHP 8.4**. The initial PHP 8.5 reflection deprecation was corrected with a version guard below PHP 8.1; final hosted CI passed. Historical reports retain their original pending states and local verification limits.

See the [final audit handoff](docs/development/audits/2026-12-27-followup/HANDOFF.md) and [job-level CI evidence](docs/development/audits/2026-12-27-followup/ci-final-evidence.json).

## Historical Codex functional follow-up checkpoint (2026-12-27 UTC)

This saved checkpoint is superseded by the final handoff above. Pending states and resume instructions below describe that earlier point in time.

- **Baseline:** main `a8c4fa8`; prior PR601 exact post-merge CI37/37 passed. Existing contributors' work and all worktrees/branches preserved.
- **Findings:** #603 duplicate query failures falsely report clean/complete; #604 expired scheduled restores unexpectedly publish; #605 failed restores lose recovery metadata. Two bounded Codex CLI audits reproduced these, implementations and independent correction reviews completed without blocking findings.
- **PR606:** sanitized duplicate query failure/abandonment plus canonical error alias/docs. Full2196 tests/16013 assertions; focused media/errors22/828; both PHPStan configs pass. Initial full run found the missing alias, corrected before final pass. Merged PR606 as `eaaa7cc` after37/37 final-head checks; exact post-merge CI pending at this checkpoint.
- **PR607:** shared schedule check before preview/apply; preserve missing trash recovery metadata without replacing newer keys, clean temporary filter in finally. Full2198/16024; focused6/36; combined restore/rollback11/56; both PHPStan configs pass. Real WordPress regressions added. Initial PHP8.5 CI found deprecated reflection calls in new tests; guarded below8.1 without weakening assertions. Fresh final-head and exact post-merge CI required.
- **Evidence:** `docs/development/audits/2026-12-27-followup/` contains portable handoff, reports and test logs. PR606/607 checks/validation sections hold final integration outcomes; do not infer pending results passed from this checkpoint.
- **Authority/resume:** normal guarded merges after all final-head checks, exact merge-SHA CI verification, announce merges and save final handoff. No release/tag/deploy, force push, settings changes, protection bypass or branch/worktree deletion. Reconcile live main/PR status first; do not repeat completed merges.

## Round 49 done, no release cut (2026-12-27 00:57 MST)

- **Audit:** main 9c400cf, 4 read-only lanes (asc49-audit-sec, asc49-audit-api, asc49-audit-ux, asc49-audit-qa). 4 findings: 0 P1, 2 P2, 2 P3. All fixed.
- **Round 49 fixes (merged one at a time, main CI green):**
  - #598 R49SEC-01 asc49-sec1 (1dcdbc3).
  - #597 R49QA-01 asc49-qa1 (40c9d8c).
  - #599 R49UX-01, R49UX-02 asc49-ux1 (6216351).
- **Release:** none cut this round; Tyler tags releases only when he asks.
- **State:** no lanes running.
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo), DX-01 and ZIP-BUDGET.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).

## Codex bounded audit — fixes merged, CI follow-up (2026-12-27 UTC)

- **Merged:** #592 / issue #591 (`9c400cf`) validates upstream JSON-RPC envelopes; #593 / #589 (`71d2a59`) aggregates offloaded export counts; #594 / #590 (`8535ab4`) marks depth-truncated outlines while preserving siblings. Each final PR head passed all 37 checks before guarded squash merge. Independent CLI correction reviews found no blockers.
- **Combined main tests:** at `8535ab4`, PHPUnit **2,160 tests / 15,873 assertions** and bridge stdio **22/22** pass. Export and block branch full suites, PHPStan configurations, scoped style/compatibility and focused regressions also passed. Declared Node dependency was installed before the final bridge pass; no dependency change.
- **Post-merge CI:** #592 exact merge run 52068190437 passed **37/37**. #593 original pending run was replaced by GitHub concurrency; same-commit run 52068893116 attempt 2 is being verified. #594 run 52069106357 attempt 1 had one WP5.6/PHP7.4 resolver DB-fingerprint failure; remaining integration assertions (501) and coverage passed. One unchanged failed-job retry is pending. Reconcile actual live results; do not call pending checks passed.
- **Verified harness follow-up #595:** CLI diagnostics reconstructed the exact postmeta checksum change from `_pingme` and `_encloseme` publication markers. WordPress `do_pings` deletes these; an HTTP cron request overlapped the test. This strongly supports automatic-cron interference, without row-level SQL tracing. Define `DISABLE_WP_CRON` in disposable site config before install/HTTP startup. Explicit cron scheduling/callback tests and full immutability assertions remain intact. No production change.
- **Verification:** Bash syntax, generated PHP configuration lint/evaluation and Python CI helpers (136 tests, 3 environment skips) passed. Independent CLI review and hosted CI required for the follow-up. Final outcomes are saved in session `outputs/audit-current-main-handoff.md` and `outputs/audit49-ci-evidence.json`.
- **Scope:** preserve other contributors' release work and all branches/worktrees; no release/tag/deploy, force push, protection bypass or settings change. Maximum two CLI workers. Continue normal guarded merge of #595 fix after checks, then verify exact post-merge CI for every audit fix. No speculative corrections.

## Codex bounded audit — in progress (2026-12-27T06:10:46.545778+00:00)

- **Base:** main `56cf8b3a1571ef0397dc7e9491df45fd6d95d634`; clean standalone checkout reconciled; prior PRs #583–#586 and post-merge CI verified. No existing open fix PRs; #588 is a separate release-preparation workstream and is preserved.
- **Findings:** #589 offloaded media export counts omit later pages; #590 block outlines omit depth-limited descendants without setting truncated; #591 bridge accepts malformed/mismatched JSON-RPC response envelopes. Three bounded review lanes; no customer-site operations or cryptanalysis.
- **Worktrees:** primary guide checkout, branch `fix/codex-bridge-response-envelope`; isolated `work/audit49-export-fix` / branch `fix/codex-export-offloaded-total`; isolated `work/audit49-block-fix` / branch `fix/codex-block-outline-truncation`. PHP workers make local changes only; orchestrator owns GitHub writes and merges. Maximum two concurrent CLI workers.
- **Bridge proof:** original code plus new regressions: 14 passed / 8 failed. Correction: 22 passed / 0 failed / 0 skipped with locked SDK 1.32.3; source/test syntax and whitespace checks pass. Validate 2.0 response shape, matching ids and exclusive result/error; preserve valid null-id errors and omit extra error data.
- **Pending:** independent correction review, latest SDK test, fresh bridge PR CI. PHP implementations/final verification pending. Stage intentional files only; vendor symlinks in task worktrees are local dependencies, never stage them.
- **Authority:** normal guarded merges after current-head checks, exact post-merge CI verification, save actual outcomes. No release, tag, deployment, force push, settings change, branch/worktree deletion or unrelated work.
- **Resume:** `git fetch origin`, reconcile live main/PRs/worktrees, finish bounded regressions and reviews, merge each ready fix with a matching-head guard, then verify exact main CI before the next merge. Final evidence also saved to session `outputs/audit-current-main-handoff.md`.

## Round 48 done, no release cut (2026-12-26 22:42 MST)

- **Audit:** main d2f0998, 4 read-only lanes (asc48-audit-sec, asc48-audit-api, asc48-audit-ux, asc48-audit-qa). 6 findings: 0 P1, 1 P2, 5 P3. All fixed.
- **Round 48 fixes (merged one at a time, main CI green):**
  - #583 R48SEC-01 asc48-sec1 (46d2653).
  - #584 R48SEC-02 asc48-sec2 (f9a3536).
  - #585 R48QA-02 asc48-qa1 (e1e48ea).
  - #582 R48QA-01, R48UX-01, R48UX-02 asc48-qa2 (fe86ab7).
- **Release:** none cut this round; Tyler tags releases only when he asks.
- **State:** no lanes running.
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo), DX-01 and ZIP-BUDGET.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).

## Codex review of PRs #583–#585 — checkpoint (2026-12-27T05:24:39.925091+00:00)

- **Scope/authority:** independently review existing PRs #583, #584 and #585, address findings, merge with normal protections after checks, verify exact post-merge CI; no release/deployment. Preserve other contributors' work.
- **Reviews:** bounded read-only Codex CLI reviews found no blocking findings in all three PRs. The orchestrator also inspected the source/test diffs. No production correction was needed in this review pass.
- **Local verification:** #583 focused R34/R35 tests 26 passed / 294 assertions; both PHPStan configurations pass. #584 redirect source guard tests 13 passed / 45 assertions. #585 full Python CI suite 136 passed; independent targeted suite 23 passed; live npm runtime check passes.
- **#585 merged:** [PR](https://github.com/tyhallcsu/ai-site-connector/pull/585), `e1e48ea16476614589fc6d3277bede3602212269`, after 37 green checks on head `31fef7c`. Exact post-merge CI [52061346850](https://github.com/tyhallcsu/ai-site-connector/actions/runs/52061346850) passed all 37 jobs.
- **#584 merged:** `f9a353666b21ddd340f45b36da0c420aa519ac71`, after all 37 checks passed on reviewed head `3834f758`. Exact post-merge CI [52062385363](https://github.com/tyhallcsu/ai-site-connector/actions/runs/52062385363) pending at this checkpoint.
- **#583:** reviewed source head `b1ae70e0`; latest main including #585 and #584 was merged in without rewriting shared history. Both reviewed PHP changes are byte-identical to the reviewed heads; combined permission/redirect/documentation tests pass 44 tests / 368 assertions. This handoff/work-log checkpoint is saved on its existing PR branch. Recheck all checks on the new PR head before merge.
- **Checkout:** `/Users/bradbanks/Documents/GitHub-ESS/ai-site-connector-guide`; local branch `codex/review-round48-handoff` pushes to existing `fix/asc48-sec1`. No branch deletion or force push.
- **Resume:** `git fetch origin`, reconcile live PR heads/main/worktrees, finish #584 post-merge CI, then guarded merge #583 only after its fresh final-head checks pass and verify its exact post-merge CI. Final merge/CI evidence is also saved in the session's `outputs/pr583-585-handoff.md`; do not infer a pending run passed from this checkpoint.

## Codex #559 HTTP error follow-up — in review (2026-12-27T04:48:03.354904+00:00)

- **Scope:** reuse merged #567 / issue #559, then correct the remaining non-2xx JSON-body echo in the stdio MCP bridge. No WordPress PHP, dependencies or release change.
- **Base / checkout:** `fe86ab7355524cabfb46b889a736605b41366ef2`; `/Users/bradbanks/Documents/GitHub-ESS/ai-site-connector-guide`; branch `fix/codex-559-http-error-bodies`.
- **Existing evidence:** #567 merged as `840db5d`; exact merge CI [52023916799](https://github.com/tyhallcsu/ai-site-connector/actions/runs/52023916799) and base-main CI [52057471322](https://github.com/tyhallcsu/ai-site-connector/actions/runs/52057471322) each passed all 37 jobs. Original five-issue queue remains complete; preserve its record below.
- **New correction:** keep the HTTP status in errors, omit the remote JSON body. Add synthetic HTTP 503 missing-tools, 429 wrong-type-tools and 401 JSON-error regressions, including body/credential markers.
- **Tests:** new tests before fix: 8 passed / 3 failed (body markers echoed). After fix: locked bridge suite 11 passed / 0 failed / 0 skipped (SDK 1.32.3). `node --check` on source/test and `git diff --check` pass.
- **Review / CI:** read-only Codex CLI found the gap; independent correction review found no blocking source/test/doc findings (its sandbox could not run mock listeners; the orchestrator separately ran all 11 tests successfully). [PR #586](https://github.com/tyhallcsu/ai-site-connector/pull/586); current-head CI pending. No live client/site test claimed. No release or deployment.
- **Resume:** fetch origin, reconcile PR head/main and worktree changes, read the matching PR checks, resolve findings, normal guarded merge only after all current-head checks pass, then verify exact post-merge CI and save outcome. No force push or branch deletion.

## Round 47 done, no release cut (2026-12-26 20:00 MST)

- **Audit:** main 70f162e, 4 read-only lanes (asc47-audit-sec, asc47-audit-api, asc47-audit-ux, asc47-audit-qa). 5 findings: 0 P1, 1 P2, 4 P3. All fixed.
- **Round 47 fixes (merged one at a time, main CI green):**
  - #578 R47UX-01, R47UX-02, R47UX-03 asc47-ux1 (1692a3b).
  - #577 R47QA-01 asc47-qa1 (cb66dfc).
  - #579 R47QA-02 asc47-qa2 (b0d107c).
- **Release:** none cut this round; Tyler tags releases only when he asks.
- **State:** no lanes running.
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo), DX-01 and ZIP-BUDGET.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).

## Round 46 done, no release cut (2026-12-26 17:57 MST)

- **Audit:** main 90d9b2f, 4 read-only lanes (asc46-audit-sec, asc46-audit-api, asc46-audit-ux, asc46-audit-qa). 1 finding: 0 P1, 0 P2, 1 P3. Fixed.
- **Round 46 fixes (merged, main CI green):**
  - #573 R46UX-01 asc46-ux1 (b8fdcbd).
- **Release:** none cut this round; Tyler tags releases only when he asks.
- **State:** no lanes running.
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo), DX-01 and ZIP-BUDGET.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).

## Codex queue done, no release cut (2026-12-26 17:38 MST)

- **Scope:** issues #559-#562 and #564 from the independent Codex review. All five closed with evidence comments.
- **Fixes (merged serially through the shared land.sh queue, main CI gate green on each):**
  - #559 MCP bridge silently reports zero tools for a maintenance page: PR #567 (840db5d).
  - #564 Broken-link scanner misses quoted attribute boundaries and scans HTML comments: PR #568 (5f08b12).
  - #560 Desktop MCP setup advertises Node 18 despite newer dependency requirements: PR #571 (ff342f1).
  - #562 Get Started step 5 should guide operators to a signed-in connection test: PR #572 (cb6aabe).
  - #561 WP-CLI create-user reuses one default email across different usernames: PR #570 (a060194).
- **Evidence per PR:** regression test failing before the fix and passing after, independent review gate passed on the merged head, PR CI gate and push CI gate green.
- **Merge note:** #571 and #570 needed main merged in after #565's README overhaul; their README edits were re-applied to the new README / docs/OPERATOR_REFERENCE.md and the POT regenerated.
- **Not verified:** real Claude Desktop / Cursor GUI for #560 (no GUI available). The exact mcp-remote command was run in Docker: Node 22 and 24 pass, Node 18 fails.
- **Release:** none cut; Tyler tags releases only when he asks. Main at a060194 after the last merge.
- **State:** no lanes running.

## Round 45 done, no release cut (2026-12-26 15:08 MST)

- **Audit:** main 0553f1c, 4 read-only lanes (asc45-audit-sec, asc45-audit-api, asc45-audit-ux, asc45-audit-qa). 5 findings: 0 P1, 2 P2, 3 P3. All fixed.
- **Round 45 fixes (merged one at a time, main CI green):**
  - #556 R45SEC-01 asc45-sec1 (fbe4a9f).
  - #554 R45QA-01 asc45-qa1 (56f4bc6).
  - #553 R45API-01 asc45-api1 (7a10e82).
  - #555 R45UX-01 and R45UX-02 asc45-ux1 (334271d).
- **Release:** none cut this round; Tyler tags releases only when he asks.
- **State:** no lanes running.
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo), DX-01 and ZIP-BUDGET.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).

## Round 44 done, no release cut (2026-12-26 08:09 MST)

- **Audit:** main d48d7e0, 4 read-only lanes (asc44-audit-sec, asc44-audit-api, asc44-audit-ux, asc44-audit-qa). 5 findings: 0 P1, 2 P2, 3 P3. All fixed.
- **Round 44 fixes (merged one at a time, main CI green):**
  - #549 R44SEC-01 asc44-sec1 (b59d5ad).
  - #548 R44API-01 asc44-api1 (522c0ae).
  - #547 R44API-02 asc44-api2 (72598d3).
  - #546 R44UX-01 asc44-ux1 (bbc61be).
  - #550 R44UX-02 asc44-ux2 (70f2e47).
- **Release:** none cut this round; Tyler tags releases only when he asks.
- **State:** no lanes running.
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo), DX-01 and ZIP-BUDGET.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).

## Round 43 done, no release cut (2026-12-26 05:26 MST)

- **Audit:** main b8d6360, 4 read-only lanes (asc43-audit-sec, asc43-audit-api, asc43-audit-ux, asc43-audit-qa). 2 findings: 0 P1, 0 P2, 2 P3. All fixed.
- **Round 43 fixes (merged one at a time, main CI green):**
  - #542 R43UX-01 asc43-ux1 (8efe029).
  - #543 R43QA-01 asc43-qa1 (c53d4ce).
- **Release:** none cut this round; Tyler tags releases only when he asks.
- **State:** no lanes running.
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo), DX-01 and ZIP-BUDGET.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).

## Round 42 done, no release cut (2026-12-26 04:11 MST)

- **Audit:** main 84d5ea0, 4 read-only lanes (asc42-audit-sec, asc42-audit-api, asc42-audit-ux, asc42-audit-qa). 3 findings: 0 P1, 2 P2, 1 P3. All fixed.
- **Round 42 fixes (merged one at a time, main CI green):**
  - #537 R42SEC-01 asc42-sec1 (097bd89).
  - #538 R42API-01 asc42-api1 (acd91f0).
  - #536 R42QA-01 asc42-qa1 (322cfa3).
- **Release:** none cut this round; Tyler tags releases only when he asks.
- **State:** no lanes running.
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo), DX-01 and ZIP-BUDGET.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).

## Round 41 done, no release cut (2026-12-26 01:12 MST)

- **Audit:** main 7cad7e0, 4 read-only lanes (asc41-audit-sec, asc41-audit-api, asc41-audit-ux, asc41-audit-qa). 4 findings: 0 P1, 1 P2, 3 P3. All fixed.
- **Round 41 fixes (merged one at a time, main CI green):**
  - #532 R41UX-01 asc41-ux1 (9a6493b).
  - #531 R41API-01 asc41-api1 (dd4d11a).
  - #530 R41UX-02 asc41-ux2 (9c2d943).
  - #533 R41QA-01 asc41-qa1 (f9458e3).
- **Release:** none cut this round; Tyler tags releases only when he asks.
- **State:** no lanes running.
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo), DX-01 and ZIP-BUDGET.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).

## Round 40 done, no release cut (2026-12-25 23:20 MST)

- **Audit:** main abdcb5f, 4 read-only lanes (asc40-audit-sec, asc40-audit-api, asc40-audit-ux, asc40-audit-qa). 2 findings: 0 P1, 1 P2, 1 P3. All fixed.
- **Round 40 fixes (merged, main CI green):**
  - #527 R40QA-01, R40SEC-01 asc40-qa1 (f4c139c).
- **Release:** none cut this round; Tyler tags releases only when he asks.
- **State:** no lanes running.
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo), DX-01 and ZIP-BUDGET.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).

## Round 39 done, no release cut (2026-12-25 22:21 MST)

- **Audit:** main 42fc302, 4 read-only lanes (asc39-audit-sec, asc39-audit-api, asc39-audit-ux, asc39-audit-qa). 5 findings: 0 P1, 4 P2, 1 P3. All fixed.
- **Round 39 fixes (merged one at a time, main CI green):**
  - #524 R39SEC-01 asc39-sec1 (e9104a1).
  - #522 R39QA-01 asc39-qa1 (90e3bd6).
  - #523 R39UX-01, R39UX-02 asc39-ux1 (2b4a77a).
  - #521 R39QA-02 asc39-qa2 (89dc534).
- **Release:** none cut this round; Tyler tags releases only when he asks.
- **State:** no lanes running.
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo), DX-01 and ZIP-BUDGET.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).

## Round 38 done, no release cut (2026-12-25 20:13 MST)

- **Audit:** main 9214fb8, 4 read-only lanes (asc38-audit-sec, asc38-audit-api, asc38-audit-ux, asc38-audit-qa). 5 findings: 0 P1, 1 P2, 4 P3. All fixed.
- **Round 38 fixes (merged one at a time, main CI green):**
  - #515 R38QA-01 asc38-qa1 (fbee929).
  - #516 R38UX-02 asc38-ux2 (81678a9).
  - #517 R38SEC-01, R38SEC-02 asc38-sec1 (82efe6f).
  - #518 R38UX-01 asc38-ux1 (2330e9b).
- **Release:** none cut this round; Tyler tags releases only when he asks.
- **State:** no lanes running.
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo), DX-01 and ZIP-BUDGET.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).

## Round 37 done, no release cut (2026-12-25 17:11 MST)

- **Audit:** main 61a92ac, 4 read-only lanes (asc37-audit-sec, asc37-audit-api, asc37-audit-ux, asc37-audit-qa). 4 findings: 0 P1, 0 P2, 4 P3. All fixed.
- **Round 37 fixes (merged one at a time, main CI green):**
  - #509 R37API-01 asc37-api1 (5ad6550).
  - #510 R37UX-02 asc37-ux2 (589236c).
  - #511 R37UX-01 asc37-ux1 (3fb3a65).
  - #512 R37UX-03 asc37-ux3 (effca6d).
- **Release:** none cut this round; Tyler tags releases only when he asks.
- **State:** no lanes running.
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo), DX-01 and ZIP-BUDGET.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).

## Round 36 done, no release cut (2026-12-25 15:29 MST)

- **Audit:** main 754542c, 4 read-only lanes (asc36-audit-sec, asc36-audit-api, asc36-audit-ux, asc36-audit-qa). 1 finding: 0 P1, 0 P2, 1 P3. Fixed.
- **Round 36 fixes (merged, main CI green):**
  - #506 R36UX-01 asc36-ux1 (3572684).
- **Release:** none cut this round; Tyler tags releases only when he asks.
- **State:** no lanes running.
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo), DX-01 and ZIP-BUDGET.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).

## Round 35 done, no release cut (2026-12-25 14:16 MST)

- **Audit:** main 8516c09, 4 read-only lanes (asc35-audit-sec, asc35-audit-api, asc35-audit-ux, asc35-audit-qa). 2 findings: 0 P1, 1 P2, 1 P3. Both fixed.
- **Round 35 fixes (all merged one at a time, main CI green):**
  - #499 R35SEC-01 asc35-sec1 (16aaf42).
  - #503 R35API-01 asc35-api1 (35629b6).
- **Release:** none cut this round; Tyler tags releases only when he asks.
- **State:** no lanes running.
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo), DX-01 and ZIP-BUDGET.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).

## Round 34 done, no release cut (2026-12-25 12:55 MST)

- **Audit:** main 6e06f77, 4 read-only lanes (asc34-audit-sec, asc34-audit-api, asc34-audit-ux, asc34-audit-qa). 5 findings: 0 P1, 1 P2, 4 P3. All 5 fixed.
- **Round 34 fixes (all merged one at a time, main CI green):**
  - #496 R34SEC-01, R34QA-01, R34QA-02 asc34-sec1 (97b52fd).
  - #495 R34UX-01 asc34-ux1 (e6b4786).
  - #494 R34UX-02 asc34-ux2 (0889d51).
- **Release:** none cut this round; Tyler tags releases only when he asks.
- **State:** no lanes running.
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo), DX-01 and ZIP-BUDGET.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).

## Round 33 done, no release cut (2026-12-25 11:23 MST)

- **Audit:** main 3432948, 4 read-only lanes (asc33-audit-sec, asc33-audit-api, asc33-audit-ux, asc33-audit-qa). 5 findings: 0 P1, 1 P2, 4 P3. All 5 fixed.
- **Round 33 fixes (all merged one at a time, main CI green):**
  - #491 R33SEC-01, R33SEC-02 asc33-sec1 (cd2f948).
  - #488 R33API-01 asc33-api1 (788d1a4).
  - #489 R33UX-01 asc33-ux1 (f1e73a9).
  - #490 R33UX-02 asc33-ux2 (d2134af).
- **Release:** none cut this round; Tyler tags releases only when he asks.
- **State:** no lanes running.
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo), DX-01 and ZIP-BUDGET.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).

## Round 32 done, no release cut (2026-12-25 07:32 MST)

- **Audit:** main 3125dc8, 4 read-only lanes (asc32-audit-sec, asc32-audit-api, asc32-audit-ux, asc32-audit-qa). 5 findings: 0 P1, 2 P2, 3 P3. All 5 fixed.
- **Round 32 fixes (all merged one at a time, main CI green):**
  - #484 R32SEC-01 asc32-sec1 (d648c0d).
  - #485 R32API-01, R32API-02, R32API-03 asc32-api1 (0934885).
  - #483 R32UX-01 asc32-ux1 (edbb1e3).
- **Release:** none cut this round; Tyler tags releases only when he asks.
- **State:** no lanes running.
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo), DX-01 and ZIP-BUDGET.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).

## Round 31 done, no release cut (2026-12-25 05:52 MST)

- **Audit:** main 9c464ea, 4 read-only lanes (asc31-audit-sec, asc31-audit-api, asc31-audit-ux, asc31-audit-qa). 4 findings: 0 P1, 2 P2, 2 P3. All 4 fixed.
- **Round 31 fixes (all merged one at a time, main CI green):**
  - #478 R31SEC-01 asc31-sec1 (9c55cbb).
  - #477 R31UX-01 asc31-ux1 (ce46d5e).
  - #479 R31UX-02 asc31-ux2 (6b38bfa).
  - #480 R31QA-01 asc31-qa1 (d5e1ac1).
- **Release:** none cut this round; Tyler tags releases only when he asks.
- **State:** no lanes running.
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo), DX-01 and ZIP-BUDGET.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).

## Round 30 done, no release cut (2026-12-25 03:45 MST)

- **Audit:** main 85665b6, 4 read-only lanes (asc30-audit-sec, asc30-audit-api, asc30-audit-ux, asc30-audit-qa). 4 findings: 0 P1, 0 P2, 4 P3. All 4 fixed.
- **Round 30 fixes (all merged one at a time, main CI green):**
  - #473 R30SEC-01 asc30-sec1 (104f58b).
  - #472 R30API-01 asc30-api1 (fb1bfeb).
  - #474 R30UX-01 asc30-ux1 (6b50c5d).
  - #471 R30UX-02 asc30-ux2 (5347d3f).
- **Release:** none cut this round; Tyler tags releases only when he asks.
- **State:** no lanes running.
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo), DX-01 and ZIP-BUDGET.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).

## Round 29 done, no release cut (2026-12-25 02:00 MST)

- **Audit:** main c4aab76, 4 read-only lanes (asc29-audit-sec, asc29-audit-api, asc29-audit-ux, asc29-audit-qa). 5 findings: 0 P1, 2 P2, 3 P3. All 5 fixed.
- **Round 29 fixes (all merged one at a time, main CI green):**
  - #465 R29QA-01, R29SEC-01 asc29-qa1 (2421b9a).
  - #466 R29API-01 asc29-api1 (61a384c).
  - #467 R29UX-01 asc29-ux1 (03d740e).
  - #468 R29UX-02 asc29-ux2 (34196ce).
- **Release:** none cut this round; Tyler tags releases only when he asks.
- **State:** no lanes running.
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo), DX-01 and ZIP-BUDGET.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).

## Round 28 done, no release cut (2026-12-25 00:12 MST)

- **Audit:** main 680dfaa, 4 read-only lanes (asc28-audit-sec, asc28-audit-api, asc28-audit-ux, asc28-audit-qa). 7 findings: 0 P1, 2 P2, 5 P3. All 7 fixed.
- **Round 28 fixes (all merged one at a time, main CI green):**
  - #461 R28QA-01, R28SEC-01 asc28-qa1 (011f4af).
  - #459 R28UX-01, R28UX-02 asc28-ux1 (9a9aa65).
  - #460 R28API-01 asc28-api1 (e4167c1).
  - #458 R28UX-03 asc28-ux2 (0a2a803).
  - #462 R28QA-02 asc28-qa2 (a5e8ff5).
- **Release:** none cut. v0.37.0 is still the latest; Tyler tags releases only when he asks.
- **State:** no lanes running.
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo), DX-01 and ZIP-BUDGET.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).

## Round 27 done, no release cut (2026-12-24 22:09 MST)

- **Audit:** main 6bb4ac5, 4 read-only lanes (asc27-audit-sec, asc27-audit-api, asc27-audit-ux, asc27-audit-qa). 5 findings: 0 P1, 1 P2, 4 P3. All 5 fixed.
- **Round 27 fixes (all merged one at a time, main CI green):**
  - #454 R27SEC-01 asc27-sec1 (161790b).
  - #451 R27API-01 asc27-api1 (8b3b934).
  - #452 R27UX-01 asc27-ux1 (ba46741).
  - #455 R27UX-02 asc27-ux2 (aed643c).
  - #453 R27QA-01 asc27-qa1 (f53cb16).
- **Release:** none cut. v0.37.0 is still the latest; Tyler tags releases only when he asks.
- **State:** no lanes running.
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo), DX-01 and ZIP-BUDGET.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).

## Round 26 done, no release cut (2026-12-24 20:16 MST)

- **Audit:** main ba90585, 4 read-only lanes (asc26-audit-sec, asc26-audit-api, asc26-audit-ux, asc26-audit-qa). 4 findings: 0 P1, 1 P2, 3 P3. All 4 fixed.
- **Round 26 fixes (all merged one at a time, main CI green):**
  - #446 R26UX-01 asc26-ux1 (10bea75).
  - #448 R26API-01 asc26-api1 (c2fe708).
  - #447 R26UX-02, R26UX-03 asc26-ux2 (adde239).
- **Release:** none cut. v0.37.0 is still the latest; Tyler tags releases only when he asks.
- **State:** no lanes running.
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo), DX-01 and ZIP-BUDGET.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).

## Round 25 done, no release cut (2026-12-24 18:52 MST)

- **Audit:** main 6b71a01, 4 read-only lanes (asc25-audit-sec, asc25-audit-api, asc25-audit-ux, asc25-audit-qa). 7 findings: 0 P1, 4 P2, 3 P3. All 7 fixed.
- **Round 25 fixes (all merged one at a time, main CI green):**
  - #438 R25UX-01 asc25-ux1 (78b4569).
  - #439 R25QA-01, R25SEC-02 asc25-qa1 (937fd0f).
  - #440 R25QA-02 asc25-qa2 (59f4ca8).
  - #441 R25API-01 asc25-api1 (69dd715).
  - #442 R25SEC-03 asc25-sec2 (2d92cd7).
  - #443 R25SEC-01 asc25-sec1 (a56edbd).
- **Landing note:** main CI flaked once after #439 (WP 5.6 wp_resolve_url DB fingerprint, concurrent wp-cron); the rerun passed.
- **Release:** none cut. v0.36.0 is still the latest; Tyler tags releases only when he asks.
- **State:** no lanes running.
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo), DX-01 and ZIP-BUDGET (release ZIP at 98.7 percent of the budget as of v0.36.0).
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).

## Round 24 done, v0.36.0 released (2026-12-24 16:42 MST)

- **Round 24 fixes (all merged one at a time, main CI green, no blocks):**
  - #430 R24QA-01 asc24-cli (471b09e).
  - #431 R24SEC-01 asc24-users (228e823).
  - #432 R24UX-02, R24UX-03, R24UX-06 asc24-admin (c750aab).
  - #433 R24SEC-02, R24API-01, R24QA-03, R24API-02, R24API-03 asc24-rollback (ff11328).
  - #434 R24QA-02, R24UX-01, R24UX-05, R24UX-04 asc24-apppw (b33f773).
- **v0.36.0:** release #435 merged as 970ce4e, main CI green; tag v0.36.0; release-zip run 51687891060 succeeded. ZIP 647,046 B (v0.35.0 was 641,662 B; budget 655,360 B), wporg ZIP 596,371 B; `shasum -a 256 -c` OK; version 0.36.0 inside; `site-guard.php` present; `gh attestation verify` OK (SLSA provenance v1) for both.
- **Top risk:** the release ZIP is at 98.7 percent of the 640 KiB budget, about 8.3 KB left. The next release will likely break the budget. Proposed ZIP-BUDGET (round 24, not starred): trim shipped files (docs, examples, dev assets) or raise the budget with Tyler's OK.
- **State:** no lanes running, no round 25 started.
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo), DX-01 and ZIP-BUDGET.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).

## Rounds 22-23 done, v0.34.0 and v0.35.0 released, round 24 started (2026-12-24 09:10 MST)

- **v0.34.0:** round 22 merged (#418 asc22-ui 07f90f3, #419 asc22-export 3779409, #420 asc22-oauth ae9167a, #421 asc22-qa 5b9b166, #422 asc22-content 96f34f7). Release #423 merged as 5dabae8, main CI green; tag v0.34.0; release-zip run 51599172331 succeeded. ZIP 637,097 B (v0.33.0 was 632,713 B; budget 655,360 B), wporg ZIP 586,620 B; `shasum -a 256 -c` OK; version 0.34.0 inside; `site-guard.php` present; `gh attestation verify` OK (SLSA provenance v1) for both.
- **Round 23 (R23-AUDIT, done):** 4 read-only lanes (asc23-audit-sec/api/ux/qa) audited v0.34.0 (5dabae8): 10 findings, all starred round 23 items, now merged:
  - #424 R23UX-01, R23UX-02, R23UX-03 asc23-cache (92502f2).
  - #426 R23API-01, R23API-02, R23API-03 asc23-api (ff4adb4).
  - #425 R23SEC-01 asc23-apppw (7b5024b).
  - #427 R23SEC-02, R23QA-01, R23QA-02 asc23-readgate (f0fc1ad).
- **Landing notes:** #425 was first skipped because the review gate read a stale head right after prep pushed a merge commit (retried, merged). #427 first failed CI because docs/FEATURES.md and two admin snapshots were not regenerated for its new tool descriptions; a sonnet fix lane (asc23-readfix) regenerated them.
- **v0.35.0:** release #428 merged as afb9486, main CI green; tag v0.35.0; release-zip run 51620261645 succeeded. ZIP 641,662 B, wporg ZIP 591,254 B; `shasum -a 256 -c` OK; version 0.35.0 inside; site guard present; SLSA v1 attestations OK for both.
- **Risk:** the release ZIP is 641,662 B of the 655,360 B budget (98 percent). Watch the size in the next releases.
- **Round 24 audit (R24-AUDIT, done):** 4 read-only lanes (asc24-audit-sec/api/ux/qa) audited v0.35.0 (afb9486) and produced 14 findings, all added as starred round 24 items with status running: 0 P1, 3 P2, 11 P3.
- **Fix lanes (5, running, opus):**
  - asc24-rollback: R24SEC-02 (= R24API-01 = R24QA-03), R24API-02, R24API-03.
  - asc24-users: R24SEC-01 (P2, wizard role without promote_users).
  - asc24-apppw: R24UX-01 (P2), R24QA-02, R24UX-05, R24UX-04.
  - asc24-admin: R24UX-02, R24UX-03, R24UX-06.
  - asc24-cli: R24QA-01 (P2).
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo) and DX-01.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).
- **Plan:** land PRs one at a time via the review gate + CI. v0.36.0 after round 24 lands (R24-REL, planned).

## Round 21 done, v0.33.0 released, round 22 started (2026-12-24 05:31 MST)

- **Release:** #416 merged as 713a443, main CI green; tag v0.33.0 on 713a443; release-zip run 51583674328 succeeded. ai-site-connector-v0.33.0.zip is 632,713 B (v0.32.0 was 627,483 B; budget 655,360 B) and the wporg ZIP is 582,081 B; `shasum -a 256 -c` OK for both; version 0.33.0 inside both; `site-guard.php` present; `gh attestation verify` OK (SLSA provenance v1).
- **Round 21 (no "started" status PR, items added now):** audit R21-AUDIT of v0.32.0 (e9ea557) by 4 read-only lanes (asc21-audit-sec/api/ux/qa) gave 14 findings, all starred round 21 items, now merged:
  - #410 R21UX-01 (= R21QA-01, one defect fixed once), R21UX-02, R21UX-04, R21UX-05, R21UX-06 asc21-admin (aaa5d7d).
  - #411 R21QA-02, R21QA-03 asc21-qa (86c62b3).
  - #412 R21SEC-01 asc21-oauth (db69780).
  - #413 R21SEC-02, R21UX-03 asc21-diag (f978cc7).
  - #414 R21API-01, R21API-02, R21SEC-03 asc21-api (8808f31).
  - #415 R21-LOCALCI (afab825): `bin/ci-local.sh` runs the integration suite, admin snapshots and Plugin Check locally on Docker MySQL.
- **Landing notes:** main CI flaked twice and passed on rerun (after #411: the `wp_resolve_url` DB fingerprint changed by a concurrent wp-cron on WP 5.6; after #413: the MariaDB service container failed to start). #414 first failed PHPCS, Plugin Check (new `suppress_filters`) and the admin snapshots; a CLI fix lane (asc21-apifix) fixed them in the PR. The internal disk ran low; the coordinator moved the review gate's work folders and lane state to the external SSD and pruned Docker build cache and unused images with Tyler's OK.
- **Round 22 audit (R22-AUDIT, done):** 4 read-only lanes (asc22-audit-sec/api/ux/qa) audited v0.33.0 (713a443) and produced 15 findings, all added as starred round 22 items with status running: 1 P1 (R22QA-01 = R22SEC-01), 3 P2, 11 P3. Some duplicates are grouped in one lane.
- **Fix lanes (5, running) and items** (opus with Codex review, qa on sonnet):
  - asc22-oauth: R22QA-01 (P1, = R22SEC-01), R22SEC-02 (= R22QA-02), R22SEC-03.
  - asc22-export: R22SEC-06, R22API-02, R22QA-03.
  - asc22-content: R22SEC-04, R22SEC-05.
  - asc22-ui: R22UX-01, R22UX-02, R22UX-03, R22API-01.
  - asc22-qa (sonnet): R22QA-04.
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo) and DX-01.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).
- **Plan:** land PRs one at a time via the review gate + CI. Tyler asked for v0.34.0 after round 22 lands (R22-REL, planned).

## v0.32.0 released (2026-12-22 08:09 MST)

- **Release:** #408 merged as e9ea557, main CI green (its first CI run failed Official Plugin Check because the 0.32.0 readme upgrade notice was over 300 characters; the coordinator shortened it); tag v0.32.0 on e9ea557; release-zip run 51089731501 succeeded on attempt 2 (attempt 1 failed in the Published release verification step and passed on rerun). ai-site-connector-v0.32.0.zip is 627,483 B (v0.31.0 was 618,149 B; budget 655,360 B) and the wporg ZIP is 576,493 B; `shasum -a 256 -c` OK for both; version 0.32.0 inside both; `site-guard.php` present; `gh attestation verify` OK (SLSA provenance v1). Not run locally: runtime smoke, admin snapshots, ZIP-upgrade smoke (CI covers them).
- **Round 20:** done, PR #407 merged as cbe6a1e, main CI green. Backlog entry R20-REL merged (PR 408, tag v0.32.0).
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo) and DX-01.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).
- **Next:** no round running. Round 21 has not been started or approved.

## Round 20 done (unreleased) (2026-12-22 05:49 MST)

- **Release:** none. v0.31.0 (afe1b5a) stays the current release; round 20 is merged on main and unreleased. No v0.32.0 release has been requested.
- **Round 20 PRs, merged one at a time, main CI green after each merge:**
  - #401 R20UX-02, R20QA-03, R20-01, R20QA-01, R20QA-02 asc20-creds (58055f3); the R20-01 note block leaked indentation before the passwords table and failed the Admin HTML snapshots, and the coordinator closed the PHP tag inline in the PR.
  - #403 R20SEC-01, R20SEC-02 asc20-scopes (ab436f1).
  - #404 R20API-01, R20API-02, R20SEC-03 asc20-events (ca4a249); Official Plugin Check flagged a new meta_key slow-query warning on the uninstall cleanup, and the coordinator suppressed it on that line with a reason.
  - #405 R20UX-01, R20UX-03, R20UX-04, R20UX-06 asc20-adminui (24096b7); the review gate proved a P1 with a failing test (OAuth Bearer AI clients were no longer stamped as connected), fixed in the PR. The UX-13 integration test also failed because earlier tests leave an App Password sign-in recorded, and the coordinator made the test reset that state.
  - #406 R20UX-05 asc20-nojs (750dac3); its integration test verified the confirmation nonce as the wrong user, and the coordinator fixed the test.
  - Also: status PR #402 (6f814db).
- **Items:** all 15 starred round 20 items are merged with PR and sha.
- **Lanes:** all asc20 lanes done (fix lanes and status).
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo) and DX-01.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).
- **Next:** no round running. Round 21 has not been started.

## Round 20 started (audit + 5 fix lanes) (2026-12-22 03:47 MST)

- **Release in force:** v0.31.0 is the current release (afe1b5a). Round 20 is running. No v0.32.0 release has been requested.
- **Audit (R20-AUDIT, done):** 4 read-only lanes (asc20-audit-sec, asc20-audit-api, asc20-audit-ux, asc20-audit-qa) audited v0.31.0 and produced 14 new findings, all added to the backlog as starred round 20 items; R20-01 (per-user Application Passwords unavailability still lists passwords, Rotate fails after confirm) is promoted from proposed to running. 15 items in total. No P1 findings; 3 are P2 (R20UX-01, R20UX-02, R20QA-01), the other 12 P3.
- **Fix lanes (5, opus) and items (15 starred):**
  - asc20-creds: R20UX-02, R20QA-03, R20-01, R20QA-01, R20QA-02.
  - asc20-scopes: R20SEC-01, R20SEC-02.
  - asc20-events: R20API-01, R20API-02, R20SEC-03.
  - asc20-adminui: R20UX-01, R20UX-03, R20UX-04, R20UX-06.
  - asc20-nojs: R20UX-05.
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo) and DX-01.
- **Review step:** every lane runs a Codex CLI second-opinion review before opening its PR.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).
- **Plan:** land PRs one at a time via the review gate + CI. Release only when requested.

## v0.31.0 released (2026-12-21 20:25 MST)

- **Release:** #399 merged as afe1b5a, main CI green; tag v0.31.0 on afe1b5a; release-zip run 50962640704 succeeded. ai-site-connector-v0.31.0.zip is 618,149 B (v0.30.0 was 612,984 B; budget 655,360 B) and the wporg ZIP is 567,636 B; `shasum -a 256 -c` OK for both; version 0.31.0 inside both; `site-guard.php` present; `gh attestation verify` OK (SLSA provenance v1). Not run locally: runtime smoke, admin snapshots, ZIP-upgrade smoke (CI covers them).
- **Round 19:** done, PR #398 merged as abb4857, main CI green. Backlog entry R19-REL merged (PR 399, tag v0.31.0).
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo), DX-01 and R20-01.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).
- **Next:** no round running. Round 20 has not been started or approved.

## Round 19 done (unreleased) (2026-12-21 19:47 MST)

- **Release:** none. v0.30.0 (9ef01f7) stays the current release; round 19 is merged on main and unreleased. No v0.31.0 release has been requested.
- **Round 19 PRs, merged one at a time, main CI green after each merge:**
  - #393 R19UX-01, R19UX-02 asc19-creds (f067dee).
  - #394 R19API-02, R19API-03, R19API-04 asc19-api (bcc0765).
  - #395 R19UX-03, R19UX-04 asc19-admin (1724bc4); the Admin HTML snapshot failed because the wizard confirm-help paragraph was split across lines, and the coordinator inlined the PHP tags in the PR.
  - #397 R19QA-01 asc19-qa (3b2ba3e).
  - #396 R19SEC-01, R19API-01 asc19-cli (3109d6e); runtime smoke expected the unquoted routes CSV header. All WP-CLI --format=csv output is now quoted and formula-neutralised, and the coordinator updated tests/runtime-smoke.sh in the PR. One later CI attempt failed on a Chromium install timeout and passed on rerun.
  - Also: status PR #392 (7e72eb1).
- **R18UX-05:** closed as done, not reproducible: Rotate never renders when Application Passwords are unavailable (list_for_user returns empty when app_passwords_available() is false); checked in PR #386 and PR #393.
- **Lanes:** all asc19 lanes done.
- **New backlog item (proposed):** R20-01, per-user wp_is_application_passwords_available_for_user=false still lists passwords; Rotate fails after confirm (ux, P3, effort S, value 2; evidence PR #393 body, R18UX-05 section).
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo), DX-01 and R20-01.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).
- **Next:** no round running. Round 20 has not been started or approved.

## Round 18 done, v0.30.0 released, round 19 started (2026-12-21 17:55 MST)

- **Release:** #391 merged as 9ef01f7, main CI green; tag v0.30.0 on 9ef01f7; release-zip run 50937948134 succeeded. ai-site-connector-v0.30.0.zip is 612,984 B (v0.29.0 was 605,822 B; budget 655,360 B) and the wporg ZIP is 562,724 B; `shasum -a 256 -c` OK for both; version 0.30.0 inside both; `site-guard.php` present; `gh attestation verify` OK (SLSA provenance v1).
- **Round 18 PRs, merged one at a time, main green after each merge:**
  - #384 R18SEC-03 asc18-media (816aa27).
  - #383 R18API-03, R18QA-03 asc18-openapi (d16cf25); integration test API-15 expected 200 for GET/DELETE /mcp, fixed in the PR to expect 405.
  - #385 R18API-02, R18QA-04 asc18-mcp (42c1f5f).
  - #388 R18-01, R18QA-01, R18QA-02 asc18-guard (69ec886).
  - #386 R18UX-03, R18UX-04 asc18-adminui (b31bb51); R18UX-05 skipped (see PR body), carried into round 19.
  - #389 R18SEC-01, R18API-01 asc18-export (d3e2fbe).
  - #387 R18UX-01, R18UX-02 asc18-killswitch (5bcd96e).
  - #390 R18SEC-02, R18UX-06 asc18-wizard (f385f89).
  - Also: status PR #382 (1966d0a) and Dependabot #381 (71d1051).
- **Lanes:** all asc18 lanes done.
- **Round 19 audit (R19-AUDIT, done):** 4 read-only lanes (asc19-audit-sec, asc19-audit-api, asc19-audit-ux, asc19-audit-qa) audited v0.30.0 (9ef01f7) and produced 10 new findings, all added to the backlog as starred round 19 items; R18UX-05 moves to round 19. 11 items in total: no P1, 2 P2 (R19UX-01, R19UX-02), 9 P3.
- **Fix lanes (5, running) and items:**
  - asc19-creds (opus, Codex review): R19UX-01, R19UX-02, R18UX-05.
  - asc19-cli (opus, Codex review): R19SEC-01, R19API-01.
  - asc19-api (opus, Codex review): R19API-02, R19API-03, R19API-04.
  - asc19-admin (opus, Codex review): R19UX-03, R19UX-04.
  - asc19-qa (sonnet): R19QA-01.
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo) and DX-01.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).
- **Plan:** land PRs one at a time via the review gate + CI. No v0.31.0 release has been requested.

## Round 18 started (audit + 8 fix lanes) (2026-12-21 15:07 MST)

- **Release in force:** v0.29.0 is the current release (658bc4c). Round 18 is running. No v0.30.0 release has been requested.
- **Audit (R18-AUDIT, done):** 4 read-only lanes (asc18-audit-sec, asc18-audit-api, asc18-audit-ux, asc18-audit-qa) audited v0.29.0 and produced 16 new findings, all added to the backlog as starred round 18 items; R18-01 (guard refusals show as 401 rest_not_logged_in) is promoted from proposed to running. 17 items in total. No P1 findings; 5 are P2 (R18SEC-01, R18SEC-02, R18API-01, R18UX-01, R18QA-01), the other 12 P3.
- **Fix lanes (8, opus) and items (17 starred):**
  - asc18-guard: R18-01, R18QA-01, R18QA-02.
  - asc18-export: R18SEC-01, R18API-01.
  - asc18-mcp: R18API-02, R18QA-04.
  - asc18-openapi: R18API-03, R18QA-03.
  - asc18-media: R18SEC-03.
  - asc18-wizard: R18SEC-02, R18UX-06.
  - asc18-killswitch: R18UX-01, R18UX-02.
  - asc18-adminui: R18UX-03, R18UX-04, R18UX-05.
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo) and DX-01.
- **Review step:** every lane runs a Codex CLI second-opinion review before opening its PR.
- **Dependabot:** PR #381 (softprops/action-gh-release 3.0.5 to 3.0.6, release workflow only) is being landed by the coordinator.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).
- **Plan:** land PRs one at a time via the review gate + CI. Release only when requested.

## Round 17 done, v0.29.0 released (2026-12-18 04:20 MST)

- **Release:** #379 merged as 658bc4c, main CI green (run 50283127910); tag v0.29.0 on 658bc4c; release-zip run 50284149950 succeeded. ai-site-connector-v0.29.0.zip is 605,822 B (v0.28.0 was 635,570 B; budget 655,360 B) and the wporg ZIP is 555,681 B; `shasum -a 256 -c` OK for both; version 0.29.0 inside both; `site-guard.php` present; `gh attestation verify` OK (SLSA provenance v1).
- **Round 17 PRs, merged one at a time, main green after each merge:**
  - #374 round 17 started (docs) (94a338b).
  - #371 R17UX-05 asc17-explorer (54b340c).
  - #373 R17API-02, R17API-03 asc17-mcp (fe8bbc8).
  - #372 R17-01 asc17-zip (490cf46); the integration test read docs/FEATURES.md, which the PR leaves out of the ZIP, fixed in the PR.
  - #375 R17API-01 asc17-api (680892a); main CI first failed on HTTP 403 downloads in the WP 7.2 job, green on rerun of run 50269866590.
  - #377 R17SEC-01, R17QA-02, R17QA-04 asc17-sec (a138620).
  - #376 R17UX-01, R17UX-02, R17UX-03, R17UX-04 asc17-creds (6e69a16).
  - #378 R17QA-01, R17QA-03 asc17-guardci (1db4114).
- **Lanes:** all asc17 lanes done.
- **Not tested:** rolling back to v0.28.0; the release notes describe the guard file behavior from reading the code only.
- **New backlog item (proposed):** R18-01, site guard refusals reach clients as 401 rest_not_logged_in where the connector is inactive (P3, effort S, value 3; evidence PR #378 body). On current core nothing resolves the REST user before rest_application_password_check_errors (priority 90), so the guard's own error codes are lost. The request is still refused; this is a diagnostics gap, not a security hole. Fix: have the guard resolve the user early itself, then drop tests/multisite/site-guard-shim.php.
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo), DX-01 and R18-01.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).
- **Next:** no round running. Round 18 has not been started or approved.

## Round 17 started (audit + 7 fix lanes) (2026-12-18 01:29 MST)

- **Release in force:** v0.28.0 is the current release (76d7bab). Round 17 is running.
- **Audit (R17-AUDIT, done):** 4 read-only lanes (asc17-audit-sec, asc17-audit-api, asc17-audit-ux, asc17-audit-qa) audited v0.28.0 and produced 13 new findings, all added to the backlog as starred round 17 items; R17-01 (release ZIP near the 640 KiB budget) is promoted from proposed to running. No P1 findings; 4 are P2 (R17SEC-01, R17UX-01, R17QA-01, R17QA-02), the other 10 P3.
- **Fix lanes (7, opus) and items (14 starred):**
  - asc17-sec: R17SEC-01, R17QA-02, R17QA-04.
  - asc17-guardci: R17QA-01, R17QA-03.
  - asc17-api: R17API-01.
  - asc17-mcp: R17API-02, R17API-03.
  - asc17-creds: R17UX-01, R17UX-02, R17UX-03, R17UX-04.
  - asc17-explorer: R17UX-05.
  - asc17-zip: R17-01.
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo) and DX-01.
- **Review step:** every lane runs a Codex CLI second-opinion review before opening its PR.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).
- **Plan:** land PRs one at a time via the review gate + CI, then release v0.29.0 (R17-REL, queued).

## Round 16 done, v0.28.0 released (2026-12-18 01:12 MST)

- **Release:** #369 merged as 76d7bab, main CI green; tag v0.28.0; release-zip run 50254352273 succeeded. ai-site-connector-v0.28.0.zip is 635,570 B and the wporg ZIP is 547,229 B; `shasum -a 256 -c` OK for both; version 0.28.0 inside both; `mu-plugin/site-guard.php` present; `gh attestation verify` OK (SLSA provenance v1).
- **Round 16 PRs, merged one at a time, main green after each merge:**
  - #360 round 16 started (docs) (3fdc156).
  - #362 R16UX-05, R16UX-07 asc16-admin (ca6fbf9).
  - #361 R16UX-01, R16UX-06 asc16-auditui (86980ed); blocked once by whitespace-only admin snapshots, refreshed.
  - #363 R16UX-02, R16UX-08 asc16-pack (44885b2).
  - #365 R16UX-09, R16QA-02 asc16-qa (8c686c0).
  - #366 R16API-03, R16QA-01 asc16-cli (d0fed23).
  - #364 R16UX-03, R16UX-04 asc16-creds (4711057); CI on WP 6.5 showed a second same-day rotation fails on WP 5.7-6.7, fixed in the PR by lane asc16-creds-fix.
  - #368 R16SEC-01 asc16-sec (14f9aa9).
  - #367 R16API-01, R16API-02, R16API-04 asc16-mcp (ab7436d); CI showed catalog/tools-list schema drift, fixed in the PR by lane asc16-mcp-fix.
- **Lanes:** all asc16 lanes done, plus asc16-creds-fix and asc16-mcp-fix. Round 17 audit lanes are starting.
- **New backlog item (proposed):** R17-01, release ZIP is within 3% of the 640 KiB budget (635,570 of 655,360 bytes). P3, effort S.
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo), DX-01 and R17-01.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).
- **Next:** round 17 audit of v0.28.0 is running.

## Round 16 started (audit + 8 fix lanes) (2026-12-17 22:32 MST)

- **Release in force:** v0.27.0 is the current release (082157a). Round 16 is running.
- **Audit (R16-AUDIT, done):** 4 read-only lanes (asc16-audit-sec, asc16-audit-api, asc16-audit-ux, asc16-audit-qa) audited v0.27.0 and produced 16 findings, all added to the backlog as starred round 16 items. No P1 findings; 4 are P2 (R16SEC-01, R16API-01, R16UX-01, R16QA-01), the rest P3.
- **Duplicate:** R16API-03 and R16QA-01 describe the same defect (R15API-02 fix incomplete: --restore=false, --discard-all=false still read as on). Both ids kept, same lane, fix once.
- **Fix lanes (8, opus) and items (16 starred):**
  - asc16-sec: R16SEC-01.
  - asc16-mcp: R16API-01, R16API-02, R16API-04.
  - asc16-cli: R16API-03, R16QA-01.
  - asc16-auditui: R16UX-01, R16UX-06.
  - asc16-pack: R16UX-02, R16UX-08.
  - asc16-creds: R16UX-03, R16UX-04.
  - asc16-admin: R16UX-05, R16UX-07.
  - asc16-qa: R16UX-09, R16QA-02.
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo) and DX-01.
- **Review step:** every lane runs a Codex CLI second-opinion review before opening its PR.
- **Housekeeping (2026-12-17):** 13 merged round 15 and release worktrees and their local branches removed after checking each head belonged to a merged PR or was an ancestor of origin/main (0 kept).
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).
- **Plan:** land PRs one at a time via the review gate + CI, then release v0.28.0 (R16-REL, queued).

## Round 15 done, v0.27.0 released (2026-12-17 14:57 MST)

- **Release:** #358 merged as 082157a, main CI green; tag v0.27.0; release-zip run 50165597040 succeeded. ai-site-connector-v0.27.0.zip is 626,436 B and the wporg ZIP is 539,079 B; `shasum -a 256 -c` OK for both; version 0.27.0 inside both; `mu-plugin/site-guard.php` present; `gh attestation verify` OK (SLSA provenance v1).
- **Round 15 PRs, merged one at a time, main green after each merge:**
  - #348 round 15 started (docs) (b2d55af).
  - #349 R15API-02 asc15-cli (c6b3396).
  - #350 R15UX-04 asc15-explorer (5c5d98e).
  - #351 R15UX-03, R15UX-06, R15UX-08 asc15-wizard (bee8cf4).
  - #352 R15UX-01, R15UX-07 asc15-creds (8cdf9ce).
  - #353 R15-01, R15-02 asc15-auditlog (9c73985).
  - #354 R15UX-02, R15UX-05 asc15-export (d0fbe93).
  - #355 R15API-01, R15API-03, R15API-04 asc15-mcp (0099b13).
  - #356 R15SEC-01 (P1) asc15-sec (07ba0fb).
  - #357 R15QA-01..04 asc15-ci (8e3278b).
- **Lanes:** all asc15 lanes done. No lanes running.
- **Still proposed:** R15-03 (review-gate pipeline bug, external tool essremodel/claude-subagents, not this repo).
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).
- **Next:** round 16 audit.

## Round 15 started (audit + 9 fix lanes) (2026-12-17 12:16 MST)

- **Release in force:** v0.26.0 is the current release. Round 15 is running.
- **Audit (R15-AUDIT, done):** 4 read-only lanes (asc15-audit-sec, asc15-audit-api, asc15-audit-ux, asc15-audit-qa) audited v0.26.0 and produced 17 findings, all added to the backlog as starred round 15 items. R15SEC-01 is a P1 security fix.
- **Fix lanes (9, opus) and items (19 starred):**
  - asc15-sec: R15SEC-01 (P1).
  - asc15-mcp: R15API-01, R15API-03, R15API-04.
  - asc15-cli: R15API-02.
  - asc15-creds: R15UX-01, R15UX-07.
  - asc15-export: R15UX-02, R15UX-05.
  - asc15-wizard: R15UX-03, R15UX-06, R15UX-08.
  - asc15-explorer: R15UX-04.
  - asc15-ci: R15QA-01, R15QA-02, R15QA-03, R15QA-04.
  - asc15-auditlog: R15-01, R15-02 (promoted from proposed).
- **Still proposed:** R15-03 (external tool essremodel/claude-subagents, not this repo).
- **Review step:** every lane runs a Codex CLI second-opinion review before opening its PR.
- **Housekeeping (2026-12-17 12:16 MST):** 31 merged round 12-14 and release worktrees and their local branches removed after checking each head belonged to a merged PR (0 kept).
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).
- **Plan:** land PRs one at a time via the review gate + CI, then release v0.27.0 (R15-REL, queued).

## Round 14 done, v0.26.0 released (2026-12-17 08:00 MST)

- **Release:** #346 merged as ea4008b, main CI green; tag v0.26.0; release-zip run 50081977455 succeeded. ai-site-connector-v0.26.0.zip is 621,724 B and the wporg ZIP is 534,380 B; `shasum -a 256 -c` OK for both; version 0.26.0 inside both; `mu-plugin/site-guard.php` present; `gh attestation verify` OK (SLSA provenance v1).
- **Round 14 PRs, main green after each merge:**
  - #337 round 13 done, round 14 started (docs) (a2e8d24).
  - #338 R14QA-03 asc14-coverage (b3b2133).
  - #339 R14API-04 asc14-cli (d4ef464).
  - #340 R14API-01, R14API-02, R14API-03, R14API-05, R14API-06 asc14-mcp (fd7cbbd).
  - #341 R14UX-01, R14UX-07, R14UX-08 asc14-explorer (17a6601).
  - #343 R14UX-02, R14UX-03 asc14-a11y (a336b89).
  - #342 R14QA-02, R14UX-04, R14UX-05, R14UX-06 asc14-i18n (db8d952). The review gate falsely blocked it once after reviewer round 2 passed; requeued and passed.
  - #344 R14SEC-01, R14SEC-02, R14SEC-03 asc14-sec (35baa26).
  - #345 R14QA-01 asc14-completion (bf22b30).
- **Lanes:** all 8 asc14 fix lanes done; no lanes running.
- **New proposed follow-ups (backlog, not starred):**
  - R15-01 (security, P3): audit webhook default forward list omits application_password_management_refused (from PR #344).
  - R15-02 (ux, P3): two audit rows can still store the admin locale: Backup_Manager::rollback_failed caller messages and the Updater $incompatible message (from the PR #342 review).
  - R15-03 (dx, P3): review gate blocks when the reviewer passes but a stale still_failing entry remains. External tool essremodel/claude-subagents, not a plugin change.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED.
- **Next:** round 15 audit, or the 3 proposed follow-ups.

## Round 14 started (audit + 8 fix lanes) (2026-12-17 05:58 MST)

- **Release in force:** v0.25.0 is the current release. Round 14 is running.
- **Audit (R14-AUDIT, done):** 4 read-only lanes (asc14-audit-sec, asc14-audit-api, asc14-audit-ux, asc14-audit-qa) audited v0.25.0 and produced 20 findings, all added to the backlog as starred round 14 items.
- **Fix lanes (8, opus) and items (20 starred):**
  - asc14-sec: R14SEC-01, R14SEC-02, R14SEC-03.
  - asc14-mcp: R14API-01, R14API-02, R14API-03, R14API-05, R14API-06.
  - asc14-cli: R14API-04.
  - asc14-explorer: R14UX-01, R14UX-07, R14UX-08.
  - asc14-a11y: R14UX-02, R14UX-03.
  - asc14-i18n: R14QA-02, R14UX-04, R14UX-05, R14UX-06 (R14UX-04 is the same defect as R14QA-02; both ids kept).
  - asc14-completion: R14QA-01.
  - asc14-coverage: R14QA-03.
- **Review step:** every lane runs a Codex CLI second-opinion review before opening its PR.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).
- **Plan:** land PRs one at a time via the review gate + CI, then release v0.26.0 (R14-REL, queued).

## Round 13 done, v0.25.0 released (2026-12-17 05:58 MST)

- **Release:** #336 merged as 548ba3a, main CI green; tag v0.25.0; release-zip run 50056300466 succeeded. ai-site-connector-v0.25.0.zip is 613,822 B and the wporg ZIP is 527,356 B; `shasum -a 256 -c` OK for both; version 0.25.0 inside both; `mu-plugin/site-guard.php` present; `gh attestation verify` OK (SLSA provenance v1).
- **Round 13 PRs, main green after each merge:**
  - #327 round 12 done, round 13 started (docs) (4ec84aa).
  - #328 R5UX-25: bulk enable/disable and reset on the Permissions tab (0205bb6).
  - #332 R13-FLAKE: deterministic health-audit throttle checks (57659f0).
  - #333 R5API-29: completion/complete for prompt args and wp://post/{id} (8b71691).
  - #335 R5UX-27: digest audit rows in English, plural flash (e53c131).
  - #329 R5UX-30, R5UX-29: axe in the dev-site audit, rollback-first release notes (bff78ab). A fix lane resolved a ci.yml merge conflict.
  - #331 R5UX-20, R5UX-22, R5UX-26: reopen Get Started, new-tab cue, no-JS admin confirm (75d5f5d). A fix lane repaired compat and runtime-smoke failures.
  - #330 R5API-26, R5API-30: MCP descriptions match behaviour, tools/list budget tests (50770d4). A fix lane regenerated admin snapshots.
  - #334 R5UX-24: query arguments in the API Explorer (3591ee4). A fix lane repaired compat and the ZIP upgrade smoke.
  - #336 chore(release): 0.25.0 (548ba3a).
- **Audit:** R14-AUDIT done (4 read-only lanes on v0.25.0), 20 findings; see the round 14 block above.
- **Decisions:** Q3, Q4, Q6, Q9 stay DECIDED (see the round 10 block below). Do not re-ask.
- **Next:** round 14 (see the block above), then R14-REL (v0.26.0).

## Round 13 started (2026-12-17 02:20 MST)

- **Release in force:** v0.24.0 is the current release. Round 13 is running.
- **Lanes (8) and items (12 starred; opus except digest on sonnet):**
  - asc13-mcpdesc (opus): R5API-26, R5API-30.
  - asc13-completion (opus): R5API-29.
  - asc13-adminux (opus): R5UX-20, R5UX-22, R5UX-26.
  - asc13-explorer (opus): R5UX-24.
  - asc13-permissions (opus): R5UX-25.
  - asc13-digest (sonnet): R5UX-27.
  - asc13-devtools (opus): R5UX-30, R5UX-29.
  - asc13-healthflake (opus): R13-FLAKE, the flaky health-audit throttle integration check (new item, QA, P2, effort S).
- **Review step:** every lane runs a Codex CLI second-opinion review before opening its PR.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).
- **Plan:** land PRs one at a time via the review gate + CI, then release v0.25.0 (R13-REL). Round 14 then starts with read-only audit lanes (R14-AUDIT: security, API/MCP, admin UX/a11y, QA/compat) to refill the backlog.

## Round 12 done, v0.24.0 released (2026-12-17 02:20 MST)

- **Release:** #326 merged as 39c510a; tag v0.24.0; release-zip run 50016667824 succeeded. ai-site-connector-v0.24.0.zip is 605,002 B and the wporg ZIP is 518,448 B; `shasum -a 256 -c` OK for both; version 0.24.0 inside both; `mu-plugin/site-guard.php` present; `gh attestation verify` OK for both (SLSA provenance v1).
- **Round 12 PRs, main green after each merge:**
  - #318 round 12 started (docs) (415b587).
  - #319 R5UX-13, R5UX-21: Overview heading order, axe best-practice rules, Plugins screen link (a7ff5f3).
  - #320 R5SEC-25: SECURITY_MODEL covers multisite reach, Abilities exposure, rate-limit coverage (cff3dbe).
  - #321 R5API-24: OpenAPI cache rebuilds when routes change (68e279a). A fix lane made the cache key follow the actually registered routes after the new integration check caught a stale spec.
  - #322 R5UX-16, R5UX-17: site-timezone dates on Connection and Credentials (f4c12bc). A fix lane repaired admin snapshot indentation.
  - #323 R5API-25 (5c05349).
  - #324 R5UX-19, R5UX-23: Audit tab first, per-row details (3f3c69d).
  - #325 R5API-17, R5API-15: one paging contract and core-proxy schema bounds (663b621). A fix lane regenerated docs/FEATURES.md and the connection snapshot.
  - #326 chore(release): 0.24.0 (39c510a).
- **CI note:** main CI attempt 1 on the release commit failed only in "WP 6.8 / PHP 8.0 compat" on the health-audit throttle check (R5API-22, expected 1 got 2); the rerun passed. Tracked as R13-FLAKE (run 50015415607).
- **Decisions:** Q3, Q4, Q6, Q9 stay DECIDED (see the round 10 block below). Do not re-ask.
- **Next:** round 13 (see the block above). After it, only DX-01 stays proposed (primary checkout, not worker-doable); round 14 starts with read-only audit lanes to refill the backlog (R14-AUDIT).

## Round 12 started (2026-12-16 23:56 MST)

- **Release in force:** v0.23.0 is the current release. Round 12 is running.
- **Lanes (7) and items (11 starred; Tyler picked these 10 candidates on 2026-12-16, R5UX-16 and R5UX-17 counted as one):**
  - asc12-a11y (opus): R5UX-13, R5UX-21.
  - asc12-audit (opus): R5UX-19, R5UX-23.
  - asc12-dates (opus): R5UX-16, R5UX-17.
  - asc12-paging (opus): R5API-17, R5API-15.
  - asc12-tools (opus): R5API-25.
  - asc12-openapi (opus): R5API-24.
  - asc12-secdocs (sonnet): R5SEC-25.
- **Review step:** every lane runs a Codex CLI second-opinion review before opening its PR.
- **Open questions:** none. Q3, Q4, Q6 and Q9 stay DECIDED (see the round 10 block below).
- **Plan:** land PRs one at a time via the review gate + CI, then release v0.24.0 (R12-REL).

## Round 11 done, v0.23.0 released (2026-12-16 22:02 MST)

- **Release:** #316 merged as 13a7b5a; tag v0.23.0; release-zip run 49980034548 succeeded first try. ai-site-connector-v0.23.0.zip is 591,378 B and the wporg ZIP is 507,206 B; `shasum -a 256 -c` OK for both; version 0.23.0 inside both; `mu-plugin/site-guard.php` present; `gh attestation verify` OK for both (SLSA provenance v1).
- **Round 11 PRs, main green after each merge:**
  - #307 round 11 started (docs) (f748b40).
  - #308 R5SEC-13: webhook secret minimum length and Generate secret button (0729da0).
  - #309 R5API-22: authenticated /health no longer writes an audit row per poll (c946c58).
  - #310 R5UX-08, R5UX-12: updater flash keeps the skin error; digest recipients report invalid addresses (50ea671). A fix lane updated admin snapshots after an indentation change.
  - #311 R5SEC-24: cleared the 7 UnescapedDBParameter Plugin Check baseline entries (8aac955).
  - #312 R5API-18, R5API-20: list truncation totals; multi-type post_count (c7542e6). A fix lane repaired an integration test reading the wrong result level.
  - #313 R5API-23, R5API-28, R5API-21: resource read audit, JSON-RPC id validation, tool error dedupe (bf4e8f2).
  - #314 R5API-27: ACF and Woo text cut on UTF-8 boundaries (404ebb4).
  - #315 ci: release ZIP size budget raised from 576 to 640 KiB after round 11 code pushed the ZIP past the old limit; nothing removable was in the ZIP (53d12ca).
  - #316 chore(release): 0.23.0 (13a7b5a).
- **Decisions:** Q3, Q4, Q6, Q9 stay DECIDED (see the round 10 block below). Do not re-ask.
- **Next (top remaining proposed items, all on the roadmap):** R5UX-13 (Overview heading order + axe best-practice rules), R5UX-21 (Plugins screen link to admin page), R5API-17 (paging vocabulary), R5UX-19 (Audit tab layout), R5UX-23 (audit row detail view), R5API-15 (core-proxy schema bounds).

## Round 11 started (2026-12-16 20:05 MST)

- **Release in force:** v0.22.0 is the current release. Round 11 is running.
- **Lanes (7) and items (11 starred):**
  - asc11-mcpread (opus): R5API-18, R5API-20.
  - asc11-jsonrpc (opus): R5API-23, R5API-28, R5API-21.
  - asc11-integrations (opus): R5API-27.
  - asc11-health (opus): R5API-22.
  - asc11-websecret (opus): R5SEC-13.
  - asc11-plugincheck (opus): R5SEC-24.
  - asc11-adminflash (opus): R5UX-08, R5UX-12.
- **Review step:** every lane runs a Codex CLI second-opinion review before opening its PR.
- **Open questions:** none. Q3, Q4, Q6 and Q9 are DECIDED (see the round 10 block below).
- **Plan:** land PRs one at a time via the review gate + CI, then release v0.23.0 (R11-REL).

## Round 10 done, v0.22.0 released (2026-12-16 20:05 MST)

- **Release:** #306 merged as 59f2a36; tag v0.22.0; release-zip run 49964136221 succeeded (verification job rerun once after a GitHub API rate limit). ai-site-connector-v0.22.0.zip is 584,620 B and the wporg ZIP is 501,434 B; `shasum -a 256 -c` OK for both; version 0.22.0 inside both; `mu-plugin/site-guard.php` present; `gh attestation verify` OK for both (SLSA provenance v1).
- **Round 10 PRs (#298-#306), main green after each merge:**
  - #298 round 10 started (docs) (5910f05).
  - #299 R5SEC-19: tools.listChanged fingerprint covers credential scope, expiry and IP edits (28d2755).
  - #300 R5SEC-08: block outline route post-type allowlist and core scope parity (eaabc67). One fix lane repaired an integration fixture that assumed the test user could edit a customize_changeset.
  - #301 R5SEC-21, R5SEC-22: network sites list hides deleted/spam/archived sites from plain members; multisite tests that a cross-site credential obeys the target site's switches (bfcf149).
  - #302 R5SEC-11, R5SEC-12: webhook URL port policy; v2-only webhook signature (7a225e6).
  - #303 R5API-19: WooCommerce product totals count only readable rows (6a0b2a9).
  - #304 R5UX-07, R5UX-14, R5UX-15: prune failure message, API Explorer announcements/disable/timeout, Docs tab entries (566687d).
  - #305 R5API-11: WP-CLI parity for round-3 tools and MCP read tools (4bf058a).
  - #306 chore(release): 0.22.0.
- **Infra note:** lane worktrees and test temp dirs now live on an APFS image on the external SSD (/Volumes/asc-work) because the internal disk is nearly full.
- **Decisions (Tyler, 2026-12-16), DECIDED, do not re-ask:**
  - Q3 Distribution: stay GitHub-distributed for now; DIST (WordPress.org) items stay unstarred until he decides.
  - Q4 /refresh-client-context: none for this public repo; client trails belong in private client repos.
  - Q6 Worker-account emails on the closed PR #178 branch commits: leave as is (main is clean; purging PR refs needs GitHub support).
  - Q9 OPS-01/OPS-02: use GitHub artifact attestations (shipped since v0.20.0); Tyler claims the WordPress.org slug himself when ready to submit.
- **Next:** round 11 (see the block above). All remaining proposed items are on the roadmap.

## Round 10 started (2026-12-16 18:25 MST)

- **Release in force:** v0.21.0 is the current release. Round 10 is running.
- **Lanes (7) and items (11 starred):**
  - asc10-blocks (opus): R5SEC-08.
  - asc10-network (opus): R5SEC-21, R5SEC-22.
  - asc10-listchanged (opus): R5SEC-19.
  - asc10-webhook (opus): R5SEC-11, R5SEC-12.
  - asc10-woo (opus): R5API-19.
  - asc10-cli (opus): R5API-11.
  - asc10-admin (opus): R5UX-07, R5UX-14, R5UX-15.
- **Accounts:** spread by the cli-subagents picker across tyler2, apbpa, xinfantry and essremodel.
- **Review step:** every lane runs a Codex CLI second-opinion review before opening its PR.
- **Plan:** land PRs one at a time via the review gate + CI, then release v0.22.0 (R10-REL).

## Round 9 done, v0.21.0 released (2026-12-16 05:15 MST)

- **Release:** #296 merged as 1300e66; tag v0.21.0; release-zip run 49793722328 succeeded first try. ai-site-connector-v0.21.0.zip is 581,148 B and the wporg ZIP is 489,398 B; `shasum -a 256 -c` OK for both; version 0.21.0 inside both; `mu-plugin/site-guard.php` present; `gh attestation verify` OK for both (SLSA provenance v1).
- **Round 9 PRs (#288-#296), main green after each merge:**
  - #288 R5SEC-20: wipe uninstall removes rate-limit counters, fingerprints, purge cooldown and health token (7472c1c).
  - #289 R5SEC-09: batch plan_token expiry, bound to App Password uuid and blog (8648821).
  - #290 R5SEC-17: idempotent replay re-checks access before returning a stored result (c0a89bf).
  - #291 R5SEC-14: webhook queue overflow no longer evicts alerts (7a8275d).
  - #292 R5API-09, R5API-16, R5SEC-10: JSON-RPC batch requests, fuller MCP schema validation, denied-call target ids and webhook title leak (e6327e7).
  - #293 R5UX-28: timeout-minutes on every CI job (bc86f3a).
  - #294 R5SEC-18: atomic rate-limit counter (f9a2fbb).
  - #295 R5SEC-15, R5SEC-16: wp_list_comments search, types and readability (5300ad7).
  - #296 chore(release): 0.21.0.
  - #287 (round 9 started status PR) was closed unmerged: its review gate timed out under load. Its commit is carried into this PR.
- **Incidents:** #294 CI failed 5 integration tests because the new asc_rl_* rate-limit option rows changed the DB fingerprint; the fix lane made the fingerprint skip asc_rl_% rows. #288 and #287 hit reviewer-launch timeouts at load average about 200; #288 was requeued and landed.
- **Next (proposed, not starred; Tyler picks round 10):** R5API-11 WP-CLI parity for round-3 tools, R5SEC-22 multisite cross-site credential tests, R7-11 upgrade smoke (v0.20.0 -> v0.21.0 is the useful form), then the P3 items by value: R5SEC-08 block outline post-type allowlist, R5SEC-11 webhook URL port policy, R5SEC-12 stop sending the v1 webhook signature, R5UX-07 prune failure message, R5UX-08 updater flash. All remaining proposed items are on the roadmap.

## Round 9 started (2026-12-16 00:32 MST)

- **Release in force:** v0.20.0 is the current release. Round 9 is running.
- **Lanes (8) and items (11 starred):**
  - asc9-idem (opus): R5SEC-17.
  - asc9-mcp (opus): R5API-09, R5API-16, R5SEC-10.
  - asc9-webhookq (opus): R5SEC-14.
  - asc9-comments (opus): R5SEC-15, R5SEC-16.
  - asc9-batch (opus): R5SEC-09.
  - asc9-cleanup (opus): R5SEC-20.
  - asc9-ratelimit (opus): R5SEC-18.
  - asc9-ci (sonnet): R5UX-28.
- **Accounts:** spread by the cli-subagents picker across tyler2, apbpa, xinfantry and essremodel.
- **Review step:** every lane runs a Codex CLI second-opinion review before opening its PR.
- **Plan:** land PRs one at a time via the review gate + CI, then release v0.21.0 (R9-REL).

## Round 8 done, v0.20.0 released (2026-12-15 23:14 MST)

- **Release:** #285 merged as eb2f949; tag v0.20.0; release-zip run 49730120424 succeeded (verification job rerun once after a GitHub API 403 rate limit). ai-site-connector-v0.20.0.zip is 569,144 B and the wporg ZIP is 478,245 B; `shasum -a 256 -c` OK for both; version 0.20.0 inside both; `mu-plugin/site-guard.php` present; `gh attestation verify` OK for both (SLSA provenance v1).
- **Round 8 PRs (#277-#285):**
  - #277 round 8 started (docs).
  - #278 R5SEC-07: Abilities API no longer publishes destructive tools to the WP MCP adapter by default (79df537).
  - #279 R5UX-09: webhook card shows delivery health (c5bc4e1).
  - #280 R5SEC-23: tests that MCP preset and core proxies refuse non-public post types (fb13025).
  - #281 R5API-10: idempotency_key for inline base64 uploads (65ac0dd).
  - #282 R5UX-06, R5UX-18: reproducible a11y CI job; release provenance attestation (1702511).
  - #283 R5UX-11: wizard and Generate forms keep input after a validation error (c778f2a).
  - #284 R5API-07, R5API-13, R5API-14: revision paging, compact MCP results, wp_get_post fields option (f86d6db).
  - #285 chore(release): 0.20.0.
- **CI incidents:** #278 WP 6.5 runtime job broke when a WordPress background auto-update ran mid-job; fixed in the PR (auto-updates disabled on the test site plus a core-changed guard). #279 admin snapshot whitespace from indented if/endif; fixed. Main after #281 failed once on the axe login 30 s timeout flake; rerun green. Main was green after each merge.
- **Next (proposed, not starred; Tyler picks round 9):** R7-11 upgrade smoke v0.17.0 -> v0.18.0 (now due: a v0.19.0 -> v0.20.0 smoke is the useful form), R5API-09 JSON-RPC batch requests, R5API-11 WP-CLI parity for round-3 tools, R5SEC-22 multisite cross-site credential tests. The remaining round-5 backlog items (R5SEC-08..R5SEC-25, R5UX-07..R5UX-27, R5API-15..R5API-30) are now all listed on the roadmap as proposed.

## Round 8 started (2026-12-15 18:00 MST)

- **Release in force:** v0.19.0 is the current release. Round 8 is running.
- **Lanes (7) and items (10 starred):**
  - asc8-abilities (account tyler2): R5SEC-07.
  - asc8-webhookui (essremodel): R5UX-09.
  - asc8-mcpread (essremodel): R5API-07, R5API-13, R5API-14.
  - asc8-upload (essremodel): R5API-10.
  - asc8-sectests (essremodel): R5SEC-23.
  - asc8-ci (apbpa): R5UX-06, R5UX-18.
  - asc8-forms (xinfantry): R5UX-11.
- **Review step:** every lane runs a Codex CLI second-opinion review before opening its PR.
- **Plan:** land PRs one at a time via the review gate + CI, then release v0.20.0 (R8-REL, approved).
- **Proposed, not started (not starred):** R7-11, R5API-09, R5API-11, R5SEC-22.

## Round 7 complete / v0.19.0 released (2026-12-15 17:12 MST)

- **Release:** #275 merged as 44e1946; tag v0.19.0; release-zip run 49676193876 succeeded. ai-site-connector-v0.19.0.zip is 560,516 B and the wporg ZIP is 470,062 B; both .sha256 checksums OK; version 0.19.0 inside both; `mu-plugin/site-guard.php` present in both.
- **Round 7 PRs (#268-#275):**
  - #268 round 7 roadmap and handoff (docs).
  - #269 R5SEC-03: rate limits now cover AI credentials on core /wp/v2 and /batch/v1 routes.
  - #270 R5API-06, R5API-12: wp_list_comments query fixes; WP-CLI JSON errors.
  - #271 R5SEC-05, R5API-08: site allowlist for credentials; network sites cache priming.
  - #272 R5UX-02, R5UX-10: full audit CSV export; request correlation ID.
  - #273 HOTFIX-APT: remove the Microsoft apt source before apt-get update in CI.
  - #274 R5UX-04, R5UX-05: axe gate covers every tab and post-action states.
  - #275 chore(release): 0.19.0.
  - R5SEC-06 needed no change: #251 already covered it.
- **CI incidents:** Microsoft apt 403 broke apt-get update; fixed permanently by #273. Docker Hub pull denied on main after #271; a rerun went green. #271 include manifest fix moved `site-guard.php` to `mu-plugin/`. #272 Plugin Check UnescapedDBParameter was fixed in code, without a baseline entry.
- **Next:** round 8 candidates (all starred, status proposed, Tyler picks): R7-11 (upgrade smoke), R5SEC-07, R5UX-09, R5API-07, R5API-10, R5API-13, R5API-14, R5SEC-23, R5UX-06, R5UX-18, R5UX-11.

## Round 7 (started 2026-12-11 11:54 MST)

- **Picked:** R5SEC-03 (asc7-ratelimit); R5SEC-05 + R5API-08 (asc7-network); R5SEC-06 (asc7-preset, may already be covered by #251); R5UX-02 + R5UX-10 (asc7-audit); R5UX-04 + R5UX-05 (asc7-a11y); R5API-06 + R5API-12 (asc7-api).
- **Landing:** `~/.cache/cli-subagents/briefs/asc4/land.sh` + `retrier.sh`; PRs queued by `asc7/autoqueue.sh` as lanes finish.
- **Disk:** about 8.8 GB free at start (safe cleanup freed nothing; other sessions hold the rest).
- **Not run:** /refresh-client-context (public repo, Q4).

## v0.18.0 released (2026-12-10 19:26 MST)

- **Release:** #266 merged as 0ea9894; tag v0.18.0 pushed; release-zip run 48697838052 succeeded. Assets: ai-site-connector-v0.18.0.zip (549,540 B, down from 594,749 in v0.17.0) and the wporg ZIP (458,359 B); both .sha256 verified locally; header and constant read 0.18.0.
- **Round 6 merged:** #261 one tool access model (R5API-01..04), #262 proxy/preset scope (R5SEC-01), #263 error aliases (R5API-05), #264 audit meta + rate limits (R5SEC-02/04), #265 diagnostics filter + connection login (R5UX-01/03).
- **Round 5 merged:** #255 CI dep lock + weekly canary, #256 ZIP trim, #257 dev site 7.2, #258 baseline debt. Round 4: #250, #251.
- **CI incidents:** #259 pinned runners to ubuntu-24.04 (26.04 has no default-mysql-client). Flakes seen: GitHub 504/403 downloads, Microsoft apt 403, axe login timeout; `~/.cache/cli-subagents/briefs/asc4/retrier.sh` reruns failed jobs (max 2 per PR).
- **Review tool:** false 'fixer ended done and head did not move' blocks on #251, #261, #262 (essremodel/claude-subagents#104); a fresh review clears them.
- **Reconcile:** all round 4-6 worktrees and local branches removed (each matched its merged PR head); only asc-review2 and `preserve/*` remain. Primary checkout main is behind origin (not pulled by rule).
- **Next:** 46 open starred round-5 findings in progress.json backlog; v0.18.0 post-release smoke.

## Round 6 (started 2026-12-10 13:40 MST)

- **Picked:** top 10 starred round-5 findings: R5API-01..04 (asc6-tools), R5SEC-01 (asc6-proxyscope), R5API-05 (asc6-errors), R5SEC-02 + R5SEC-04 (asc6-auditsec), R5UX-01 + R5UX-03 (asc6-adminux).
- **CI hotfix #259:** ubuntu-latest moved to 26.04 (no default-mysql-client); runners pinned to ubuntu-24.04. Main went red after #254 (docs-only) for that reason.
- **Queue:** #259, then #251 (review re-run after a fixer false block), #255-#258 (round 5 lanes), then round 6 PRs as they open (`~/.cache/cli-subagents/briefs/asc6/autoqueue.sh`).
- **Round 5 reviews:** 85 findings ingested (#254); 84 round-2 leftovers marked done.

## Round 5 (started 2026-12-10 08:51 MST)

- **Round 4 so far:** #253 WP 7.2 hotfix (WordPress 7.2 made Plugin Check fail on Tested up to 7.1; new wordpress-stubs broke PHPStan on unchanged code; both fixed), #247 webhook nonces + styles, #249 canonical block reader, #248 axe gate + version-free admin snapshots, #252 phpcs anchors + smoke robustness. Smoke v0.16.1 to v0.17.0 passes. #250 coverage and #251 preset refresh (snapshot regen) are landing. #246 closed (superseded).
- **Round 5 lanes:** asc5-cirepro (R5-04), asc5-devsite (R5-05), asc5-zip (R5-09), asc5-debt (R5-10); read-only reviews rv5-sec/api/ux (R5-06..08) into the next backlog.
- **Landing:** `~/.cache/cli-subagents/briefs/asc4/land.sh` loop; `prep.sh` takes `asc5/<lane>` for round 5 branches.
- **Reconcile 2026-12-10:** merged round 4 worktrees/branches deleted; only `preserve/*` remote branches remain by design.
- **Not run:** /refresh-client-context (public repo, Q4).

## Round 3 (started 2026-12-07 20:30 MST): 100 starred items, 13 lanes

**Released 2026-12-08 05:23 MST:** v0.17.0 tagged on 42b4369 (Tyler approved) and published; release run 48058833810 success; releases/latest = v0.17.0; both ZIP .sha256 verified, ZIP embeds 0.17.0 (594,749 bytes, under the 640 KiB budget). Round 3: 100 of 100 starred items done.

**Status 2026-12-08 04:51 MST:** round 3 complete. #241 (QAL-10 REST split) and #242 (QAL-11 admin split, HTML snapshots unchanged) merged; release PR #243 merged as 42b4369, main is 0.17.0 and CI green. **Waiting on Tyler:** tag v0.17.0 (`git tag -a v0.17.0 -m v0.17.0 42b4369 && git push origin v0.17.0`). Follow-ups: webhook forms still on the shared admin nonce; a11y CI is report-only; regenerate `tests/admin-snapshots/html/` (still 0.16.1); `subagent review` false still-failing proofs bug.

**Status 2026-12-08 02:57 MST**
- **Merged (13 of 13 lanes, main CI green after each):** #225 dashboard roadmap, #226 updater, #227 lifecycle/uninstall, #228 digest + export, #229 webhooks, #230 security, #231 MCP read tools, #232 batch/block/multisite tools, #233 admin UI + a11y CI, #234 docs + parity matrix, #235 WP-CLI commands + scope preset, #236 scanner/SEO/tests, #237 CI/QA. Also #238 (status) and #239 (ZIP budget 512 to 640 KiB, same precedent as #208).
- **Review-proven defects fixed before merge:** purge cooldown wiped by a global object-cache flush; 429 without a real Retry-After header; multisite flash-transient wipe; status=future with a past date published at once; wp_list_users searched user_login for low-privilege callers; private/draft wp_block patterns leaked. CI-only findings fixed: Plugin Check (prepare() replacements, slow meta query, direct query), access preview missing new MCP tools, a11y login 404 (php -S argument order in runtime-smoke.sh).
- **Running:** refactor lane `asc3-refactor` (QAL-10 split class-rest-controller.php, QAL-11 split class-admin-page.php), pure move with delegating wrappers; lands alone.
- **Next:** v0.17.0 release prep after the refactor lands (CHANGELOG from the PR bodies' Changelog lines). Tagging needs Tyler's yes.
- **Smoke tests (A2):** runtime + ZIP-upgrade smoke pass locally against v0.16.1.
- **Private repo:** all 12 starred items landed; see that repo's HANDOFF.md.
- **Landing tools:** `~/.cache/cli-subagents/briefs/asc3/` (`land.sh`, `prep.sh`, `queue.txt`, `land.log`); `asc-land/ready.sh` now reads the CI gate for the exact head SHA.
- **Known tooling bug:** `subagent review` re-runs earlier proofs in the reviewer worktree after a fixer round and can report them "still failing" when they pass on the branch; a fresh review run gets past it.
- **Still open (Tyler):** Q3 WP.org distribution, Q4 client-context source, Q6 old PR #178 commits, Q9 signing key / WP.org slug.

## Round 2 (started 2026-12-05 08:13 MST): next top 100 after v0.15.0

**v0.15.0 is released** (latest; GitHub + WP.org ZIPs with .sha256, checksum verified). #194 release, #197 release-workflow fix; the unpublished v0.15.0 tag was re-pointed from 5c3a8eb to 1daa2ce before publishing.

**Round 2 lanes** (worktrees `.claude/worktrees/asc2-<lane>`, branches `fix/asc2-<lane>`): mcptools, mcpproto, content, media, updater, security, webhook, admin, integrations (Claude workers); ci, dx, health, perfx (Codex). Item lists: `progress.json` (round=2) and `docs/development/dashboard/BACKLOG.md`.

**Landing rule:** one PR at a time, `subagent review` pass + CI gate green, check main CI after each merge (round 1 broke main 4 times by combining independently green PRs).

**Resume:** `gh pr list -R tyhallcsu/ai-site-connector` · `subagent list | grep asc2-` · `pgrep -fl 'codex exec'` · scripts in the session scratchpad `lanes/` and `lanes2/`.



### Round 2 status 2026-12-06 20:47 MST
- **Merged (12 of 13 lanes + hotfix):** #199 perfx, #200 mcptools, #201 content, #202 media, #203 admin, #204 security, #205 mcpproto, #206 updater, #207 webhook, #209 ci, #210 health, #211 dx, #218 main hotfix (README row for GET /resolve-url after #200+#211). Main CI green at 487686e.
- **#208 integrations: MERGED c725d83 on 2026-12-06 with Tyler's review-gate override (main CI green).** Previous note: (FEAT-15 SEO, FEAT-17 redirects, API-29 OAuth metadata, FEAT-26 Abilities, COMPAT-06, SEC-28): NOT merged.** Head 1fb17ef: CI 32/32 green, integration 300 passed / 0 failed, including review proofs r1, r2, r4, r5, r6. The review pipeline reports BLOCKED ("4 defects still open") only because those proofs need a WordPress install it cannot run locally; round 4 review passed. Merging needs Tyler's REVIEW_GATE_OVERRIDE decision.
- **Needs Tyler:** Q11, Q13, Q14 resolved 2026-12-06. Still open (non-blocking): Q3 WP.org distribution, Q4 client-context source, Q6 old PR #178 branch commits, Q9 release-signing key / WP.org slug.
- **Release:** **v0.16.0 released** 2026-12-06 (Tyler approved). Release PR #220 merged as 16ce4a0 (review gate pass, CI 32/32, main CI 32/32); tag v0.16.0 on 16ce4a0; release run 47750517589 success; is releases/latest; both ZIP .sha256 verified, ZIP embeds 0.16.0, no progress.json/.review in ZIP.
- **v0.16.1 released** 2026-12-06 (Tyler approved): SEC-24 "MCP (all tools)" scope preset #222 (Option 2, no widening of existing passwords; WP-CLI --scopes does not take the preset yet), Dependabot #212-#217 merged (one at a time, main CI checked after each; #212 needed an unreachable return removed after WP_CLI::error). Release PR #223 merged as 338a4fa, tag v0.16.1, release run 47760630471 success (action-gh-release v3), releases/latest = v0.16.1, both ZIP .sha256 verified.
- **Other-repo review lanes:** taxes-2025#228 and claude-subagents#87 had already passed and merged; ess-aaio-bot#463 re-review started 2026-12-06 (head 18239dd; merge stays with that repo's owner).
- **Landing tools (durable):** ~/.cache/cli-subagents/briefs/asc-land/ (ready.sh, shim, rec.py). The session scratchpad was lost to a reboot.

## Round 1 (2026-12-05 00:00–03:40): 100/100 shipped as v0.15.0

## Autonomous run 2026-12-05: P0+P1, then Tier 1-4: COMPLETE (100/100 starred items on main)

**Coordinator:** desktop session. **Dashboard (public):** https://claude.ai/artifact/XHGhXEdYuREaG69aMs5jYY · source `progress.json` + `docs/development/dashboard/`.

### Merged to main (each: `subagent review` pass + CI gate green)

| PR | Lane | Items |
|---|---|---|
| #180 | ssrf | SEC-02 SEC-03 SEC-06 SEC-22 SEC-23 |
| #182 | access | API-01 SEC-04 SEC-07 SEC-09 SEC-16 PERF-02 UX-01 |
| #185 | admin | UX-02 UX-04 UX-05 UX-12 UX-13 UX-16 UX-17 UX-18 UX-23 UX-28 |
| #188 | updater | QA-01..03 QA-05 QA-06 DIST-01..04 COMPAT-11 |
| #186 | mcp | API-02..08 API-11 API-12 API-37 QA-16 |
| #191 | main hotfix | WP_Mock Patchwork (updater test isolation); API-12 reader vs SEC-04 |
| #189 | perf (Codex) | PERF-01 PERF-03 PERF-06..09 PERF-11 PERF-12 COMPAT-02 SEC-17 |
| #181 | webhook | QA-04 UX-03 PERF-05 QA-14 |
| #184 | auth | SEC-01 SEC-05 SEC-08 SEC-10 SEC-15 QA-12 QA-13 |
| #190 | formats | UX-06..11 UX-21 UX-31 UX-35 |
| #187 | compat (Codex) | COMPAT-03..05 COMPAT-07 SEC-14 |
| #183 | ci (Codex) | COMPAT-01 QA-07..10 DIST-05 API-17 |
| #193 | surface | API-09 API-10 API-13..15 API-18..22 API-24 PERF-04 PERF-10 DOCS-02 |
| #195 | main hotfix | PHPStan errors after #193 |
| #196 | sec31 | SEC-31 (batch route; fixed HTTP 500 on partial batch denial) |

Last verified main: `f3a8327` (#196). Earlier red mains were fixed by #191, #187 and #195.

### Waiting on Tyler
1. **Release v0.15.0:** PR #194 (version bump, CHANGELOG, readme, release notes; the workflow publishes `.sha256` for both ZIPs). After merge: `git tag v0.15.0 <merge-sha> && git push origin v0.15.0`. I did not merge or tag it, because tagging pushes the update to live sites through the self-updater.
2. **WordPress.org:** a WP.org build variant exists (#188). Plugin Check is report-only: 15 errors / 27 warnings left, mostly the GitHub updater by design (#183). Decide whether to submit.
3. `/refresh-client-context` was not run: this repo is public and has no client config.
4. Primary checkout `main` is 16 commits behind origin (not pulled by this session per worktree rules): `git -C <primary> pull --ff-only`.

### Lessons
- Lanes tested alone can break main together (#188+#180, #186+#182, #184+#190 on WP 5.6, #193 before PHPStan). Check main CI after every merge.
- Land one PR at a time once reviewed; `gh pr update-branch` or resolve lanes before re-gating.
- `subagent` refuses workers when the 1-min load is over 40; other sessions (Next/Playwright/bfs) pushed load to ~200 tonight.

### Remaining roadmap
77 unstarred items from the review are in `progress.json` / `docs/development/dashboard/BACKLOG.md`.

<!-- autonomous-run:end -->

## Status 2026-12-04 (session: review + roadmap)

**Owner of this lane:** desktop session in worktree `.claude/worktrees/asc-dashboard`, branch `docs/dev-dashboard-2026-12-05`. No other session or Codex coordinator owns merges here (checked open PRs and `docs/development/OPERATING_BRIEF.md`).

- **Code:** unchanged since v0.14.0 (`git log v0.14.0..origin/main` is docs/chore only: #174, #175, #176).
- **Dashboard:** https://claude.ai/artifact/XHGhXEdYuREaG69aMs5jYY (slug `f537bc18-b7af-428b-af5c-85e360008e8d`). Source of truth is `progress.json` (repo root); render with `python3 docs/development/dashboard/build.py`; add review reports with `docs/development/dashboard/ingest.py`. The rendered page is committed at `docs/development/dashboard/index.html`.
- **Review lanes (read-only, cli-subagents):** asc-rev-SEC / API / UX / QA / PERF. Reports are ingested into `progress.json` as the backlog; the top 100 by score carry a star. **Nothing is being built until Tyler picks items** (dashboard question Q1).
- **Local cleanup:** 21 local branches deleted, all with merged PRs and tips equal to the merged PR head. The reconcile branch's 2 docs are on main under `docs/development/`. Worktree `asc-dev-audit-ship` (clean, detached at `4418c8c`) removed. Recovery: `git branch <name> <sha>` from the list below.
- **PR #177** (2026-12-03 handoff refresh) is superseded by this section; its facts are folded in here (merged since checkpoint: #175 preserved prompt docs, #176 gitignored session state).
- **Merge gate:** merging any PR needs `subagent review <pr-url>` to pass first (hook `pre-merge-review-gate.sh`).
- **/refresh-client-context:** not run. This repo has no client sync config and is public; see dashboard Q2.

<details><summary>Deleted branch SHAs (recovery)</summary>

```
4839e11e9ada0ca3843cd5ea74aa0a07f41c3184 chore/ci-test-harness
b3ae85e0bb55ee60a504ed7e2440a4b13231ab1a chore/release-0.10.0
2f0a4631e29248ac9d23a3c0ea55925068dbda52 chore/release-0.11.0
05e7fd159c3c430079d0ceaa5ad9e2a12c7f0711 chore/release-0.12.0
bd084a489917a0aa0db5c89ea90ef15501be1647 chore/release-0.12.1
0342f1a14b725812d133fc0dcde9e100edc63d76 docs/checkpoint-0.12.1
d21209ac157249c6f71583b0fc5a73a227d7f495 docs/checkpoint-policy
983fc3cbbb5178f505e3f161de7b3be629d25755 feature/broken-links
f634b913743331f9530d1fee59f55dc0dfe8cb5e feature/connector-switch
806a464b80a9beceee656c25062b6ed025b331ec feature/content-inventory
86d90839261398d26e59aa2ba3305f02b780eab4 feature/content-update
038ad3ad859dbac216737eadb02920cf0b2527f1 feature/dup-cross-window
3c65437d55405fd8050c3710a0a30de0a0a6e344 feature/export-bundle
f9f4b0a2aab96649f05038b3e79962bfee831c74 feature/mcp-admin-tools-audit-media-cache-export
a5f154ec572edae8c6ecb6b6810e1bf92b80caa4 feature/media-audit
c166622a9e54a39e314c2384f9ea3556ae07d4eb feature/queue-wordpress-mcp-diagnostics-and-export-tools
72550fe5fe16617e8609d904fafc2550d2d07de0 fix/audit-0.12.1
be339961a361ebb6e3bbb3e8eb98b35b231ce322 fix/export-consistency
74cd9f964a4c1ef565ee427eb1e8f3cba6ce8553 fix/export-coverage
359601aaa57042d9d15feccebd44eefda2ff144d reconcile/2026-10-19-wip-ai-site-connector
9112f8e9e0c11c704ddee32e8fee41eedb4aef1b worktree-asc-dev-audit-ship
```
</details>

## Previous checkpoint (2026-10-09)

**Updated:** 2026-10-09 (America/Denver) · **State:** v0.14.0 released, verified and on the dev site. No open issues and no open PRs. **PAUSED.** · **Session:** `asc-dev-audit-ship`
**Repo:** tyhallcsu/ai-site-connector (public). The parent `ess-custom-plugins` directory is not a repo.
**Primary checkout:** `/Users/tylerhall/Documents/GitHub/ess-custom-plugins/ai-site-connector`. Its local `main` is `16f5816`, far behind `origin/main`; fast-forward it before use. This session did not modify it.
**Session worktree:** `.claude/worktrees/asc-dev-audit-ship`, branch `docs/checkpoint-0.14.0` (this checkpoint).
**Rules:** `docs/development/OPERATING_BRIEF.md` · **Dev site:** `docs/development/DEV_SITE.md` · **Log:** `docs/development/WORK_LOG.md` (evidence for everything below)

## Verified state

| Item | Value | Evidence |
|------|-------|----------|
| `origin/main` | `48a2851` — chore(release): v0.14.0 (#173), plus this checkpoint | `git log origin/main` |
| Latest release | **v0.14.0**: tag on `48a2851`, stable, `releases/latest`. ZIP is 314,945 B with 69 files, sha256 `ce60d54f…8177`. Embeds 0.14.0; no dev paths. A local rebuild of the tag gives the same bytes. | release run 37914458451 |
| Unreleased on main | nothing apart from docs | `git log v0.14.0..origin/main` |
| Branch protection | `main` requires `CI gate`, reported by GitHub Actions. It passes only when every CI job succeeded, including each WP compat row (#170). Branches don't have to be up to date, no review is required, admins are not enforced, and force pushes and deletions are off. Agents never use the admin override. | `gh api repos/tyhallcsu/ai-site-connector/branches/main/protection` |
| CI | 21 jobs. Compat rows block, and downloads retry (#170). #173 21/21 (upgrade v0.13.1 → v0.14.0; integration 117/117 × 6 WP builds); main `48a2851` 21/21. | runs 37913909226, 37914223152 |
| Dev site | http://localhost:8790 runs **v0.14.0** from the release asset (same sha256), and the audit is clean on every tab. `access-preview` was checked against real enforcement: for `ai-agent` on post 8 it predicted `asc_forbidden_post`, and a real dry-run update failed with that code. `bin/dev-site.sh` now gives up on a hung Docker and flags a stale deploy record (#166). | `bin/dev-site.sh status`, WORK_LOG 2026-10-09 |

## Owner decisions / blocked

None open. #97: the local dev site is canonical. #99: `CI gate` is required. #131: the newer mint/cyan icon.

## Next actions

1. Nothing is required. New work starts from `gh issue list` (empty at this checkpoint).
2. Docker Desktop has hung twice (2026-10-05 and 2026-10-07). `bin/dev-site.sh` now fails fast with recovery steps; the recovery itself is in `DEV_SITE.md`.

Resume: `cd <worktree> && git fetch && gh pr list -R tyhallcsu/ai-site-connector && bin/dev-site.sh status`

## How to test locally

```bash
docker start asc-mysql-test || docker run -d --name asc-mysql-test -e MYSQL_ROOT_PASSWORD=root -p 127.0.0.1:33306:3306 mysql:8.0
TMPDIR=$PWD/.tmp composer test        # composer install first; vendor/ is gitignored
WP_DB_HOST=127.0.0.1:33306 WP_DB_PASSWORD=root WP_PORT=8775 bash tests/runtime-smoke.sh
bash tests/zip-upgrade-smoke.sh "$(bin/build-release-zip.sh | tail -n1)"
```

Without Docker, these all pass locally: `composer test`, `composer lint`, `composer phpcs`, `tests/security-grep.sh`, `tests/package-smoke.sh` (400 KiB ZIP budget, 20 KiB header mark) and `tests/dev-site-guard.sh`.

## Workers / services

- Subagents: none. Background watchers: none running.
- Docker engine 28.3.3. Running: `asc-dev-wordpress-1`, `asc-dev-db-1`, and another project's `uptime-kuma` (leave it alone). `asc-mysql-test` is stopped (disposable). Stop the dev site with `bin/dev-site.sh stop`.
- Sandbox: `deploy`, `rollback`, `audit` and PHPCS need a writable `TMPDIR` (the session scratchpad). `audit` uses `ASC_DEV_CACHE` set to a scratchpad Playwright install.
