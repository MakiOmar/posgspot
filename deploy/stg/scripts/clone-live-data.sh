#!/usr/bin/env bash
# Run ON the VPS as root, with stg-mysql healthy. Replaces stg_pos / stg_accounts and the stg data
# folders with a one-time copy of live. Live is read only (non-blocking mysqldump, rsync source).
# Only the two stg_* databases inside stg-mysql are ever dropped. Dumps live under data/dumps for
# the duration of the run and are removed on exit. Never prints secrets.
set -euo pipefail
. "$(dirname "$0")/lib.sh"
cd "$STG_ROOT"

[[ "$STG_ROOT" != "$LIVE_ROOT" ]] || { echo "STG_ROOT and LIVE_ROOT must differ" >&2; exit 1; }
LIVE_MYSQL_ROOT_PASSWORD="$(env_value "$LIVE_ROOT/.env" MYSQL_ROOT_PASSWORD)"
: "${LIVE_MYSQL_ROOT_PASSWORD:?MYSQL_ROOT_PASSWORD missing in $LIVE_ROOT/.env}"
LIVE_POS_DB="$(env_value "$LIVE_ROOT/.env" POS_DB_NAME)"; LIVE_POS_DB="${LIVE_POS_DB:-pos_live}"
LIVE_ACCOUNTS_DB=accounts_stg

live_dc() { docker compose --project-directory "$LIVE_ROOT" "$@"; }
stg_dc() { docker compose --project-directory "$STG_ROOT" "$@"; }
# Runs a client command (mysql, mysqldump) inside the live mysql container; reads nothing from stdin
live_exec() { live_dc exec -T -e MYSQL_PWD="$LIVE_MYSQL_ROOT_PASSWORD" mysql "$@" </dev/null; }
stg_mysql() { stg_dc exec -T -e MYSQL_PWD="$STG_MYSQL_ROOT_PASSWORD" stg-mysql mysql -uroot --default-character-set=utf8mb4 "$@"; }

[[ -n "$(stg_dc ps -q --status running stg-mysql)" ]] || { echo "stg-mysql is not running" >&2; exit 1; }
[[ -n "$(live_dc ps -q mysql)" ]] || { echo "live mysql is not running" >&2; exit 1; }

DUMPS="$STG_ROOT/data/dumps"
mkdir -p "$DUMPS"; chmod 700 "$DUMPS"
cleanup() { rm -f "$DUMPS"/live-*.sql "$DUMPS"/stg-*.sql; }
trap cleanup EXIT

echo "==> Recreating stg databases and the stg app user"
stg_mysql -e "DROP DATABASE IF EXISTS ${STG_POS_DB}; DROP DATABASE IF EXISTS ${STG_ACCOUNTS_DB};
  CREATE DATABASE ${STG_POS_DB} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
  CREATE DATABASE ${STG_ACCOUNTS_DB} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
  CREATE USER IF NOT EXISTS '${STG_DB_USER}'@'172.%' IDENTIFIED BY '${STG_MYSQL_APP_PASSWORD}';
  ALTER USER '${STG_DB_USER}'@'172.%' IDENTIFIED BY '${STG_MYSQL_APP_PASSWORD}';
  GRANT ALL PRIVILEGES ON ${STG_POS_DB}.* TO '${STG_DB_USER}'@'172.%';
  GRANT ALL PRIVILEGES ON ${STG_ACCOUNTS_DB}.* TO '${STG_DB_USER}'@'172.%';
  FLUSH PRIVILEGES;" </dev/null

# Tables whose rows must not be copied: queued/failed jobs (no worker here) and live sessions/cache.
EMPTY_CANDIDATES="jobs job_batches failed_jobs sessions cache cache_locks"

clone_db() {
  local live_db="$1" stg_db="$2" raw="$DUMPS/live-$2.sql" final="$DUMPS/stg-$2.sql"
  local existing t ignore=() empty=()
  existing="$(live_exec mysql -uroot -N -e "select table_name from information_schema.tables where table_schema='${live_db}'")"
  for t in $EMPTY_CANDIDATES; do
    if grep -qx "$t" <<<"$existing"; then ignore+=("--ignore-table=${live_db}.${t}"); empty+=("$t"); fi
  done

  echo "==> Dumping live ${live_db} (read-only, ${#empty[@]} tables structure-only)"
  {
    live_exec mysqldump -uroot --single-transaction --quick --routines --triggers --no-tablespaces \
      --default-character-set=utf8mb4 "${ignore[@]}" "$live_db"
    if [[ ${#empty[@]} -gt 0 ]]; then
      live_exec mysqldump -uroot --single-transaction --no-data --no-tablespaces \
        --default-character-set=utf8mb4 "$live_db" "${empty[@]}"
    fi
  } | sed -E 's/DEFINER=`[^`]+`@`[^`]+`//g' > "$raw"

  # Rewriting lengths inside PHP-serialized strings would corrupt them; none exist today, so stop if one appears.
  local serialized
  serialized="$(grep -cE "s:[0-9]+:\\\\{0,2}\"[^\"]*${URL_PREFIX}((www\\.|new\\.)?${LIVE_SHOP_RE}|${LIVE_POS_RE}|${LIVE_ACC_RE})" "$raw" || true)"
  if [[ "${serialized:-0}" != "0" ]]; then
    echo "${serialized} dump line(s) hold PHP-serialized live URLs; a length-aware rewrite is needed first" >&2
    exit 1
  fi

  rewrite_hosts < "$raw" > "$final"
  echo "==> Importing into ${stg_db}"
  stg_mysql "$stg_db" < "$final"
  rm -f "$raw" "$final"
}

clone_db "$LIVE_POS_DB" "$STG_POS_DB"
clone_db "$LIVE_ACCOUNTS_DB" "$STG_ACCOUNTS_DB"

echo "==> Preparing the stg databases (database cache tables, outbound integrations off)"
stg_mysql "$STG_POS_DB" -e "
  -- POS has no cache migration; the database cache driver needs these tables.
  CREATE TABLE IF NOT EXISTS cache (
    \`key\` varchar(255) NOT NULL PRIMARY KEY, value mediumtext NOT NULL, expiration int NOT NULL
  ) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
  CREATE TABLE IF NOT EXISTS cache_locks (
    \`key\` varchar(255) NOT NULL PRIMARY KEY, owner varchar(255) NOT NULL, expiration int NOT NULL
  ) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
  -- No automatic backups to the live backup destination.
  UPDATE \`system\` SET value='0' WHERE \`key\`='backup_auto_enabled';
  -- No SMS; mail settings stay but switch to the log driver without a password.
  UPDATE business SET sms_settings=NULL;
  UPDATE business SET email_settings=JSON_SET(email_settings,'\$.mail_driver','log','\$.mail_password','')
    WHERE email_settings IS NOT NULL AND JSON_VALID(email_settings);
  -- Online payments off, Fawry on its sandbox, Turnstile off (its keys are bound to the live host).
  UPDATE storefront_settings SET value=JSON_SET(value,
      '\$.gateway.enabled', CAST('false' AS JSON),
      '\$.gateway.fawry.staging', CAST('true' AS JSON),
      '\$.turnstile.site_key', '',
      '\$.turnstile.secret_key', '')
    WHERE value IS NOT NULL AND JSON_VALID(value);
" </dev/null

echo "==> Copying uploads and storage from live (rsync, live is the read-only source)"
D="$STG_ROOT/data"; L="$LIVE_ROOT/data"
mkdir -p "$D"/{pos_uploads,pos_storage,accounts_storage,accounts_logos} "$D"/accounts_assets/{uploads,ps4,ps5}
sync_dir() { rsync -a --delete "$@"; }
# Logs, caches, debugbar and DB/file backups are not part of the playground
STORAGE_EXCLUDES=(--exclude=logs --exclude=framework --exclude=debugbar --exclude='app/backup*' --exclude='app/Laravel')
sync_dir "$L/pos_uploads/" "$D/pos_uploads/"
sync_dir "${STORAGE_EXCLUDES[@]}" "$L/pos_storage/" "$D/pos_storage/"
sync_dir "${STORAGE_EXCLUDES[@]}" "$L/accounts_storage/" "$D/accounts_storage/"
for sub in uploads ps4 ps5; do sync_dir "$L/accounts_assets/$sub/" "$D/accounts_assets/$sub/"; done
sync_dir "$L/accounts_logos/" "$D/accounts_logos/"
for s in pos_storage accounts_storage; do
  mkdir -p "$D/$s"/framework/{cache/data,sessions,views} "$D/$s"/logs
done
# Containers run as www-data (uid 33)
chown -R 33:33 "$D"/pos_uploads "$D"/pos_storage "$D"/accounts_storage "$D"/accounts_assets "$D"/accounts_logos

echo "==> Done"
stg_mysql -N -e "select 'stg_pos tables', count(*) from information_schema.tables where table_schema='${STG_POS_DB}';
  select 'stg_accounts tables', count(*) from information_schema.tables where table_schema='${STG_ACCOUNTS_DB}';" </dev/null
du -sh "$D"/pos_uploads "$D"/pos_storage "$D"/accounts_storage "$D"/accounts_assets "$D"/accounts_logos
