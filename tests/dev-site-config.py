#!/usr/bin/env python3
"""Exercise Compose interpolation and both database clients without a daemon."""
import json
import os
from pathlib import Path
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parent.parent
COMPOSE = ROOT / "bin/dev-site/compose.yml"
CLIENT = ROOT / "bin/dev-site/db-client.sh"


class DevSiteConfigTest(unittest.TestCase):
    def config(self, **overrides):
        env = {key: value for key, value in os.environ.items()
               if not key.startswith(("ASC_DEV_", "COMPOSE_"))}
        # Prove config resolution does not need the engine. Never read .env.
        env.update(DOCKER_HOST="unix:///nonexistent-asc-dev-test.sock", **overrides)
        result = subprocess.run(
            ["docker", "compose", "--env-file", os.devnull, "-f", str(COMPOSE),
             "--profile", "cli", "config", "--format", "json"],
            env=env, check=True, capture_output=True, text=True,
        )
        return json.loads(result.stdout)

    def test_defaults_keep_existing_stack_and_loopback_binding(self):
        config = self.config()
        self.assertEqual("asc-dev", config["name"])
        services = config["services"]
        self.assertEqual("wordpress:7.2-php8.2-apache", services["wordpress"]["image"])
        self.assertEqual("wordpress:cli-php8.2", services["cli"]["image"])
        self.assertEqual("mysql:8.0", services["db"]["image"])
        self.assertEqual("127.0.0.1", services["wordpress"]["ports"][0]["host_ip"])
        self.assertEqual(["CMD", "sh", "/asc-dev-db-client.sh", "ping"],
                         services["db"]["healthcheck"]["test"])
        mounts = services["db"]["volumes"]
        helper = next(mount for mount in mounts if mount["target"] == "/asc-dev-db-client.sh")
        self.assertEqual(str(CLIENT), helper["source"])
        self.assertTrue(helper["read_only"])

    def test_php_overrides_apply_to_web_and_cli(self):
        for wp, php in (("6.1", "7.4"), ("7.1", "8.5")):
            with self.subTest(wp=wp, php=php):
                services = self.config(ASC_DEV_WP=wp, ASC_DEV_PHP=php)["services"]
                self.assertEqual(f"wordpress:{wp}-php{php}-apache", services["wordpress"]["image"])
                self.assertEqual(f"wordpress:cli-php{php}", services["cli"]["image"])

    def test_mariadb_can_use_an_isolated_project_and_port(self):
        config = self.config(ASC_DEV_DB_IMAGE="mariadb:11.4", ASC_DEV_PORT="8791",
                             COMPOSE_PROJECT_NAME="asc-dev-mariadb")
        self.assertEqual("mariadb:11.4", config["services"]["db"]["image"])
        self.assertEqual("asc-dev-mariadb_db", config["volumes"]["db"]["name"])
        self.assertEqual("8791", config["services"]["wordpress"]["ports"][0]["published"])
        for service in ("wordpress", "cli"):
            self.assertEqual("8791", config["services"][service]["environment"]["ASC_DEV_PORT"])

    def test_database_helpers_use_available_clients_and_preserve_exit_status(self):
        arguments = {
            "ping": ["ping", "-h", "127.0.0.1", "-uwordpress", "--silent"],
            "dump": ["--single-transaction", "--no-tablespaces", "-uwordpress", "wordpress"],
            "restore": ["-uwordpress", "wordpress"],
        }
        for clients in (("mysqladmin", "mysqldump", "mysql"),
                        ("mariadb-admin", "mariadb-dump", "mariadb")):
            with tempfile.TemporaryDirectory() as directory:
                for operation, client in zip(arguments, clients):
                    stub = Path(directory) / client
                    stub.write_text("#!/bin/sh\n[ \"$MYSQL_PWD\" = wordpress ] || exit 99\n"
                                    f"printf '%s\\n' '{client}' \"$@\"\n"
                                    "exit \"${ASC_TEST_EXIT:-0}\"\n")
                    stub.chmod(0o755)
                    env = dict(os.environ, PATH=directory)
                    result = subprocess.run(["/bin/sh", str(CLIENT), operation], env=env,
                                            capture_output=True, text=True, check=True)
                    self.assertEqual([client] + arguments[operation], result.stdout.splitlines())
                    env["ASC_TEST_EXIT"] = "7"
                    result = subprocess.run(["/bin/sh", str(CLIENT), operation], env=env,
                                            capture_output=True)
                    self.assertEqual(7, result.returncode)


if __name__ == "__main__":
    unittest.main()
