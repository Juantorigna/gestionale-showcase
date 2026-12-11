#!/usr/bin/env bash
# ============================================================
#  run.sh — Start the app locally against the DEV database
#  Location : dev/run.sh
#  Usage    : dev/run.sh [port]        (default port 8080)
#
#  PHP has a built-in web server (`php -S`) that is enough for development;
#  IIS is not needed. Two environment variables redirect the code to the dev
#  environment instead of the production paths:
#
#    GESTIONALE_ROOT         folder holding db.env and gestionale.env
#    GESTIONALE_CONFIG_JSON  where bUI.php reads/writes config2.json
#
#  Open http://localhost:<port>/php/login.php
# ============================================================
set -euo pipefail

REPO="$(cd "$(dirname "$0")/.." && pwd)"
PORT="${1:-8080}"

# shellcheck source=dev/lib.sh
source "$REPO/dev/lib.sh"

if [[ ! -f "$REPO/dev/.root/db.env" ]]; then
    echo "Dev environment not set up. Run dev/setup.sh first." >&2
    exit 1
fi

# Safety: the dev db.env must point at this machine and a *_dev database.
if ! grep -q '^DB_HOST=localhost$' "$REPO/dev/.root/db.env" \
   || ! grep -q '^DB_NAME=.*_dev$' "$REPO/dev/.root/db.env"; then
    echo "Refusing to start: dev/.root/db.env does not point at a local *_dev database." >&2
    exit 1
fi

ensure_db_server

export GESTIONALE_ROOT="$REPO/dev/.root"
export GESTIONALE_CONFIG_JSON="$REPO/dev/.root/reservations/app/config2.json"
# main/api/auto_assign.php refuses plain http (production is https only). The dev server is http, so this
# variable lifts that one check. It exists only in this script, never in production.
export GESTIONALE_DEV_ALLOW_HTTP=1

echo "Serving $REPO/main on http://localhost:$PORT/php/login.php"
exec php -S "0.0.0.0:$PORT" -t "$REPO/main" "$REPO/dev/router.php"
