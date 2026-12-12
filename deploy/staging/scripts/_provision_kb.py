#!/usr/bin/env python3
"""First-time provision of the KB service on spot-staging. Prints no secrets."""
from __future__ import annotations

import sys
import time
from pathlib import Path

import paramiko

SECRETS = Path(__file__).resolve().parents[1] / ".vps-secrets.env"
VPS_HOST = "82.29.178.160"
KB_REPO = "https://github.com/MakiOmar/GSPOT-KB.git"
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
        print(text[-8000:], flush=True)
    print(f"EXIT:{code}", flush=True)
    return code, text


def main() -> int:
    secrets = load_secrets(SECRETS)
    pw = secrets.get("VPS_ROOT_PASSWORD")
    if not pw:
        print("VPS_ROOT_PASSWORD missing", file=sys.stderr)
        return 1

    c = paramiko.SSHClient()
    c.set_missing_host_key_policy(paramiko.AutoAddPolicy())
    c.connect(
        VPS_HOST,
        username="root",
        password=pw,
        timeout=60,
        allow_agent=False,
        look_for_keys=False,
        banner_timeout=60,
    )

    steps: list[tuple[str, int]] = [
        (
            f"""
set -euo pipefail
cd {STAGING}
# Compose-level domain + DB name (idempotent)
grep -q '^KB_DOMAIN=' .env || echo 'KB_DOMAIN=kb.gamesspoteg.com' >> .env
grep -q '^KB_DB_NAME=' .env || echo 'KB_DB_NAME=kb_live' >> .env
# Ensure values are correct if keys already existed empty
sed -i 's|^KB_DOMAIN=.*|KB_DOMAIN=kb.gamesspoteg.com|' .env
sed -i 's|^KB_DB_NAME=.*|KB_DB_NAME=kb_live|' .env
grep -E '^(KB_DOMAIN|KB_DB_NAME)=' .env
""",
            60,
        ),
        (
            f"""
set -euo pipefail
cd {STAGING}
set -a; source ./.env; set +a
docker compose exec -T mysql mysql -uroot -p"$MYSQL_ROOT_PASSWORD" -e "
CREATE DATABASE IF NOT EXISTS kb_live CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
GRANT ALL PRIVILEGES ON kb_live.* TO 'spot_stg'@'172.%';
FLUSH PRIVILEGES;
SHOW DATABASES LIKE 'kb_live';
"
""",
            120,
        ),
        (
            f"""
set -euo pipefail
cd {STAGING}
git config --global --add safe.directory {STAGING}/pos || true
git config --global --add safe.directory {STAGING}/kb || true
git -C pos pull --ff-only
if [ ! -d kb/.git ]; then
  git clone {KB_REPO} kb
else
  git -C kb pull --ff-only
fi
git -C kb rev-parse --short HEAD
mkdir -p data/kb_storage data/dumps
# Keep git metadata root-owned so subsequent pulls work; only storage is writable by the app.
chown -R spotftp:www-data data/kb_storage 2>/dev/null || true
chown -R www-data:www-data data/kb_storage 2>/dev/null || true
""",
            300,
        ),
        (
            f"""
set -euo pipefail
cd {STAGING}
cp pos/deploy/staging/docker-compose.yml .
cp -r pos/deploy/staging/traefik .
cp pos/deploy/staging/kb/Dockerfile pos/deploy/staging/kb/.dockerignore kb/
cp pos/deploy/staging/scripts/configure-kb-env.sh scripts/
chmod +x scripts/configure-kb-env.sh
bash scripts/configure-kb-env.sh
# Do not print .env; only confirm keys exist
grep -E '^(APP_URL|DB_DATABASE|DB_HOST|CACHE_STORE|POS_BASE_URL|ACCOUNTS_BASE_URL|KB_AI_ENABLED)=' kb/.env
test -n "$(grep -E '^APP_KEY=base64:' kb/.env)" && echo APP_KEY_OK
""",
            180,
        ),
        (
            f"""
set -euo pipefail
cd {STAGING}
docker compose build kb
""",
            1200,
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
# Wait for healthy / started
for i in 1 2 3 4 5 6 7 8 9 10; do
  st=$(docker compose ps kb --format '{{{{.Status}}}}' 2>/dev/null || true)
  echo "status=$st"
  echo "$st" | grep -qi 'up' && break
  sleep 3
done
docker compose exec -u www-data kb php artisan migrate --force
docker compose exec -u www-data kb php artisan db:seed --force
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
            c.close()
            return code
        print("---", flush=True)

    # Smoke tests (external + internal)
    time.sleep(5)
    smoke = f"""
set -euo pipefail
cd {STAGING}
echo '=== compose ps kb ==='
docker compose ps kb
echo '=== internal /up ==='
docker compose exec -T kb php -r "echo @file_get_contents('http://127.0.0.1:8080/up') === false ? 'FAIL' : 'OK';"
echo
echo '=== public HTTPS ==='
for url in \
  https://kb.gamesspoteg.com/up \
  https://kb.gamesspoteg.com/agent/login \
  https://kb.gamesspoteg.com/admin/login
do
  code=$(curl -fsS -o /dev/null -w '%{{http_code}}' --max-time 45 "$url" || echo FAIL)
  echo "$code  $url"
done
"""
    code, _ = run(c, smoke, timeout=120)
    c.close()
    return code


if __name__ == "__main__":
    raise SystemExit(main())
