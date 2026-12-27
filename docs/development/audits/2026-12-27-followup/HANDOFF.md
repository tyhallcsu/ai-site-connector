<context>
Bounded AI Site Connector audit at maina8c4fa8 found three reproduced functional defects. PR606 addresses duplicate-scan query false success (#603); PR607 addresses expired scheduled restores and failed-restore recovery (#604/#605). CLI implementations and independent reviews completed; full local suites pass. This checkpoint is saved with PR607 before hosted integration is complete. User-owned Android device access is a parallel task and remains partially blocked on local Android installation.
</context>
<files>
1. README.md — finding/validation evidence and links to PR606/607 final-head and exact post-merge checks.
2. reports/ — bounded audit, implementation and independent correction-review final deliverables.
3. tests/ — actual orchestrator full/focused test console results; initial media error-catalogue failure retained as history.
4. device-access.md — redacted device state and next local setup actions; no keys or backups in Git.
5. Repository handoff.md and docs/development/WORK_LOG.md — prior authoritative history preserved.
</files>
<decisions_made>
- Preserve existing contributors' work. Normal guarded squash merge after final-head checks, followed by exact post-merge CI.
- Combined branch after merging606 and fixing PHP8.5 reflection guards:2202/16049 PASS onPHP8.4.
- Full media suite2196/16013; content2198/16024. Both PHPStan configs pass for each. Scope functional correctness; no broad security/cryptography research.
- FTP backup includes internal shared storage only. SD source data excluded. User later explicitly authorized copying verified Termux installer onto their Mac-mounted SD card.
- No Android install or root/GUI connection is claimed complete. App must be launched locally; key-only SSH and existing su can then be verified.
</decisions_made>
<known_pitfalls>
- New asc_ error codes require canonical aliases and docs; full suite caught and cleared this for the duplicate fix.
- PHP8.5 deprecates reflection setAccessible: new restore tests were corrected to call it only when PHP_VERSION_ID<80100, preserving7.4/8.0 behavior and all assertions. Hosted rerun required.
- Run full PHPUnit serially: worktree dependencies share mutable fixture directories. Reviewer sandbox setup failures do not establish test failures; root actual runs passed.
- FTP MLSD ignores its path argument on this server: CWD first, then MLSD without an argument. FTP cannot execute Android's installer or grant ADB pairing.
- Local Python3.9 lacks hashlib.file_digest; the backup verifier uses streamed hashlib.sha256 instead. Transfer bytes were recovered and verified without redownloading.
</known_pitfalls>
<task>
Reconcile live PR606/607 heads and main before any mutation. Finish final-head checks, guarded merge each as ready, verify exact merge-SHA CI, announce merges, and save final job snapshots/handoff. Do not repeat completed merges. For the device, the verified APK is on the user's SD card and internal download; await installer/Termux launch, then execute the reviewed bootstrap as the normal app user, verify host identity and key-only SSH, and test existing su before root operations. Do not claim full-system backup or GUI control until verified.
</task>
<output>
This repository directory is the portable audit evidence/checkpoint package. Final integration status is recorded in PR606/607 checks and validation sections. The orchestrator also saves final handoff/job artifacts in the workspace outputs directory. Local device backup and access credentials remain in the user's private local backup directory.
</output>
<constraints>
Use requested /cli-subagents for further verified correction work. Preserve PHP7.4/WP5.6 support. No release/tag/deploy, force push, protection bypass, settings changes or branch/worktree deletion. Do not publish keys, device backups or private reasoning/transcripts. Leave no active reviewers/test services at completion; any deliberately enabled device access service must be documented.
</constraints>
