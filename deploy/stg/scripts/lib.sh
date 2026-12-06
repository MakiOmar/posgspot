#!/usr/bin/env bash
# Shared by configure-stg-env.sh and clone-live-data.sh (sourced, not run).
# LIVE_ROOT is only ever read from; every write goes under STG_ROOT.

STG_ROOT="${STG_ROOT:-/opt/spot-stg}"
LIVE_ROOT="${LIVE_ROOT:-/opt/spot-staging}"

[[ -f "$STG_ROOT/.env" ]] || { echo "Missing $STG_ROOT/.env" >&2; exit 1; }
[[ -f "$LIVE_ROOT/.env" ]] || { echo "Missing $LIVE_ROOT/.env" >&2; exit 1; }

STG_POS_DB=stg_pos
STG_ACCOUNTS_DB=stg_accounts
STG_DB_USER=stg_app

# Read a key from a dotenv file without sourcing it (values may contain shell metacharacters).
env_value() {
  grep -m1 "^$2=" "$1" | cut -d= -f2- | tr -d '\r' | sed -e 's/^"//' -e 's/"$//' || true
}

STG_SHOP="$(env_value "$STG_ROOT/.env" SHOP_DOMAIN)"
STG_POS="$(env_value "$STG_ROOT/.env" POS_DOMAIN)"
STG_ACC="$(env_value "$STG_ROOT/.env" ACCOUNTS_DOMAIN)"
STG_MYSQL_ROOT_PASSWORD="$(env_value "$STG_ROOT/.env" STG_MYSQL_ROOT_PASSWORD)"
STG_MYSQL_APP_PASSWORD="$(env_value "$STG_ROOT/.env" STG_MYSQL_APP_PASSWORD)"
: "${STG_SHOP:?SHOP_DOMAIN missing in $STG_ROOT/.env}" "${STG_POS:?POS_DOMAIN missing}" "${STG_ACC:?ACCOUNTS_DOMAIN missing}"
: "${STG_MYSQL_ROOT_PASSWORD:?}" "${STG_MYSQL_APP_PASSWORD:?}"

LIVE_SHOP="$(env_value "$LIVE_ROOT/.env" SHOP_DOMAIN)"; LIVE_SHOP="${LIVE_SHOP:-gamesspoteg.com}"
LIVE_POS="$(env_value "$LIVE_ROOT/.env" POS_DOMAIN)"; LIVE_POS="${LIVE_POS:-pos.gamesspoteg.com}"
LIVE_ACC="$(env_value "$LIVE_ROOT/.env" ACCOUNTS_DOMAIN)"; LIVE_ACC="${LIVE_ACC:-accounts.gamesspoteg.com}"

# Guard: the live and stg hosts must differ, or the rewrite below would be a no-op that keeps live URLs.
for h in "$STG_SHOP" "$STG_POS" "$STG_ACC"; do
  [[ "$h" != "$LIVE_SHOP" && "$h" != "$LIVE_POS" && "$h" != "$LIVE_ACC" ]] || { echo "STG host $h equals a live host" >&2; exit 1; }
done

re_escape() { printf '%s' "${1//./\\.}"; }
LIVE_SHOP_RE="$(re_escape "$LIVE_SHOP")"
LIVE_POS_RE="$(re_escape "$LIVE_POS")"
LIVE_ACC_RE="$(re_escape "$LIVE_ACC")"
# Scheme + two slashes, plain or JSON/SQL-escaped (https:\/\/ and https:\\/\\/)
URL_PREFIX='https?:(\\{0,2}/){2}'

# Rewrites live URLs only (scheme-anchored), so e-mail addresses at the live domain stay untouched.
rewrite_hosts() {
  sed -E \
    -e "s#(${URL_PREFIX})${LIVE_POS_RE}#\\1${STG_POS}#g" \
    -e "s#(${URL_PREFIX})${LIVE_ACC_RE}#\\1${STG_ACC}#g" \
    -e "s#(${URL_PREFIX})(www\\.|new\\.)?${LIVE_SHOP_RE}#\\1${STG_SHOP}#g"
}

# Lists lines that still hold a live URL (callers print only key names for dotenv files).
live_urls_left() {
  grep -nE "${URL_PREFIX}((www\\.|new\\.)?${LIVE_SHOP_RE}|${LIVE_POS_RE}|${LIVE_ACC_RE})" "$@" || true
}
