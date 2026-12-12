#!/usr/bin/env python3
"""Resume KB provision after clone (build → up → migrate → smoke). Prints no secrets."""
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
    print(f"$ {cmd[:220]}{'...' if len(cmd) > 220 else ''}", flush=True)
    _, stdout, stderr = c.exec_command(cmd, timeout=timeout, get_pty=True)
    out = stdout.read().decode("utf-8", "replace")
    err = stderr.read().decode("utf-8", "replace")
    code = stdout.channel.recv_exit_status()
    text = (out + ("\n" + err if err.strip() else "")).strip()
    if text:
        print(text[-10000:], flush=True)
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
git config --global --add safe.directory {STAGING}/kb || true
git -C pos pull --ff-only
git -C kb pull --ff-only || true
cp pos/deploy/staging/docker-compose.yml .
cp pos/deploy/staging/kb/Dockerfile pos/deploy/staging/kb/.dockerignore kb/
cp pos/deploy/staging/scripts/configure-kb-env.sh scripts/
chmod +x scripts/configure-kb-env.sh
bash scripts/configure-kb-env.sh
grep -E '^(APP_URL|DB_DATABASE|CACHE_STORE|KB_AI_ENABLED)=' kb/.env
""",
            180,
        ),
        (f"set -euo pipefail; cd {STAGING}; docker compose build kb", 1200),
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
for i in 1 2 3 4 5 6 7 8 9 10 11 12; do
  st=$(docker compose ps kb --format '{{{{.Status}}}}' 2>/dev/null || true)
  echo "status=$st"
  echo "$st" | grep -qi 'up' && break
  sleep 5
done
docker compose exec -u www-data kb php artisan migrate --force
# Seed only when empty (re-runs must not fail on unique emails)
users=$(docker compose exec -T -u www-data kb php artisan tinker --execute='echo \\App\\Models\\User::count();' | tr -d '\\r' | tail -n1)
echo "users=$users"
if [ "$users" = "0" ] || [ -z "$users" ]; then
  docker compose exec -u www-data kb php artisan db:seed --force
fi
docker compose exec -u www-data kb php artisan storage:link --force
docker compose exec -u www-data kb php artisan cache:clear
""",
            300,
        ),
    ]

    for cmd, timeout in steps:
        code, _ = run(c, cmd, timeout=timeout)
        if code != 0:
            print("STOPPED on failure", file=sys.stderr)
            # Dump recent kb logs to help debug
            run(c, f"cd {STAGING}; docker compose logs kb --tail=80 || true", timeout=60)
            c.close()
            return code
        print("---", flush=True)

    time.sleep(8)
    code, _ = run(
        c,
        f"""
set -euo pipefail
cd {STAGING}
docker compose ps kb
echo '=== public HTTPS ==='
for url in \
  https://kb.gamesspoteg.com/up \
  https://kb.gamesspoteg.com/agent/login \
  https://kb.gamesspoteg.com/admin/login
do
  code=$(curl -fsS -o /dev/null -w '%{{http_code}}' --max-time 45 "$url" || echo FAIL)
  echo "$code  $url"
done
""",
        timeout=120,
    )
    c.close()
    return code


if __name__ == "__main__":
    raise SystemExit(main())
