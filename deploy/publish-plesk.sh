#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "$0")/.." && pwd)"
PLESK_HOST="${PLESK_HOST:-subactor}"
VHOST_ROOT="${VHOST_ROOT:-/var/www/vhosts/mask.services}"
HTTPDOCS_DIR="/var/www/vhosts/mask.services/pay.mask.services"
APP_LIB_DIR="/var/www/vhosts/mask.services/pay-mask-services-app/lib"
PRIVATE_DIR="/var/www/vhosts/mask.services/pay-mask-services-private"
RSYNC_OPTS=(-rlvz --no-owner --no-group --omit-dir-times --delete)

ssh -o BatchMode=yes "${PLESK_HOST}" "mkdir -p ${APP_LIB_DIR} ${HTTPDOCS_DIR} ${PRIVATE_DIR} && chmod 700 ${PRIVATE_DIR}"
rsync "${RSYNC_OPTS[@]}" "${ROOT_DIR}/app/lib/" "${PLESK_HOST}:${APP_LIB_DIR}/"
rsync "${RSYNC_OPTS[@]}" --exclude='.php-ini' --exclude='.php-version' --exclude='index.html' "${ROOT_DIR}/app/public/" "${PLESK_HOST}:${HTTPDOCS_DIR}/"

ssh -o BatchMode=yes "${PLESK_HOST}" bash -s -- "${VHOST_ROOT}" "${APP_LIB_DIR}" "${HTTPDOCS_DIR}" "${PRIVATE_DIR}" <<'EOF'
set -euo pipefail
VHOST_ROOT="$1"
APP_LIB_DIR="$2"
HTTPDOCS_DIR="$3"
PRIVATE_DIR="$4"
rm -f "${HTTPDOCS_DIR}/index.html"
OWNER_USER="$(stat -c '%U' "${VHOST_ROOT}/httpdocs" 2>/dev/null || stat -c '%U' "${HTTPDOCS_DIR}" 2>/dev/null || true)"
if [ -n "$OWNER_USER" ] && [ "$OWNER_USER" != "root" ]; then
  chown -R "${OWNER_USER}:psacln" "${APP_LIB_DIR}" "${PRIVATE_DIR}"
  chown -R "${OWNER_USER}:psacln" "${HTTPDOCS_DIR}"/*.php
fi
chmod 700 "${PRIVATE_DIR}"
[ -f "${PRIVATE_DIR}/channel.config.php" ] && chmod 600 "${PRIVATE_DIR}/channel.config.php"
[ -f "${PRIVATE_DIR}/channel.sqlite" ] && chmod 600 "${PRIVATE_DIR}/channel.sqlite"* || true
PHP_BIN=/opt/plesk/php/8.3/bin/php
for f in "${APP_LIB_DIR}"/*.php "${HTTPDOCS_DIR}"/*.php; do "$PHP_BIN" -l "$f"; done
EOF
RESOLVED_IP="$(dig +short @1.1.1.1 A "pay.mask.services" | tail -n1 || true)"
CURL_RESOLVE=()
if [ -n "$RESOLVED_IP" ]; then
  CURL_RESOLVE=(--resolve "pay.mask.services:443:$RESOLVED_IP")
fi
curl -4 "${CURL_RESOLVE[@]}" -fsS "https://pay.mask.services/api.php?op=healthz" >/dev/null
UNAUTH_CODE="$(curl -4 "${CURL_RESOLVE[@]}" -s -o /dev/null -w '%{http_code}' "https://pay.mask.services/")"
if [ "$UNAUTH_CODE" != "401" ]; then
  echo "Unexpected unauthenticated HTTP status for https://pay.mask.services/: $UNAUTH_CODE (expected 401)" >&2
  exit 1
fi
echo "Synced and verified https://pay.mask.services/ (auth gate HTTP $UNAUTH_CODE)."
