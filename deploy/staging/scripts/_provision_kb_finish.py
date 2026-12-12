#!/usr/bin/env python3
"""Finish KB bring-up: storage dirs, optimize, up, migrate, seed, smoke. Prints no secrets."""
from __future__ import annotations

import sys
import time
from pathlib import Path

import paramiko

SECRETS = Path(__file__).resolve().parents[1] / ".vps-secrets.env"
VPS_HOST = "82.29.178.160"
STAGING = "/opt/spot-staging"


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


def main() -> int:
    secrets = load_secrets(SECRETS)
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
# Host bind replaces image storage/; seed the Laravel tree as www-data (uid 33).
mkdir -p data/kb_storage/{{app/public,framework/{{cache/data,sessions,testing,views}},logs}}
# Match POS storage ownership pattern
if [ -d data/pos_storage ]; then
  ref_uid=$(stat -c %u data/pos_storage)
  ref_gid=$(stat -c %g data/pos_storage)
  echo "pos_storage owner=${{ref_uid}}:${{ref_gid}}"
  chown -R "${{ref_uid}}:${{ref_gid}}" data/kb_storage
else
  chown -R 33:33 data/kb_storage
fi
chmod -R ug+rwX data/kb_storage
ls -la data/kb_storage data/kb_storage/framework data/kb_storage/logs | head -40
""",
            60,
        ),
        (
            f"""
set -euo pipefail
cd {STAGING}
docker compose run --rm --no-deps kb php artisan optimize --except=views
docker compose up -d kb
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
users=$(docker compose exec -T -u www-data kb php artisan tinker --execute='echo \\App\\Models\\User::count();' 2>/dev/null | tr -d '\\r' | tail -n1 || echo 0)
echo "users=$users"
case "$users" in
  ''|0) docker compose exec -u www-data kb php artisan db:seed --force ;;
  *) echo 'seed skipped' ;;
esac
docker compose exec -u www-data kb php artisan storage:link --force
docker compose exec -u www-data kb php artisan cache:clear
""",
            300,
        ),
    ]

    for cmd, timeout in steps:
        code, _ = run(c, cmd, timeout=timeout)
        if code != 0:
            run(c, f"cd {STAGING}; docker compose logs kb --tail=100 || true", timeout=60)
            c.close()
            return code
        print("---", flush=True)

    time.sleep(10)
    code, text = run(
        c,
        f"""
set -euo pipefail
cd {STAGING}
docker compose ps kb
echo '=== public HTTPS ==='
fail=0
for url in \
  https://kb.gamesspoteg.com/up \
  https://kb.gamesspoteg.com/agent/login \
  https://kb.gamesspoteg.com/admin/login
do
  code=$(curl -fsS -o /dev/null -w '%{{http_code}}' --max-time 45 "$url" || echo FAIL)
  echo "$code  $url"
  case "$code" in
    200|302) ;;
    *) fail=1 ;;
  esac
done
exit $fail
""",
        timeout=180,
    )
    c.close()
    return code


if __name__ == "__main__":
    raise SystemExit(main())
