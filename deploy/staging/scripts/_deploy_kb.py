#!/usr/bin/env python3
"""Deploy KB: backup → git pull → rebuild → migrate → smoke (operator URLs). Prints no secrets."""
from __future__ import annotations

import ssl
import sys
import time
import urllib.error
import urllib.request
from datetime import datetime, timezone
from pathlib import Path

import paramiko

SECRETS = Path(__file__).resolve().parents[1] / ".vps-secrets.env"
VPS_HOST = "82.29.178.160"
STAGING = "/opt/spot-staging"
SMOKE_URLS = [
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


def run(c: paramiko.SSHClient, cmd: str, timeout: int = 600) -> tuple[int, str]:
    print(f"$ {cmd[:240]}{'...' if len(cmd) > 240 else ''}", flush=True)
    _, stdout, stderr = c.exec_command(cmd, timeout=timeout, get_pty=True)
    out = stdout.read().decode("utf-8", "replace")
    err = stderr.read().decode("utf-8", "replace")
    code = stdout.channel.recv_exit_status()
    text = (out + ("\n" + err if err.strip() else "")).strip()
    if text:
        print(text[-12000:], flush=True)
    print(f"EXIT:{code}", flush=True)
    return code, text


def smoke_public() -> int:
    print("=== public smoke (operator) ===", flush=True)
    fail = 0
    ctx = ssl.create_default_context()
    for url in SMOKE_URLS:
        req = urllib.request.Request(url, headers={"User-Agent": "kb-deploy-smoke/1.0"})
        try:
            with urllib.request.urlopen(req, context=ctx, timeout=45) as resp:
                print(f"{resp.status}  {url}", flush=True)
                if resp.status not in (200, 302):
                    fail = 1
        except urllib.error.HTTPError as e:
            print(f"{e.code}  {url}", flush=True)
            if e.code not in (200, 302):
                fail = 1
        except Exception as e:  # noqa: BLE001
            print(f"ERR  {url}  {e}", flush=True)
            fail = 1
    return fail


def main() -> int:
    secrets = load_secrets(SECRETS)
    stamp = datetime.now(timezone.utc).strftime("%Y%m%d-%H%M%S")
    c = paramiko.SSHClient()
    c.set_missing_host_key_policy(paramiko.AutoAddPolicy())
    c.connect(
        VPS_HOST,
        username="root",
        password=secrets["VPS_ROOT_PASSWORD"],
        timeout=60,
        allow_agent=False,
        look_for_keys=False,
    )

    steps: list[tuple[str, int]] = [
        (
            f"""
set -euo pipefail
cd {STAGING}
# Pre-flight DB
docker compose exec -T -u www-data kb php artisan tinker --execute='DB::select("select 1"); echo "db_ok";'
""",
            60,
        ),
        (
            f"""
set -euo pipefail
cd {STAGING}
set -a; source ./.env; set +a
mkdir -p data/dumps
dump="data/dumps/kb-backup-{stamp}.sql.gz"
docker compose exec -T mysql mysqldump -uroot -p"$MYSQL_ROOT_PASSWORD" \\
  --single-transaction --quick --routines --triggers --set-gtid-purged=OFF kb_live \\
  | gzip -c > "$dump"
# Confirm dump looks complete without printing contents
zcat "$dump" | tail -n 1 | grep -q 'Dump completed'
ls -lh "$dump"
""",
            300,
        ),
        (
            f"""
set -euo pipefail
cd {STAGING}
git config --global --add safe.directory {STAGING}/kb || true
git -C kb pull --ff-only
git -C kb rev-parse --short HEAD
cp pos/deploy/staging/kb/Dockerfile pos/deploy/staging/kb/.dockerignore kb/ 2>/dev/null || true
""",
            120,
        ),
        (f"set -euo pipefail; cd {STAGING}; docker compose build kb", 1200),
        (
            f"""
set -euo pipefail
cd {STAGING}
docker compose run --rm --no-deps kb php artisan optimize --except=views
docker compose up -d --no-deps kb
""",
            300,
        ),
        (
            f"""
set -euo pipefail
cd {STAGING}
for i in $(seq 1 20); do
  st=$(docker compose ps kb --format '{{{{.Status}}}}' 2>/dev/null || true)
  echo "status=$st"
  echo "$st" | grep -qiE 'up|healthy' && break
  sleep 3
done
docker compose exec -u www-data kb php artisan migrate --force
docker compose exec -u www-data kb php artisan storage:link --force
docker compose exec -u www-data kb php artisan cache:clear
docker compose ps kb
""",
            180,
        ),
    ]

    for cmd, timeout in steps:
        code, _ = run(c, cmd, timeout=timeout)
        if code != 0:
            run(c, f"cd {STAGING}; docker compose logs kb --tail=80 || true", timeout=60)
            c.close()
            return code
        print("---", flush=True)

    c.close()
    time.sleep(5)
    return smoke_public()


if __name__ == "__main__":
    raise SystemExit(main())
