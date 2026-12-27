# Local Android access — final handoff

Observed profile from user screenshots: SuperBOX S7MAX, Android12, ARMv7 userspace, root reported by AppManager. Actual terminal su access has not been checked. Initial ADB/SSH/VNC probes and ADB mDNS found no endpoint; FTP provides shared-storage file access. Later probes found TCP6466/6467 listeners; a native AndroidTV pairing attempt using androidtvremote2 timed out before a code prompt; it has not authenticated.

## Completed

- Pre-setup backup of all FTP-accessible internal shared-storage files:18 files,488,789,016 bytes; manifest/hash evidence stored privately on the Mac. SD source contents not backed up.
- Official Termux v0.118.3 ARMv7 APK downloaded, upstream checksum matched, FTP upload readback matched.
- Same verified APK copied to the user's Mac-mounted SD card, then that card was safely ejected on the user's request. The user subsequently confirmed installation and launch of Termux.
- Separate Mac SSH key created locally. A reviewed bootstrap containing only its public key was staged in internal download. No private key or device payload is committed here.

## Current user action

In File Manager, select `g` → Share → Termux → keep filename `g` → Open Directory. Type only:

```sh
sh g
```

Termux's receiver copies the file into its private downloads directory and opens a shell there. Sharing does not execute it automatically. No broad storage permission is needed. The personal helper remains local and must not be published.

## Verification after execution

1. Read the helper's private user/fingerprint information, written before SSH startup. Confirm the app username and compare the host-key fingerprint with the Mac connection before accepting it.
2. Verify SSH on port 8022 authenticates with the separate local key as the normal Termux user. Port 8022 is still closed at this checkpoint; no successful execution or SSH login is claimed.
3. Only after that authenticated session works, run `su` and `id`, approving the existing root manager's prompt locally if needed. Only `uid=0` establishes root for that session.
4. Treat GUI access as separate work requiring an authenticated supported connection; FTP or SSH alone does not establish ADB or scrcpy control.

Keep Termux open during initial verification. If the helper reports a startup failure, inspect whether a listener started before rerunning. A manually started Termux SSH server can be stopped with `pkill -x sshd`; avoid stopping an unrelated server. FTP was restarted for staging, but no later service state is established here.

Sources: [official Termux release](https://github.com/termux/termux-app/releases/tag/v0.118.3), [Termux execution/storage environment](https://github.com/termux/termux-packages/wiki/Termux-execution-environment), [ADB connection documentation](https://developer.android.com/tools/adb), [scrcpy connection documentation](https://github.com/Genymobile/scrcpy/blob/master/doc/connection.md).

## Latest observed device state

The user confirmed Termux installed and its black terminal opened. They have no keyboard and prefer not to type long commands with the TV remote. A screenshot showed a typing error (`cd` instead of `cp`, plus a space in the filename), so the original bootstrap did not execute. FTP stopped accepting connections while Termux was open; its short `go.sh` alias was never copied. Do not repeat those long path instructions.

A later normal native-TV pairing attempt through androidtvremote2 timed out before a code prompt; no pairing or input control succeeded. The user could not find Developer options. These attempts did not modify firmware or bypass authorization.

The supported short-input route is now staged: the user restarted FTP, and a small file named `g` was uploaded into internal `download` and readback verified. In the file manager, select `g` → Share → Termux → keep filename `g` → Open directory. Termux's receiver saves the file in its private downloads directory and opens a shell there. It does not run the file automatically. The only typed command is `sh g` (four characters).

This helper uses the same key-only SSH setup, writes user/fingerprint information into a private `local-access-info.txt` file before starting the listener, and needs no broad Termux storage permission. It preserves existing authorized keys even if their last line lacks a newline. Source and shell syntax were reviewed; actual execution, SSH authentication, root and GUI control remain unverified at this checkpoint. Do not publish the personally configured helper or any private key.
