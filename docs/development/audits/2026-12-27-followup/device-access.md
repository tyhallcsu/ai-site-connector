# Local Android access — checkpoint

Observed profile from user screenshots: SuperBOX S7MAX, Android12, ARMv7 userspace, root reported by AppManager. Actual terminal su access has not been checked. Initial ADB/SSH/VNC probes and ADB mDNS found no endpoint; FTP provides shared-storage file access. Later probes found TCP6466/6467 listeners; a native AndroidTV pairing attempt using androidtvremote2 timed out before a code prompt; it has not authenticated.

## Completed

- Pre-setup backup of all FTP-accessible internal shared-storage files:18 files,488,789,016 bytes; manifest/hash evidence stored privately on the Mac. SD source contents not backed up.
- Official Termux v0.118.3 ARMv7 APK downloaded, upstream checksum matched, FTP upload readback matched.
- Same verified APK copied to the user's Mac-mounted SD card, then that card was safely ejected on the user's request. Opening the installer and granting installation on Android are still user-local steps.
- Separate Mac SSH key created locally. A reviewed bootstrap containing only its public key was staged in internal download. No private key or device payload is committed here.

## Next steps

1. Safely eject the card from the Mac, insert it into the box and open `Termux-0.118.3-armv7-Codex.apk` with Android's installer. Launch Termux and let its initial environment setup finish. Its private environment should stay in private app storage; the portable card holds the installer.
2. Run `termux-setup-storage` as the normal Termux app user and grant the requested storage access. Copy the staged `setup-local-access.sh` into private Termux HOME, review/verify it against the locally staged original, then run it using Bash. The prepared script installs OpenSSH from configured Termux repos, preserves existing authorized keys and authorizes this Mac's public key.
3. The script binds port8022 to the device's current private LAN address and disables password, keyboard-interactive and root SSH login. It does not modify firmware, root management or boot startup. Keep Termux open during initial tests. If the LAN address changed, update the binding intentionally before running.
4. Compare the displayed device host-key fingerprint with the Mac connection before accepting it. Use the separate local private key and Termux username. After the authenticated app-user session works, run `su` and `id`; approve the existing root manager's prompt locally if needed. Only uid0 establishes actual root.
5. Screen control remains a separate ADB/scrcpy setup. Do not assume FTP or SSH alone creates an ADB connection. Inspect the device's supported authenticated debugging path once authorized shell access works.

The manually started SSH server can be stopped from Termux with `pkill -x sshd`. Do not kill an unrelated server. No server has been started by the prepared script at this checkpoint. If status-file writing fails after startup, verify whether SSH started before rerunning.

Sources: [official Termux release](https://github.com/termux/termux-app/releases/tag/v0.118.3), [Termux execution/storage environment](https://github.com/termux/termux-packages/wiki/Termux-execution-environment), [ADB connection documentation](https://developer.android.com/tools/adb), [scrcpy connection documentation](https://github.com/Genymobile/scrcpy/blob/master/doc/connection.md).
