#!/usr/bin/env python3
"""Wait for the tagged commit's main-branch CI, without waiting on this release."""

import argparse
import json
import subprocess
import sys
import time


REQUIRED_JOBS = (
    "CI gate", "PHPUnit", "Composer and PHPCS", "WordPress runtime smoke",
    "Release ZIP smoke test", "Release ZIP install + upgrade", "Plugin structure",
    "Dangerous-pattern grep", "PHP 7.4 syntax", "WP 5.6 ", "Official Plugin Check",
)


def api_pages(endpoint):
    result = subprocess.run(
        ["gh", "api", "--paginate", "--slurp", endpoint],
        check=True, capture_output=True, text=True,
    )
    return json.loads(result.stdout)


def inspect_ci(repository, sha):
    pages = api_pages(
        f"repos/{repository}/actions/workflows/ci.yml/runs"
        f"?head_sha={sha}&branch=main&event=push&per_page=100"
    )
    runs = [run for page in pages for run in page["workflow_runs"]
            if run["head_sha"] == sha and run["head_branch"] == "main"
            and run["event"] == "push"]
    if not runs:
        return False, "The main CI run has not appeared yet."
    run = max(runs, key=lambda item: (item["run_number"], item["run_attempt"]))
    if run["status"] != "completed":
        return False, f"CI run {run['id']} is {run['status']}."
    if run["conclusion"] != "success":
        raise RuntimeError(f"CI run {run['id']} finished with {run['conclusion']}.")

    pages = api_pages(f"repos/{repository}/actions/runs/{run['id']}/jobs?filter=latest&per_page=100")
    jobs = [job for page in pages for job in page["jobs"]]
    failed = [f"{job['name']} ({job.get('conclusion') or job['status']})" for job in jobs
              if job["status"] != "completed" or job["conclusion"] != "success"]
    missing = [prefix for prefix in REQUIRED_JOBS
               if not any(job["name"].startswith(prefix) for job in jobs)]
    if failed or missing:
        raise RuntimeError(f"Unsuccessful CI jobs: {failed}; missing required jobs: {missing}.")
    return True, f"CI run {run['id']}: all {len(jobs)} jobs passed for {sha}."


def wait_for_ci(repository, sha, timeout, poll):
    deadline = time.monotonic() + timeout
    while True:
        ready, message = inspect_ci(repository, sha)
        print(message, flush=True)
        if ready:
            return
        remaining = deadline - time.monotonic()
        if remaining <= 0:
            raise RuntimeError(f"Timed out after {timeout}s waiting for CI for {sha}.")
        time.sleep(min(poll, remaining))


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("repository")
    parser.add_argument("sha")
    parser.add_argument("--timeout", type=int, default=1200)
    parser.add_argument("--poll", type=int, default=30)
    args = parser.parse_args()
    if args.timeout <= 0 or args.poll <= 0:
        parser.error("timeout and poll must be positive seconds")
    try:
        wait_for_ci(args.repository, args.sha, args.timeout, args.poll)
    except (RuntimeError, subprocess.CalledProcessError, ValueError, KeyError) as error:
        print(f"Release CI gate failed: {error}", file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main())
