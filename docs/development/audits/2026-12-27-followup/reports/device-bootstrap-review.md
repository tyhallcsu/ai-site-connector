Static review completed; `bash -n` passed. No script execution, network access, edits, or device writes performed.

Verified:

- Contains a public key only; no embedded private keys. `ssh-keygen -A` generates device host keys locally when run.
- Preserves existing `authorized_keys` entries and appends the supplied key only if absent.
- Sets restrictive SSH directory/file permissions.
- Enables public-key authentication and disables password and keyboard-interactive authentication.
- Binds SSH specifically to `DEVICE_LAN_IP:8022`.
- Rejects execution as root and disables root SSH login.
- Installs OpenSSH using Termux’s `pkg`; no alternate download source appears. Actual repository provenance depends on Termux’s configured sources.
- Makes no firmware, root, or boot changes.

Two limitations in failure behavior:

- `set -eu` stops on most failures, but provides no tailored recovery guidance.
- If writing `/sdcard/download/local-access-info.txt` fails, SSH may already be running despite the script reporting failure.

No blockers for the stated manual, fresh-Termux workflow, assuming the device currently owns the specified LAN IP. SSH remains nonroot; later `su` access requires separate verification. APK verification and installer approval were outside this script review.
