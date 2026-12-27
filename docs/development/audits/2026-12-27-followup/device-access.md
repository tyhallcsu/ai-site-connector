# Local Android control — verified handoff

<context>
The owner authorized local control and backups of their SuperBOX S7MAX, Android12, ARMv7 userspace. Termux installation and normal storage permission are complete. The bootstrap executed successfully after a full package upgrade. SSH authentication, existing root access, screenshots and Android button input now work from the Mac. Automatic startup after reboot is now verified: Termux does not need to be opened manually. Repository audit PRs606,607 and614 were already merged with37/37 exact post-merge checks; this device follow-up does not reopen those audits.
</context>

<environment>
- Authenticated key-only SSH runs as the normal Termux app user on the device LAN address, port8022. Password, keyboard-interactive and direct root login are disabled.
- The dedicated Mac key and pinned known_hosts live in the private backup access directory. The host fingerprint was compared with owner-provided IMG_4526 before login.
- Existing vendor su uses `su 0 id`, not `su -c id`. Actual output verified uid0; no rooting exploit or firmware change was used.
- Native ADB is stopped and reports authentication disabled in its stock configuration. It was not enabled. Use the authenticated SSH channel for control.
</environment>

<files>
1. This file is the current device checkpoint; it supersedes older pending-access instructions.
2. [superbox.py](device-tools/superbox.py): reusable standard-library Mac CLI; connection secrets and host settings come from a separate private JSON config.
3. [backup.py](device-tools/backup.py): bounded live app-data backup, socket exclusions, strict SSH verification, archive readback and manifest. Refuses insufficient free space; nonzero tar exits remain explicitly incomplete and return failure.
4. Local private root: `Documents/Codex/device-backups/superbox-192.168.1.137/2026-12-27/` under the owner's home. Read access/access.json for exact connection paths; never commit it.
</files>

<skills_used>
- conversation-handoff skill for portable checkpoint structure.
- Codex CLI subprocess workers reviewed bootstrap compatibility, authentication, root verification and the control/backup utilities. Raw worker transcripts stay private.
</skills_used>

<decisions_made>
- A local `~/.local/bin/superbox` wrapper uses private copies of the tool and configuration. Supported commands: status, screenshot OUTPUT, key CODE, tap X Y, text TEXT, shell COMMAND, shell --root COMMAND. Paths and text are shell-quoted. Text is printable ASCII; literal `%s` is rejected because Android interprets it as spaces.
- Status and root identity succeeded. Screenshot files passed PNG chunk integrity and bounded scanline decoding checks; an intentionally truncated PNG was rejected. A remote Escape button event returned success, followed by another valid screenshot.
- Device HOME contains private `g` (corrected full-upgrade bootstrap) and `start-local-access` (key-only restart without package installation). The restart helper correctly reports an already-running server. Termux wake lock was requested. Boot persistence was subsequently installed and tested as described below; Android can still stop apps after a force-stop or future policy change.
- If Termux is force-stopped or remote access otherwise needs manual recovery, open it and run `sh ~/start-local-access`. After address changes, reconcile the pinned connection and listener configuration rather than guessing a new host.
</decisions_made>

<known_pitfalls>
- File Manager sharing of g/g.txt fails because its FileProvider does not grant Termux URI access. Do not repeat Share/Open-with instructions. Normal storage permission followed by direct script execution worked.
- `pkg update` only refreshed package metadata; installing OpenSSH before a full upgrade caused missing libcrypto.so.4. Full `pkg upgrade -y` resolved it. Never create library symlinks or disable package/TLS verification.
- The verified shared-storage baseline is18files/488,789,016bytes, retained privately with hashes. SD source data was excluded by owner instruction.
- The new live app-data archive is132,512,206bytes,14,738entries,259,025,811file-payload bytes. Full gzip CRC, tar payload readback and archive SHA256 completed. Remote tar exited1 with exactly four Unix-socket warnings. It is labeled `root-backup/app-state-live.incomplete.tar.gz`; do not claim complete coverage or a tested restore. Manifest/stderr remain private.
- Scopes: data/user/0, user_de/0, system, misc, vendor and adb. Installed APKs, firmware partitions and shared media are not in this new archive. This was live data, not an atomic database snapshot, and does not preserve all Android restore metadata.
- A second live app-data archive was successfully created on the device at `/data/local/tmp/codex-backups/app-state-live-20261227.tar.gz`, mode-private directory,129,679,217bytes. All four enumerated sockets were explicitly excluded. Remote tar creation, full gzip decompression and tar listing passed; SHA256 is recorded in the private local result JSON. It is a same-device secondary copy, not an off-device disaster-recovery backup. Transferring it to the Mac is deferred by the free-space reserve. The stock gzip lacks `-t`; successful verification used `gzip -dc ... >/dev/null`.
- Revised backup code excludes enumerated sockets, bounds stdout/stderr, monitors free space while either stream is idle, retains64MiB flush headroom above a2GiB reserve, and never overwrites existing output. A clean rerun was refused before transfer: Mac free space had fallen from about4.2GiB to1.1GiB during the session. No unrelated files were deleted to reclaim space.
</known_pitfalls>

<task>
1. Preserve working SSH and the private backups. No owner interaction is currently needed for local commands/screenshots/button input or normal reboot startup.
2. Before additional backup work, recheck free space; the revised app-data backup requires at least3GiB free. Use a new private destination after sufficient space or another approved volume is available.
3. Review exact archive stderr and coverage privately before any restore. Do not restore app data or alter firmware without a concrete, separately reviewed plan.
4. Keep public status synchronized with verified outcomes; do not confuse a readable live archive with a complete device image.
</task>

<output>
This runbook and the generic utilities are saved in the repository. Keys, access.json, authorized-key bootstrap, backup contents/manifests, screenshots and raw CLI transcripts remain private on the Mac. The owner needs only a short completion update identifying working root control and the backup limitation.
</output>

<constraints>
Use Codex CLI subprocess subagents, at most two concurrently. Preserve existing branches/worktrees. No password/root SSH, host-check bypass, unauthenticated ADB, firmware changes, destructive cleanup, or public device data. Keep the owner's TV instructions short. Do not restart completed repository audits.
</constraints>

1Password completed: the existing dedicated Ed25519 key was imported into an SSH Key item titled `SuperBOX S7MAX — Local SSH control` in the owner’s private vault, with connection, host-fingerprint and restart notes. The native app reported item creation, and saved-item readback showed the matching public key/fingerprint, concealed private key and notes. CLI approval timed out; native desktop import succeeded without changing CLI permissions. No credential is in this repository.


## Automatic startup — installed and reboot verified

- Installed official [Termux:Boot v0.8.1 GitHub-debug APK](https://github.com/termux/termux-boot/releases/tag/v0.8.1),743,812bytes, SHA256 `97e6d336f05b59f7cb25e8efa7173e0a6e665f3022b75c6d55a69b6399ecacc8`; matched the release checksum. Android accepted the shared-UID installation alongside GitHub-debug Termux0.118.3, confirming signing compatibility. Existing Termux and its data were preserved.
- Started `com.termux.boot/.BootActivity` once to clear the newly installed app’s stopped/not-launched state, as required by [official usage instructions](https://github.com/termux/termux-boot#usage).
- Added Doze allowlist entries for `com.termux` and `com.termux.boot`. Both were absent beforehand and remained present after reboot. Background app-op defaults were already allow; no app-op changes were needed.
- Installed [20-superbox-ssh](device-tools/20-superbox-ssh) into the private `~/.termux/boot/` directory as the Termux user, directory/script mode0700. It requests the Termux wake lock and invokes the existing `~/start-local-access` helper. It never installs packages or starts SSH as root.
- Startup is serialized using `flock`. Each helper attempt has a10second timeout, with up to60 attempts and5second delays; worst-case startup retry time is about15minutes. The successful observed boot needed one attempt. The log directory is0700, logs0600, rotation keeps the preceding invocation, and known log/lock symlinks are refused. Retry exhaustion releases the wake lock.
- Performed an actual Android reboot. Kernel boot ID changed and boot_count increased13→14; sys.boot_completed became1. The new-boot log recorded SSH startup on attempt1. The polling verifier reconnected after49.8seconds; this measures from verifier startup, not the entire reboot duration.
- Strict pinned-host-key authentication succeeded without opening Termux. The foreground activity was the SuperBOX launcher. App identity remained uid10121 and existing `su 0 id` again returned uid0. The daemon command line and effective configuration retained port8022, the configured LAN-only ListenAddress, public-key authentication enabled, password and keyboard-interactive authentication disabled, and PermitRootLogin=no.
- No system/vendor boot files, firmware partitions, root configuration or ADB settings were changed. The existing SSH key remains the one saved in 1Password; no new credential was generated.

### Recovery and rollback

Normal reboots now start access automatically. If an Android force-stop or future vendor policy blocks startup, the manual recovery remains `sh ~/start-local-access` after opening Termux. This setup assumes the configured LAN address remains assigned to the box; update both listener and Mac connection settings if that address changes, preserving host verification.

To disable this autostart while retaining manual SSH, move `~/.termux/boot/20-superbox-ssh` to `~/20-superbox-ssh.disabled` (outside the boot directory). Alternatively disable only the add-on with existing root: `pm disable-user --user 0 com.termux.boot`. To restore it, re-enable that package, launch its activity once and restore the script. Do not uninstall or clear Termux.

If fully reverting the power exceptions, remove only the two entries added by this setup using `cmd deviceidle whitelist -com.termux -com.termux.boot` as existing root. Disabling boot startup does not terminate the current SSH session; no reboot is required to move the script. Personal configuration, keys, logs and verification JSON remain in the private Mac backup access directory.
