# Local control tools

These tools use an existing owner-authorized, fingerprint-pinned SSH connection. They do not obtain root or enable Android debugging. The supplied backup scope and 1GiB stream budget reflect the measured device in the [handoff](../device-access.md).

Keep the JSON configuration outside git, mode0600:

```json
{"host":"DEVICE_LAN_IP","port":8022,"user":"TERMUX_USER","identity":"/absolute/private/key","known_hosts":"/absolute/private/known_hosts"}
```

```sh
python3 superbox.py --config /private/access.json status
python3 superbox.py --config /private/access.json screenshot /private/screen.png
python3 superbox.py --config /private/access.json key 3
python3 superbox.py --config /private/access.json shell --root 'id'
python3 backup.py --config /private/access.json --destination /private/NEW-backup
```

`key 3` is Home; key111 is Escape. Screenshots require a new output filename and are private. Text input supports printable ASCII and rejects literal `%s`; Android interprets that sequence specially. The screenshot validator supports Android screencap 8-bit RGB/RGBA, validates chunk CRCs, bounds decompression and validates scanline lengths/filter values.

The backup needs at least3GiB free, retains a2GiB reserve plus64MiB flush headroom while transferring, limits uncompressed output to1GiB and stderr to10MiB. Existing outputs are preserved. It reads live app data without stopping applications, excludes enumerated sockets and does not claim atomic consistency or Android restore compatibility. Installed APKs and shared media are outside its scope. A nonzero remote tar result produces an explicitly incomplete archive and a nonzero exit. Archive and manifest publication uses separate renames: after interruption inspect both final and temporary files rather than inferring completion from an archive filename alone.

Validation: Python3.9 syntax; actual SSH app/root status; two screenshot captures; remote Escape event; real PNG decoding; truncated PNG, malformed compressed data, invalid scanline filters and unsupported literal-percent input rejection. The original live archive was fully read back but conservatively marked incomplete after four socket warnings. Revised backup transfer remains blocked by Mac free space, and no restore was attempted. Two CLI code-review passes addressed findings; the final independent review found no reproducible blocker.

A second live archive was also created and verified on the device with four explicit socket exclusions (129,679,217bytes). It remains on-device because the Mac reserve blocks transfer. See the handoff for the exact path and limitations. The SSH credential and recovery notes are saved as a native SSH Key item in the owner’s private 1Password vault.

## Boot startup

`20-superbox-ssh` is the installed Termux:Boot entry point. It depends on the already-configured private `~/start-local-access`, installed `flock` and `timeout`, and the Termux app environment. It is not a root init script and must run as the Termux app UID. See the [verified boot handoff](../device-access.md#automatic-startup--installed-and-reboot-verified) for installation provenance, timing, power settings and rollback. A real reboot returned authenticated SSH without opening Termux; the SuperBOX launcher remained foreground. Do not put disabled scripts inside `~/.termux/boot/`, because the add-on may still process them there.
