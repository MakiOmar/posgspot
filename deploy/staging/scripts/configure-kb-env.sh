#!/usr/bin/env bash
# Write /opt/spot-staging/kb/.env for production. Keeps APP_KEY and integration
# secrets when the file already exists; only rewires hosts, DB, Redis, proxies.
# Never prints secret values.
set -euo pipefail
ROOT="${STAGING_ROOT:-/opt/spot-staging}"
cd "$ROOT"
set -a; source ./.env; set +a
: "${MYSQL_APP_PASSWORD:?Set MYSQL_APP_PASSWORD in $ROOT/.env}"

SHOP="${SHOP_DOMAIN:-gamesspoteg.com}"
POS="${POS_DOMAIN:-pos.gamesspoteg.com}"
ACC="${ACCOUNTS_DOMAIN:-accounts.gamesspoteg.com}"
KB="${KB_DOMAIN:-kb.gamesspoteg.com}"
KB_DB="${KB_DB_NAME:-kb_live}"

mkdir -p kb data/kb_storage

CF_IPS="$(curl -fsS https://www.cloudflare.com/ips-v4; echo; curl -fsS https://www.cloudflare.com/ips-v6)"
TRUSTED="10.0.0.0/8,172.16.0.0/12,192.168.0.0/16,$(echo "$CF_IPS" | grep -v '^$' | paste -sd, -)"

set_kv() {
  local file="$1" key="$2" val="$3"
  if grep -q "^${key}=" "$file"; then
    local esc; esc="$(printf '%s' "$val" | sed -e 's/[\/&|]/\\&/g')"
    sed -i "s|^${key}=.*|${key}=${esc}|" "$file"
  else
    printf '%s=%s\n' "$key" "$val" >> "$file"
  fi
}

if [[ ! -f kb/.env ]]; then
  if [[ -f kb/.env.example ]]; then
    install -m 640 kb/.env.example kb/.env
  else
    cat > kb/.env <<'EOF'
APP_NAME="Games Spot KB"
APP_ENV=production
APP_KEY=
APP_DEBUG=false
APP_URL=
APP_LOCALE=ar
APP_FALLBACK_LOCALE=ar
APP_FAKER_LOCALE=ar_EG
APP_MAINTENANCE_DRIVER=file
BCRYPT_ROUNDS=12
LOG_CHANNEL=stack
LOG_STACK=single
LOG_LEVEL=error
DB_CONNECTION=mysql
SESSION_DRIVER=database
SESSION_LIFETIME=120
SESSION_ENCRYPT=false
SESSION_PATH=/
BROADCAST_CONNECTION=log
FILESYSTEM_DISK=local
QUEUE_CONNECTION=database
CACHE_STORE=redis
MAIL_MAILER=log
MAIL_FROM_ADDRESS="kb@gamesspoteg.com"
MAIL_FROM_NAME="${APP_NAME}"
VITE_APP_NAME="${APP_NAME}"
KB_AI_ENABLED=false
EOF
    chmod 640 kb/.env
  fi
fi

# Ensure trailing newline before appends
[ -n "$(tail -c1 kb/.env)" ] && echo >> kb/.env

set_kv kb/.env APP_ENV production
set_kv kb/.env APP_DEBUG false
set_kv kb/.env APP_URL "https://${KB}"
set_kv kb/.env ASSET_URL "https://${KB}"
set_kv kb/.env LOG_LEVEL error
set_kv kb/.env DB_CONNECTION mysql
set_kv kb/.env DB_HOST mysql
set_kv kb/.env DB_PORT 3306
set_kv kb/.env DB_DATABASE "$KB_DB"
set_kv kb/.env DB_USERNAME spot_stg
set_kv kb/.env DB_PASSWORD "$MYSQL_APP_PASSWORD"
set_kv kb/.env REDIS_HOST redis
set_kv kb/.env REDIS_PORT 6379
set_kv kb/.env REDIS_PASSWORD null
set_kv kb/.env REDIS_CLIENT phpredis
set_kv kb/.env REDIS_CACHE_DB 3
set_kv kb/.env CACHE_STORE redis
set_kv kb/.env QUEUE_CONNECTION database
set_kv kb/.env SESSION_DRIVER database
set_kv kb/.env SESSION_SECURE_COOKIE true
set_kv kb/.env TRUSTED_PROXIES "$TRUSTED"
# Browser-reachable deep links (not Docker-internal hosts)
set_kv kb/.env POS_BASE_URL "https://${POS}"
set_kv kb/.env POS_API_BASE "http://pos:8080"
set_kv kb/.env ACCOUNTS_BASE_URL "https://${ACC}"
# Keep AI off until an operator sets OPENAI_API_KEY in kb/.env
if ! grep -qE '^OPENAI_API_KEY=.+' kb/.env; then
  set_kv kb/.env KB_AI_ENABLED false
fi

if ! grep -q '^APP_KEY=base64:' kb/.env; then
  # Generate inside a throwaway container if the image already exists; else openssl.
  if docker compose images kb 2>/dev/null | grep -q kb; then
    key="$(docker compose run --rm --no-deps -T kb php -r 'echo "base64:".base64_encode(random_bytes(32));')"
  else
    key="base64:$(openssl rand -base64 32 | tr -d '\n')"
  fi
  set_kv kb/.env APP_KEY "$key"
fi

if id spotftp >/dev/null 2>&1; then chown spotftp kb/.env; fi
chgrp 33 kb/.env 2>/dev/null || true
echo "KB env written: kb/.env (APP_URL=https://${KB}, DB=${KB_DB})"
