#!/usr/bin/env python3
"""Smoke-test KB from the operator machine + internal VPS checks. Prints no secrets."""
from __future__ import annotations

import json
import ssl
import urllib.error
import urllib.request
from pathlib import Path

import paramiko

SECRETS = Path(__file__).resolve().parents[1] / ".vps-secrets.env"
URLS = [
    "https://kb.gamesspoteg.com/up",
    "https://kb.gamesspoteg.com/agent/login",
    "https://kb.gamesspoteg.com/admin/login",
]


def load_secrets(path: Path) -> dict[str, str]:
    out: dict[str, str] = {}
    for line in path.read_text(encoding="utf-8").splitlines():
        line = line.strip()
        if not line or line.startswith("#") or "=" not in line:
            continue
        k, v = line.split("=", 1)
        out[k.strip()] = v.strip().strip('"').strip("'")
    return out


def check_url(url: str) -> tuple[int | str, str]:
    req = urllib.request.Request(url, method="GET", headers={"User-Agent": "kb-smoke/1.0"})
    ctx = ssl.create_default_context()
    try:
        with urllib.request.urlopen(req, context=ctx, timeout=45) as resp:
            body = resp.read(200).decode("utf-8", "replace")
            return resp.status, body[:80]
    except urllib.error.HTTPError as e:
        return e.code, e.read(120).decode("utf-8", "replace")
    except Exception as e:  # noqa: BLE001
        return "ERR", str(e)


def main() -> int:
    print("=== public (operator machine) ===")
    fail = 0
    for url in URLS:
        code, snippet = check_url(url)
        print(f"{code}  {url}  {snippet!r}")
        if code not in (200, 302):
            fail = 1

    secrets = load_secrets(SECRETS)
    c = paramiko.SSHClient()
    c.set_missing_host_key_policy(paramiko.AutoAddPolicy())
    c.connect(
        "82.29.178.160",
        username="root",
        password=secrets["VPS_ROOT_PASSWORD"],
        timeout=60,
        allow_agent=False,
        look_for_keys=False,
    )
    cmd = r"""
set -e
cd /opt/spot-staging
echo '=== internal container ==='
docker compose exec -T kb php -r "echo file_get_contents('http://127.0.0.1:8080/up'), PHP_EOL;"
docker compose exec -T kb php -r '
$ch=curl_init("http://127.0.0.1:8080/agent/login");
curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>1,CURLOPT_HEADER=>1,CURLOPT_NOBODY=>1,CURLOPT_TIMEOUT=>20]);
$r=curl_exec($ch); echo explode("\r\n", $r)[0] ?? "no-status"; echo PHP_EOL;'
docker compose ps kb --format json | head -c 400; echo
"""
    print("=== VPS internal ===")
    _, stdout, _ = c.exec_command(cmd, timeout=60, get_pty=True)
    print(stdout.read().decode("utf-8", "replace"))
    c.close()
    return fail


if __name__ == "__main__":
    raise SystemExit(main())
