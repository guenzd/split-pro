#!/usr/bin/env python3
"""Recreate the local WordPress E2E container on the current stable core."""

import json
import subprocess
import sys
import time
from pathlib import Path
from urllib.request import urlopen

ROOT = Path(__file__).resolve().parents[2]
PLUGIN = ROOT / "wordpress-port" / "splitpro"
CONTAINER = "splitpro-wp-maria-phase1"
DATABASE = "splitpro-maria-phase1"
IMAGE = "docker.io/library/wordpress:7.2-php8.3-apache"


def run(*args: str, check: bool = True) -> subprocess.CompletedProcess[str]:
    return subprocess.run(args, check=check, text=True, capture_output=True)


def main() -> None:
    action = sys.argv[1] if len(sys.argv) > 1 else "up"
    if action not in {"up", "down"}:
        raise SystemExit("Usage: apple-container-wp.py up|down")
    if action == "down":
        run("container", "delete", "--force", CONTAINER, check=False)
        return

    database = json.loads(run("container", "inspect", DATABASE).stdout)[0]
    database_ip = database["networks"][0]["ipv4Address"].split("/")[0]
    run("container", "delete", "--force", CONTAINER, check=False)
    result = run(
        "container",
        "run",
        "--detach",
        "--name",
        CONTAINER,
        "--platform",
        "linux/arm64/v8",
        "--publish",
        "127.0.0.1:8087:80",
        "--mount",
        f"type=bind,source={PLUGIN},target=/var/www/html/wp-content/plugins/splitpro",
        "--env",
        f"WORDPRESS_DB_HOST={database_ip}:3306",
        "--env",
        "WORDPRESS_DB_NAME=splitpro_wp",
        "--env",
        "WORDPRESS_DB_USER=root",
        "--env",
        "WORDPRESS_DB_PASSWORD=test",
        IMAGE,
        "apache2-foreground",
    )
    print(result.stdout.strip())
    for _ in range(90):
        try:
            with urlopen("http://127.0.0.1:8087/?splitpro_app=1", timeout=2) as response:
                if response.status == 200:
                    print("PASS: WordPress 7.2 E2E container is ready at http://127.0.0.1:8087/")
                    return
        except Exception:
            time.sleep(1)
    logs = run("container", "logs", CONTAINER, check=False).stdout
    raise RuntimeError(f"WordPress 7.2 E2E container did not become ready.\n{logs}")


if __name__ == "__main__":
    main()
