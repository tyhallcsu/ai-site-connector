"""R5UX-18: release ZIPs carry a GitHub build-provenance attestation.

release-zip.yml attests both ZIPs on tag builds (pinned action, OIDC and
attestation permissions on the publishing job only), and the
post-publish job verifies the downloaded assets with gh attestation verify.
"""

from pathlib import Path
import re
import unittest

import yaml


ROOT = Path(__file__).resolve().parents[2]
WORKFLOW = ".github/workflows/release-zip.yml"


def load_workflow():
    data = yaml.safe_load((ROOT / WORKFLOW).read_text())
    # PyYAML (YAML 1.1) parses the bare key "on" as boolean True.
    if True in data and "on" not in data:
        data["on"] = data.pop(True)
    return data


class ReleaseAttestationTest(unittest.TestCase):
    def setUp(self):
        self.workflow = load_workflow()
        self.build = self.workflow["jobs"]["build"]
        self.verify = self.workflow["jobs"]["verify-published"]

    def attest_step(self):
        step = next((s for s in self.build["steps"]
                     if str(s.get("uses", "")).startswith("actions/attest-build-provenance@")), None)
        self.assertIsNotNone(step, "build job must run actions/attest-build-provenance")
        return step

    def test_attest_action_is_pinned_to_a_commit(self):
        uses = self.attest_step()["uses"]
        self.assertRegex(uses, r"@[0-9a-f]{40}$", "pin third-party actions by full commit SHA")

    def test_both_zips_are_subjects_on_tag_builds(self):
        step = self.attest_step()
        self.assertEqual("startsWith(github.ref, 'refs/tags/v')", step.get("if"))
        subjects = str(step["with"]["subject-path"])
        self.assertIn("build/ai-site-connector-v${{ steps.ver.outputs.version }}.zip", subjects)
        self.assertIn("build/wporg/ai-site-connector-wporg-v${{ steps.ver.outputs.version }}.zip", subjects)
        self.assertNotIn(".sha256", subjects)

    def test_attestation_runs_before_publishing(self):
        names = [s.get("name", s.get("uses", "")) for s in self.build["steps"]]
        attest = names.index(self.attest_step().get("name"))
        publish = names.index("Publish GitHub Release")
        self.assertLess(attest, publish)

    def test_only_the_build_job_can_mint_attestations(self):
        self.assertEqual("write", self.build["permissions"].get("id-token"))
        self.assertEqual("write", self.build["permissions"].get("attestations"))
        top = self.workflow.get("permissions", {})
        self.assertNotIn("id-token", top)
        self.assertNotIn("attestations", top)
        self.assertNotEqual("write", self.verify["permissions"].get("id-token"))
        self.assertNotEqual("write", self.verify["permissions"].get("attestations"))

    def test_published_zips_are_verified(self):
        runs = "\n".join(str(s.get("run", "")) for s in self.verify["steps"])
        self.assertIn("gh release download", runs)
        self.assertRegex(runs, r"gh attestation verify [^\n]*--repo \"\$GITHUB_REPOSITORY\"")
        for flag in ("--signer-workflow", "--source-ref \"$GITHUB_REF\"", "--deny-self-hosted-runners"):
            with self.subTest(flag=flag):
                self.assertIn(flag, runs)
        self.assertIn("ai-site-connector-wporg-v${v}.zip", runs)

    def test_runners_stay_pinned(self):
        for name, job in self.workflow["jobs"].items():
            with self.subTest(job=name):
                self.assertEqual("ubuntu-24.04", job["runs-on"])

    def test_verification_is_documented(self):
        doc = (ROOT / "docs/RELEASE_CHECKLIST.md").read_text()
        self.assertRegex(doc, r"gh attestation verify ai-site-connector-vX\.Y\.Z\.zip")
        self.assertRegex(doc, r"gh attestation verify ai-site-connector-wporg-vX\.Y\.Z\.zip")
        self.assertTrue(re.search(r"--signer-workflow tyhallcsu/ai-site-connector/\.github/workflows/release-zip\.yml", doc))


if __name__ == "__main__":
    unittest.main()
