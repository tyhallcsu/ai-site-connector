<context>
AI Site Connector bounded audit of main began at56cf8b3. Three verified production defects were fixed in PRs592–594. A post-merge WordPress cron race led to harness-only follow-up596. All changes used CLI subprocess workers and independent CLI review; every PR was guarded-squash-merged after 37 successful current-head checks. All four exact post-merge runs are green; the authorized audit is complete.
Evidence integration is tracked in PR601; independent CLI review corrected historical commit links and added a durable failed-job excerpt. Consult that PR’s checks for its exact merge/post-merge result.
</context>
<files>
1. README.md — audit findings, validation, CI incident and portable reproduction commands.
2. ci-evidence.json — exact merge SHAs and final job-level evidence, authoritative snapshot.
3. reports/ — final audit, implementation and independent review deliverables.
4. tests/ — combined final-main PHPUnit and bridge logs.
5. Repository handoff.md and docs/development/WORK_LOG.md — earlier canonical checkpoints, preserved.
</files>
<decisions_made>
- Preserve existing contributors' work, feature branches and worktrees. No release/tag/deployment performed.
- Production fixes: response envelope validation, offloaded pagination total, depth-outline truncation flag.
- Harness correction: disable automatic cron in disposable config, preserve explicit cron tests and immutability assertions.
- Combined production main 8535ab4:2160PHP tests/15873 assertions and22bridge tests pass.
</decisions_made>
<known_pitfalls>
- GitHub pending-main concurrency can replace a pending run. Verify exact SHA; retry scheduling cancellation once the next run acquires jobs.
- A cron job consumed publication-marker metadata during an immutable fingerprint test. Exact checksum reconstruction supports this; no row-level SQL trace captured. See incident report.
- Worker sandbox setup errors were cleared by actual orchestrator runs; never weaken assertions to hide setup failures.
- Two unrelated Android device photos await project clarification; no embedded commands were executed.
</known_pitfalls>
<task>
No further audit fixes remain. Start future work by fetching origin and reconciling live issues, PRs and main; do not repeat completed merges.
</task>
<output>
This directory is the portable repository evidence package. Relevant final reports and test results are saved; raw CLI transcripts, caches, dependencies and unrelated device photos are excluded.
</output>
<constraints>
Use requested /cli-subagents for new correction work. Preserve PHP7.4/WordPress5.6 compatibility. No force pushes, protection bypass, settings changes, releases, deployment or branch/worktree deletion. No active workers/services should remain at completion.
</constraints>
