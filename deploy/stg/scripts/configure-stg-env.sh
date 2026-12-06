#!/usr/bin/env bash
# Build pos/.env and accounts/.env for the STG playground from the live ones (read-only copy),
# pointing every host, database and service at the stg-* stack and switching off outbound
# integrations. Keeps live APP_KEY / Passport keys so copied encrypted data still decrypts.
# Never prints values.
set -euo pipefail
. "$(dirname "$0")/lib.sh"
cd "$STG_ROOT"

for app in pos accounts; do
  [[ -f "$LIVE_ROOT/$app/.env" ]] || { echo "Missing $LIVE_ROOT/$app/.env" >&2; exit 1; }
  [[ -d "$STG_ROOT/$app" ]] || { echo "Missing $STG_ROOT/$app checkout" >&2; exit 1; }
done

set_kv() {
  local file="$1" key="$2" val="$3"
  if grep -q "^${key}=" "$file"; then
    local esc; esc="$(printf '%s' "$val" | sed -e 's/[\/&|]/\\&/g')"
    sed -i "s|^${key}=.*|${key}=${esc}|" "$file"
  else
    printf '%s=%s\n' "$key" "$val" >> "$file"
  fi
}
unset_kv() { sed -i "/^$2=/d" "$1"; }
# Empty an integration secret, only when the live file defines it
blank_kv() { local f="$1"; shift; for k in "$@"; do grep -q "^${k}=" "$f" && set_kv "$f" "$k" ""; done; return 0; }

BLANK_KEYS=(
  STRIPE_PUB_KEY STRIPE_SECRET_KEY
  PAYPAL_CLIENT_ID PAYPAL_APP_SECRET
  PAYPAL_SANDBOX_API_USERNAME PAYPAL_SANDBOX_API_PASSWORD PAYPAL_SANDBOX_API_SECRET
  PAYPAL_LIVE_API_USERNAME PAYPAL_LIVE_API_PASSWORD PAYPAL_LIVE_API_SECRET
  RAZORPAY_KEY_ID RAZORPAY_KEY_SECRET PESAPAL_CONSUMER_KEY PESAPAL_CONSUMER_SECRET
  PAYSTACK_PUBLIC_KEY PAYSTACK_SECRET_KEY
  FLUTTERWAVE_PUBLIC_KEY FLUTTERWAVE_SECRET_KEY FLUTTERWAVE_ENCRYPTION_KEY
  MY_FATOORAH_API_KEY DROPBOX_ACCESS_TOKEN
  GOOGLE_DRIVE_CLIENT_ID GOOGLE_DRIVE_CLIENT_SECRET GOOGLE_DRIVE_REFRESH_TOKEN GOOGLE_DRIVE_FOLDER GOOGLE_DRIVE_TEAM_DRIVE_ID
  PUSHER_APP_ID PUSHER_APP_KEY PUSHER_APP_SECRET
  MAIL_USERNAME MAIL_PASSWORD ZEPTOMAIL_TOKEN ZOHO_SMTP_USER ZOHO_SMTP_PASSWORD
  GOOGLE_RECAPTCHA_KEY GOOGLE_RECAPTCHA_SECRET WOOCOMMERCE_WEBHOOK_SECRET
  NEXTLOAD_EMAIL NEXTLOAD_PASSWORD NEXTLOAD_SECURITY_CODE
  GOOGLE_CLIENT_SECRET FACEBOOK_CLIENT_SECRET
)

wire_common() {
  local f="$1" db="$2" url="$3"
  rewrite_hosts < "$f" > "$f.tmp" && mv "$f.tmp" "$f"
  set_kv "$f" APP_URL "$url"
  set_kv "$f" ASSET_URL "$url"
  set_kv "$f" APP_ENV staging
  set_kv "$f" APP_DEBUG false
  set_kv "$f" DB_CONNECTION mysql
  set_kv "$f" DB_HOST stg-mysql
  set_kv "$f" DB_PORT 3306
  set_kv "$f" DB_DATABASE "$db"
  set_kv "$f" DB_USERNAME "$STG_DB_USER"
  set_kv "$f" DB_PASSWORD "$STG_MYSQL_APP_PASSWORD"
  # No Redis, workers or schedulers in the playground: database cache, jobs run inline
  for k in REDIS_HOST REDIS_PASSWORD REDIS_PORT REDIS_CLIENT REDIS_DB REDIS_CACHE_DB; do unset_kv "$f" "$k"; done
  set_kv "$f" CACHE_DRIVER database
  set_kv "$f" CACHE_STORE database
  set_kv "$f" QUEUE_CONNECTION sync
  # Nothing leaves the playground: mail goes to the log, no broadcasts, no Drive backups
  set_kv "$f" MAIL_MAILER log
  set_kv "$f" BROADCAST_DRIVER log
  set_kv "$f" BACKUP_GOOGLE_DRIVE_ENABLED false
  set_kv "$f" ENABLE_RECAPTCHA false
  set_kv "$f" DB_DUMP_SKIP_SSL true
  blank_kv "$f" "${BLANK_KEYS[@]}"
}

install -m 640 "$LIVE_ROOT/pos/.env" pos/.env
install -m 640 "$LIVE_ROOT/accounts/.env" accounts/.env
# Live files may lack a trailing newline; appended keys would otherwise glue onto the last line
for f in pos/.env accounts/.env; do [ -n "$(tail -c1 "$f")" ] && echo >> "$f"; done

wire_common pos/.env "$STG_POS_DB" "https://${STG_POS}"
set_kv pos/.env STOREFRONT_URL "https://${STG_SHOP}"
set_kv pos/.env CORS_ALLOWED_ORIGINS "https://${STG_SHOP}"
set_kv pos/.env ACCOUNTS_BASE_URL "http://stg-accounts:8080"

wire_common accounts/.env "$STG_ACCOUNTS_DB" "https://${STG_ACC}"
set_kv accounts/.env NEXTLOAD_ENABLED false
set_kv accounts/.env WORDPRESS_WEBHOOK_URL ""

# Fresh shared secret for the stg pair; the live one is never reused
caller_secret="$(openssl rand -hex 32)"
set_kv pos/.env ACCOUNTS_API_CALLER_SECRET "$caller_secret"
set_kv accounts/.env ACCOUNTS_API_CALLER_SECRET "$caller_secret"

# The rewrites above go through temp files (umask 022), so restore owner/group-only access
chmod 640 pos/.env accounts/.env
chgrp 33 pos/.env accounts/.env

left="$(live_urls_left pos/.env accounts/.env | cut -d= -f1 || true)"
if [[ -n "$left" ]]; then
  echo "Live URLs still present (file:line:key):" >&2
  echo "$left" >&2
  exit 1
fi
if grep -qE '^(REDIS_[A-Z_]+|DB_HOST=mysql$)' pos/.env accounts/.env; then
  echo "Live DB/Redis wiring left in the stg env files" >&2
  exit 1
fi
echo "STG env written: pos/.env, accounts/.env (no live URLs, DB host stg-mysql, cache=database, queue=sync)"
