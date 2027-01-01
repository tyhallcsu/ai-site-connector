# Release checklist

How to cut a release of AI Site Connector. The tag-triggered
`.github/workflows/release-zip.yml` is the **only** publisher — never run
`gh release create` for the same tag.

## 1. Release-prep PR

On a branch from current `main`:

- [ ] Bump **all** version fields to `X.Y.Z`:
  1. `ai-site-connector.php` header `Version:`
  2. `ai-site-connector.php` `define( 'AI_SITE_CONNECTOR_VERSION', 'X.Y.Z' )`
  3. `readme.txt` `Stable tag:` and a `= X.Y.Z =` entry under `== Changelog ==`
     and `== Upgrade Notice ==`. Keep only the five newest entries in each
     section (ZIP-BUDGET round 2): delete the oldest, never edit CHANGELOG.md.
  4. `examples/mcp-server/package.json` `"version"`
- [ ] `CHANGELOG.md`: rename `## [Unreleased]` to `## [X.Y.Z] - YYYY-MM-DD`
      (no `v` prefix — the workflow matches this exact form) and start a new
      empty `## [Unreleased]`.
- [ ] `bin/check-version.sh --release --expect X.Y.Z` passes.
- [ ] `bin/ci-local.sh` passes. It runs the checks of every CI job that
      needs no database or running Docker daemon (composer validate/audit,
      lint, PHPCS, PHPStan, PHPUnit, coverage floors, feature reference,
      translation template, structure checks, SVG and admin JavaScript checks,
      MCP bridge test and audit, security grep, CI timeouts, package smoke,
      reproducible ZIP) on your one PHP version and prints a PASS/FAIL/SKIP
      table. A SKIP row (no pcov, npm, node, PyYAML, WP-CLI 2.12.0, xmllint,
      rsvg-convert or `docker compose`; `--offline`) did not run: run it
      elsewhere or note it in the PR. `--list` shows the gates, `--only NAME`
      reruns one, `--keep-going` runs all after a failure. Logs are in
      `.tmp/ci-local/`. `tests/ci/test_ci_local.py` fails if a CI job or
      a command in one of its steps has no local gate; deliberate differences
      are listed there with a reason.
- [ ] Service-backed gates `bin/ci-local.sh` does not cover (see `handoff.md`
      for the disposable MySQL container):
  - `tests/runtime-smoke.sh` (includes the `tests/integration` suite)
  - `bash tests/admin-snapshot.sh --install` (admin HTML snapshots; CI runs it
    too)
  - `tests/zip-upgrade-smoke.sh "$(bin/build-release-zip.sh | tail -n1)"`
    — clean install of the ZIP, then upgrade from the previous release ZIP.
- [ ] Open the PR, wait for CI, merge (squash).

## 2. Tag the merged commit

```bash
git fetch origin
git log -1 --format='%H %s' origin/main        # confirm this is the release-prep merge
gh api repos/tyhallcsu/ai-site-connector/commits/$(git rev-parse origin/main)/check-runs \
  --jq '.check_runs[] | "\(.name)\t\(.conclusion)"'   # all required checks: success
git tag -a vX.Y.Z -m "vX.Y.Z" origin/main
git push origin vX.Y.Z
```

Tag a resolved SHA on `main`, never a feature branch. Pre-releases use a
hyphenated tag (`vX.Y.Z-rc.1`) and are published with `prerelease: true`;
the plugin's updater only offers them when the prerelease channel is enabled.
The updater reads the newest 20 releases, skips drafts, pre-releases (unless
opted in) and withdrawn releases, and offers the highest remaining version.
Sites can hold back with `AI_SITE_CONNECTOR_UPDATE_PIN` (a version line) and
`AI_SITE_CONNECTOR_UPDATE_MIN_AGE_HOURS` (a soak window).

The workflow then refuses to publish unless: version fields equal the tag,
the tag is on `main`, the required CI checks succeeded for that SHA, and no
release exists yet for the tag. It builds the ZIP, re-runs the package smoke,
attaches `ai-site-connector-vX.Y.Z.zip` + `.zip.sha256` and the
WordPress.org variant `ai-site-connector-wporg-vX.Y.Z.zip` + `.zip.sha256`
(no self-updater), and uses the CHANGELOG section as the release body.
The updater installs only `ai-site-connector-vX.Y.Z.zip`, and only when it
matches its published `.sha256`; a release without that checksum is never
installed.

### Release signing (OPS-01)

When the repository secret `ASC_RELEASE_SIGNING_KEY` holds an Ed25519
private key (PEM), the workflow also attaches
`ai-site-connector-vX.Y.Z.zip.sig`: a hex Ed25519 signature over the ZIP
bytes. The updater checks it only against the public keys pinned in
`AI_Site_Connector_Updater::SIGNING_KEYS`; while that list is empty, sites
install on the SHA-256 checksum alone. Once a key is pinned, sites running
that version refuse any later package without a valid signature, and the
workflow refuses to publish without a matching secret.

Create and pin a key (offline machine; keep the private key in a password
manager, never in the repository):

```bash
openssl genpkey -algorithm ed25519 -out asc-release-signing.pem
openssl pkey -in asc-release-signing.pem -pubout -outform DER | tail -c 32 | od -An -v -tx1 | tr -d ' \n'   # public key (hex)
gh secret set ASC_RELEASE_SIGNING_KEY -R tyhallcsu/ai-site-connector < asc-release-signing.pem
```

Then add the hex public key to `SIGNING_KEYS` in a normal PR and release
it. To rotate, pin the new key beside the old one, release, switch the
secret, release again, and only then drop the old key. Losing the private
key with no second key pinned means sites on a pinned version can no longer
update in place: they need a manual install (docs/RECOVERY.md).

Verify a published signature:

```bash
printf '%s' "<hex public key>" | xxd -r -p > pub.raw
# Wrap the raw key as SubjectPublicKeyInfo DER for openssl:
( printf '\x30\x2a\x30\x05\x06\x03\x2b\x65\x70\x03\x21\x00'; cat pub.raw ) > pub.der
xxd -r -p ai-site-connector-vX.Y.Z.zip.sig > sig.bin
openssl pkeyutl -verify -rawin -pubin -keyform DER -inkey pub.der -in ai-site-connector-vX.Y.Z.zip -sigfile sig.bin
```

### Build provenance (R5UX-18)

Every tagged release also gets a GitHub build-provenance attestation
(SLSA v1, signed through Sigstore with the release workflow's OIDC
identity) for both ZIPs. It needs no secret and does not depend on the
Ed25519 key above. The `Published release verification` job checks it after
publishing. Anyone can verify a downloaded ZIP with the GitHub CLI
(2.68 or later for `--source-ref`; prefer the current release, which carries
the latest attestation-verification fixes):

```bash
gh attestation verify ai-site-connector-vX.Y.Z.zip \
  --repo tyhallcsu/ai-site-connector \
  --signer-workflow tyhallcsu/ai-site-connector/.github/workflows/release-zip.yml \
  --source-ref refs/tags/vX.Y.Z --deny-self-hosted-runners
gh attestation verify ai-site-connector-wporg-vX.Y.Z.zip \
  --repo tyhallcsu/ai-site-connector \
  --signer-workflow tyhallcsu/ai-site-connector/.github/workflows/release-zip.yml \
  --source-ref refs/tags/vX.Y.Z --deny-self-hosted-runners
```

A pass proves the bytes were built by `release-zip.yml` in this repository
from tag `vX.Y.Z` on a GitHub-hosted runner. Add `--format json` to see the
source commit. Releases before the first one built with this step have no
attestation; verify those with the `.sha256` only. Without the GitHub CLI,
fetch the bundle from
`https://api.github.com/repos/tyhallcsu/ai-site-connector/attestations/sha256:<digest>`
and check it with `cosign verify-blob-attestation` or the Sigstore tools.

## 3. Verify the published release

```bash
gh run watch -R tyhallcsu/ai-site-connector $(gh run list -R tyhallcsu/ai-site-connector --workflow release-zip.yml --limit 1 --json databaseId --jq '.[0].databaseId')
gh release view vX.Y.Z -R tyhallcsu/ai-site-connector --json isPrerelease,isDraft,assets
gh release download vX.Y.Z -R tyhallcsu/ai-site-connector -D /tmp/asc-vX.Y.Z
cd /tmp/asc-vX.Y.Z && shasum -a 256 -c ai-site-connector-vX.Y.Z.zip.sha256 ai-site-connector-wporg-vX.Y.Z.zip.sha256
gh attestation verify ai-site-connector-vX.Y.Z.zip --repo tyhallcsu/ai-site-connector --source-ref refs/tags/vX.Y.Z
gh attestation verify ai-site-connector-wporg-vX.Y.Z.zip --repo tyhallcsu/ai-site-connector --source-ref refs/tags/vX.Y.Z
unzip -p ai-site-connector-vX.Y.Z.zip ai-site-connector/ai-site-connector.php | grep -E 'Version:|AI_SITE_CONNECTOR_VERSION'
```

- [ ] Status (stable / prerelease) is as intended; exactly two ZIPs (release
      and `-wporg-`), each with its checksum, plus the translation template
      `ai-site-connector-vX.Y.Z.pot` (ZIP-BUDGET: the POT is not in the ZIPs).
- [ ] Each downloaded ZIP matches its checksum and embeds `X.Y.Z`.
- [ ] Each ZIP passes `gh attestation verify` (build provenance, R5UX-18).
- [ ] Rebuilding the tag gives the same bytes. Builds are reproducible
      since 0.13.0, so this check must match:
      `mkdir /tmp/asc-src && git archive vX.Y.Z | tar -x -C /tmp/asc-src && /tmp/asc-src/bin/build-release-zip.sh`,
      then `shasum -a 256` the result. It must equal the published `.sha256`.
      The build recompresses with `advzip` from advancecomp 2.5 (ZIP-BUDGET
      round 2), the version the release workflow gets from Ubuntu 24.04.
      Other versions (Homebrew ships 2.6) write different bytes, so the build
      never uses them: it builds a 2.5 `advzip` once from the sha256-pinned
      upstream tarball into `~/.cache/ai-site-connector/tools` (needs curl,
      make and a C/C++ compiler). Set `ASC_REQUIRE_ADVZIP=1` so a missing
      tool fails instead of building a larger, different ZIP.
- [ ] Record tag, source SHA, release URL and checksum in
      `docs/development/WORK_LOG.md` and `handoff.md`.
- [ ] Comment on the issues shipped in the release.

Never force-move a published tag or replace a release asset with different
code. If something is wrong, ship `X.Y.(Z+1)`.

## 4. Withdraw ("yank") a broken release

Use this when a published release breaks sites. It stops the release from
spreading and tells the sites already running it. It never deletes the tag
or its assets: sites and agencies may still need the files to diagnose or
roll back.

1. **Stop the spread.** Add this line to the release notes on GitHub
   (Releases → vX.Y.Z → Edit), keeping the rest of the notes:

   ```
   ai-site-connector: withdrawn <one-line reason>
   ```

   or from a terminal:

   ```bash
   gh release view vX.Y.Z -R tyhallcsu/ai-site-connector --json body --jq .body > /tmp/notes.md
   printf '\n\nai-site-connector: withdrawn <one-line reason>\n' >> /tmp/notes.md
   gh release edit vX.Y.Z -R tyhallcsu/ai-site-connector --notes-file /tmp/notes.md
   ```

   Sites pick this up at their next check (at most 6 hours, or at once
   with **Check for updates now**). From then on the updater never offers
   vX.Y.Z and offers the highest release that is not withdrawn instead.
   Do **not** turn the release into a draft or delete it: a draft disappears
   from the API, so the sites running it would never learn it was withdrawn.
   The line may also be wrapped in an HTML comment
   (`<!-- ai-site-connector: withdrawn <reason> -->`) to hide it from the
   rendered notes.
2. **Tell the sites running it.** Those sites show "Withdrawn by the
   maintainer" with the reason on the Updates card and the Installed
   Plugins row, pointing the operator to update or roll back.
3. **Fix forward.** Ship `X.Y.(Z+1)` with the fix (or a revert) through the
   normal release-prep PR. Sites on the withdrawn version receive it as an
   ordinary update. The updater never offers a downgrade on its own; until
   the fix ships, operators roll back with the **Rollback** button or the
   out-of-band steps in [`docs/RECOVERY.md`](RECOVERY.md).
4. Record the withdrawal, its reason and the fix release in
   `docs/development/WORK_LOG.md`, `handoff.md` and `CHANGELOG.md`, and
   comment on the related issues.

To un-withdraw a release, delete the line from its notes.

Publishing a release does not install it anywhere; updating live sites is a
separate, explicitly authorised step.
