"""bin/ci-local.sh stays in parity with .github/workflows/ci.yml (QA-36, R59QA-02)."""

from pathlib import Path
import os
import re
import shlex
import shutil
import subprocess
import tempfile
import unittest

import yaml


ROOT = Path(__file__).resolve().parents[2]
SCRIPT = ROOT / "bin/ci-local.sh"
# Jobs that need MySQL/WordPress services; RELEASE_CHECKLIST.md covers them.
SERVICE_JOBS = {
    "plugin-check", "zip-install-upgrade", "wordpress-runtime",
    "wordpress-version-compat", "multisite-activation", "admin-a11y",
    "admin-snapshots",
}


def listed_gates():
    out = subprocess.run(["bash", str(SCRIPT), "--list"], text=True, capture_output=True, check=True).stdout
    return [line.split() for line in out.splitlines() if line.strip()]


# Commands in service-free jobs that no local gate repeats as written:
# (job, step, command prefix; "" is the whole step) -> why.
EXEMPT = {
    ("php-lint", "PHP -l on every PHP file", ""): "the php-lint gate runs composer lint on the same files",
    ("coding-standards", "Translation template is current", "curl "): "uses the installed WP-CLI, SKIP without the pinned version",
    ("coding-standards", "Translation template is current", "chmod "): "belongs to the WP-CLI download",
    ("structure", "Verify advertised WordPress compatibility", "python3 -m pip install"): "SKIP without PyYAML",
    ("assets", "Install SVG tools", ""): "runner setup; SKIP without the tools",
    ("package-smoke", "Install packaging tools", ""): "runner setup",
    ("package-smoke", "Reproducible ZIP", "find . -path ./.git -prune"): "the gate touches tracked files only",
    ("package-smoke", "Reproducible ZIP", "sha256sum "): "only prints the checksum",
}
# Shell plumbing that checks nothing by itself.
PLUMBING = {"set", "shopt", "echo", "exit", "return", "mkdir", "rm", "true", "fi", "done", "{", "}"}
KEYWORDS = {"if", "then", "else", "do", "while", "!", "{"}


def shell_commands(script):
    """Split a script into simple commands, spelled the same for ci.yml and ci-local.sh."""
    script = re.sub(r"(?m)^\s*#.*$", "", script).replace("\\\n", " ")
    script = re.sub(r"\d?>&\d|\d?>\s*/dev/null", "", script)
    lexer = shlex.shlex(script, posix=True, punctuation_chars=";&|()\n")
    lexer.whitespace = " \t\r"
    lexer.whitespace_split = True
    lexer.commenters = ""
    commands, words = [], []
    for token in [*lexer, "\n"]:
        if token.strip(";&|()\n"):
            words.append(re.sub(r"(/tmp|\$LOG_DIR)/(asc-)?", "SCRATCH/", token))
            continue
        while words and words[0] in KEYWORDS:
            words.pop(0)
        while len(words) > 1 and re.match(r"[A-Za-z_]\w*=", words[0]):
            words.pop(0)
        if words and words[0] == "bash":
            words.pop(0)
        if words and words[0] == "python":
            words[0] = "python3"
        if words and words[0] not in PLUMBING:
            commands.append(" ".join(words))
        words = []
    return commands


def ci_commands():
    jobs = yaml.safe_load((ROOT / ".github/workflows/ci.yml").read_text())["jobs"]
    return [
        (job, step.get("name", ""), command)
        for job, spec in jobs.items() if job not in SERVICE_JOBS | {"ci-gate"}
        for step in spec["steps"]
        for command in shell_commands(step.get("run", ""))
    ]


def local_commands():
    function = re.search(r"(?ms)^run_gate\(\) \{\n(.*?)^\}", SCRIPT.read_text()).group(1)
    bodies = dict(re.findall(r"(?ms)^\t\t([a-z0-9-]+)\)(.*?);;$", function))
    return {command for row in listed_gates() for command in shell_commands(bodies[row[0]])}


class CiLocalTest(unittest.TestCase):
    def test_every_service_free_ci_job_has_a_local_gate(self):
        jobs = set(yaml.safe_load((ROOT / ".github/workflows/ci.yml").read_text())["jobs"]) - {"ci-gate"}
        self.assertTrue(SERVICE_JOBS <= jobs, "service job list is stale")
        local = {row[1] for row in listed_gates()}
        self.assertEqual(jobs - SERVICE_JOBS, local)

    def test_gates_run_the_same_commands_as_ci(self):
        local = local_commands()
        used = set()
        for job, step, command in ci_commands():
            exemption = next((key for key in EXEMPT if key[:2] == (job, step) and command.startswith(key[2])), None)
            if exemption:
                used.add(exemption)
                continue
            with self.subTest(job=job, step=step):
                self.assertIn(command, local, "no bin/ci-local.sh gate runs this ci.yml command")
        self.assertEqual(set(EXEMPT), used, "stale exemption")

    def test_command_parser_sees_through_shell_syntax(self):
        self.assertEqual(
            ["node --check a.js", "for f in a b", "test -f $f", "bin/x.sh --check", "tee SCRATCH/out.txt"],
            shell_commands(
                "set -e\n# node --check commented.js\nnode --check a.js\nfor f in \\\n  a \\\n  b ; do\n"
                '  test -f "$f" || { echo "missing"; exit 1; }\ndone\n'
                "WP_BIN=/tmp/wp bash bin/x.sh --check 2>&1 | tee /tmp/asc-out.txt\n"
            ),
        )

    def test_pot_gate_uses_the_wp_cli_version_ci_downloads(self):
        pinned = re.search(r"wp-cli-([0-9.]+)\.phar", (ROOT / ".github/workflows/ci.yml").read_text()).group(1)
        self.assertIn("WP_CLI_VERSION='%s'" % pinned, SCRIPT.read_text())

    def test_failing_gate_fails_the_run_and_stops(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            (root / "bin").mkdir()
            shutil.copy2(SCRIPT, root / "bin/ci-local.sh")
            (root / "bin/check-includes.sh").write_text("#!/usr/bin/env bash\necho broken >&2\nexit 1\n")
            (root / "bin/check-version.sh").write_text("#!/usr/bin/env bash\nexit 0\n")
            result = subprocess.run(
                ["bash", str(root / "bin/ci-local.sh"), "--only", "check-includes", "--only", "check-version"],
                text=True, capture_output=True,
            )
        self.assertEqual(1, result.returncode, result.stdout)
        self.assertRegex(result.stdout, r"FAIL\s+check-includes")
        self.assertRegex(result.stdout, r"SKIP\s+check-version\s+\S+\s+earlier gate failed")
        self.assertIn("Local CI: FAILED", result.stdout)

    def test_unknown_gate_is_rejected(self):
        result = subprocess.run(["bash", str(SCRIPT), "--only", "nope"], text=True, capture_output=True)
        self.assertEqual(2, result.returncode)


class CiLocalGateTest(unittest.TestCase):
    """Runs single gates in a scratch tree with only the stub tools given."""

    TOOLS = ("bash", "cat", "cmp", "cp", "date", "dirname", "git", "grep", "mkdir", "rm", "sed",
             "tail", "tee", "touch", "xargs")

    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name) / "repo"
        self.tools = Path(temp.name) / "tools"
        self.tools.mkdir()
        self.write("bin/ci-local.sh", SCRIPT.read_text())
        for tool in self.TOOLS:
            (self.tools / tool).symlink_to(shutil.which(tool))

    def write(self, name, text=""):
        target = self.root / name
        target.parent.mkdir(parents=True, exist_ok=True)
        target.write_text(text)
        target.chmod(0o755)

    def stub(self, name, body):
        (self.tools / name).write_text("#!/bin/sh\n" + body + "\n")
        (self.tools / name).chmod(0o755)

    def git(self, *args):
        subprocess.run(["git", "-C", str(self.root), *args], check=True, capture_output=True)

    def assert_gate(self, status, gate):
        env = {key: value for key, value in os.environ.items() if key != "WP_BIN" and not key.startswith("GIT_")}
        result = subprocess.run(
            [str(self.tools / "bash"), str(self.root / "bin/ci-local.sh"), "--only", gate],
            text=True, capture_output=True, env={**env, "PATH": str(self.tools)},
        )
        self.assertRegex(result.stdout, r"(?m)^%s\s+%s\s" % (status, gate), result.stderr)
        self.assertEqual(1 if status == "FAIL" else 0, result.returncode)

    def test_missing_tools_are_reported_as_skip(self):
        for gate in ("admin-js", "svg-markup", "svg-render", "pot", "dev-site-config"):
            with self.subTest(gate=gate):
                self.assert_gate("SKIP", gate)

    def test_pot_gate_needs_the_pinned_wp_cli(self):
        self.write("bin/make-pot.sh", "exit 1\n")
        self.stub("wp", "echo WP-CLI 2.11.0")
        self.assert_gate("SKIP", "pot")
        self.stub("wp", "echo WP-CLI 2.12.0")
        self.assert_gate("FAIL", "pot")

    def test_admin_js_gate_fails_on_any_failing_command(self):
        self.stub("node", "exit 0")
        self.assert_gate("FAIL", "admin-js")  # No tests/js/*.test.mjs: the glob must not pass.
        self.write("tests/js/one.test.mjs")
        self.assert_gate("PASS", "admin-js")
        for argument in ("assets/admin.js", "tests/a11y/admin-a11y.mjs", "tests/a11y/axe-rules.mjs",
                         "bin/dev-site/admin-audit.cjs", "tests/js/one.test.mjs"):
            with self.subTest(argument=argument):
                self.stub("node", '[ "$2" != "%s" ]' % argument)
                self.assert_gate("FAIL", "admin-js")

    def test_svg_render_gate_fails_on_any_failing_command(self):
        render = 'for out; do :; done\n%s\necho png > "$out"'
        self.stub("rsvg-convert", render % ":")
        self.assert_gate("PASS", "svg-render")
        for image in ("mark", "logo", "banner"):
            with self.subTest(image=image):
                self.stub("rsvg-convert", render % ('case "$out" in */%s.png) exit 1 ;; esac' % image))
                self.assert_gate("FAIL", "svg-render")

    def test_required_files_gate_fails_on_a_missing_file(self):
        step = next(c for j, s, c in ci_commands() if s == "Required files exist" and c.startswith("for "))
        files = step.split()[3:]
        for name in files:
            self.write(name)
        self.assert_gate("PASS", "required-files")
        (self.root / files[0]).unlink()
        self.assert_gate("FAIL", "required-files")

    def test_forbidden_files_gate_fails_on_a_tracked_match(self):
        self.git("init", "-q")
        self.assert_gate("PASS", "forbidden-files")
        self.write("vendor/autoload.php")
        self.git("add", "-f", "vendor/autoload.php")
        self.assert_gate("FAIL", "forbidden-files")

    def test_check_version_gate_needs_the_plugin_name_header(self):
        self.write("bin/check-version.sh", "exit 0\n")
        self.write("ai-site-connector.php", " * Plugin Name: Other\n")
        self.assert_gate("FAIL", "check-version")
        self.write("ai-site-connector.php", " * Plugin Name: AI Site Connector\n")
        self.assert_gate("PASS", "check-version")

    def test_reproducible_zip_gate_compares_two_builds(self):
        build = "#!/bin/sh\n%s\necho out.zip\n"
        self.write("source.txt")
        self.git("init", "-q")
        self.git("add", "source.txt")
        self.write("bin/build-release-zip.sh", build % "echo same > out.zip")
        self.assert_gate("PASS", "reproducible-zip")
        # Content that depends on file times: the gate must touch the sources.
        os.utime(self.root / "source.txt", (1, 1))
        self.write("bin/build-release-zip.sh", build % (
            "touch -t 200001010000 ref\nif [ source.txt -nt ref ]; then echo new; else echo old; fi > out.zip"))
        self.assert_gate("FAIL", "reproducible-zip")


if __name__ == "__main__":
    unittest.main()
