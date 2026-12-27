**The proposed Termux route fits this device for terminal access with existing root.** Use `termux-app_v0.118.3+github-debug_armeabi-v7a.apk` from the [official v0.118.3 release](https://github.com/termux/termux-app/releases/tag/v0.118.3). That asset matches the reported 32-bit ABI; Android 12 is compatible. Avoid the `arm64-v8a` APK.

1. Download the APK and release checksum file on the Mac. Compare its SHA-256 using `shasum -a 256`.
2. Transfer the APK through the existing FTP connection into **internal storage → Download**. This only stages the file.
3. On the box, open that APK with its file manager, approve “Install unknown apps” for that installer if prompted, and approve installation. Launch Termux locally and let its initial bootstrap finish.

**One-time SSH bootstrap**

Run these inside Termux as its normal app user:

```sh
pkg update
pkg install openssh
mkdir -p ~/.ssh
chmod 700 ~/.ssh
nano ~/.ssh/authorized_keys
```

Paste only the Mac’s SSH **public key** into that file, as one line. Keep the private key on the Mac. Then:

```sh
chmod 600 ~/.ssh/authorized_keys
whoami
ssh-keygen -lf "$PREFIX/etc/ssh/ssh_host_ed25519_key.pub"
sshd -p 8022 -o PubkeyAuthentication=yes -o PasswordAuthentication=no -o KbdInteractiveAuthentication=no -o PermitRootLogin=no
```

Record the username and host-key fingerprint locally. From the Mac:

```sh
ssh -p 8022 -i ~/.ssh/YOUR_PRIVATE_KEY TERMUX_USERNAME@BOX_LAN_IP
```

Compare the displayed host fingerprint before accepting it. Once connected:

```sh
su
id
```

Approve Termux’s root request on the box if prompted. `uid=0` confirms that session has root. SSH itself remains under Termux’s app account; privilege comes from the device’s existing `su`.

**Limits and failure cases**

- AppManager’s root access does **not** guarantee Termux will receive root permission. If `su` fails, inspect the existing root manager’s grant for Termux; do not replace root or firmware.
- Keep Termux running during initial testing. Android background restrictions may stop SSH. Stop the manually started server afterward with `pkill -x sshd` inside Termux.
- A signature conflict can indicate an existing Termux installation from another distribution. Preserve its data before considering replacement.
- This provides **terminal control**, not screen mirroring or mouse control. Standard scrcpy needs a working ADB connection; SSH and root alone do not establish one. With no ADB device currently available, GUI control remains unconfigured. See [scrcpy connection documentation](https://github.com/Genymobile/scrcpy/blob/master/doc/connection.md) and [Android’s ADB documentation](https://developer.android.com/tools/adb).

These are setup instructions only; no device, network, repository, or SD-card changes were performed.
