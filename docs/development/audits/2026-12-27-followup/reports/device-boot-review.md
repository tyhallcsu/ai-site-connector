# Pre-reboot independent CLI review

The source review below preceded deployment and the real reboot test. Subsequent reboot verification succeeded; the current [device handoff](../device-access.md#automatic-startup--installed-and-reboot-verified) records those results.

No actionable blockers found in [20-superbox-ssh](/Users/bradbanks/Documents/Codex/2026-12-26/use/work/device-boot/20-superbox-ssh).

The earlier review’s main findings are addressed: startup uses `flock`, helper calls have a timeout, log symlinks are rejected and permissions restricted, the Termux UID is enforced, and retry exhaustion releases the wake lock.

Successful startup retains the wake lock. Sequential invocations still rotate logs and rerun the helper; this is acceptable under the stated helper behavior.

`sh -n` passed. Actual reboot validation remains outstanding, particularly LAN readiness and successful SSH startup. No network commands ran or files changed.