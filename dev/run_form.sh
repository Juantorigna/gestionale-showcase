#!/usr/bin/env bash
# ============================================================
#  run_form.sh — Serve the PUBLIC booking form locally, on the DEV blocks
#  Location : dev/run_form.sh
#  Usage    : dev/run_form.sh [port] [path-to-reservations-repo]
#             defaults: port 8081, the folder "reservations" next to this repository
#
#  dev/run.sh serves only the Gestionale app. The booking form lives in the other
#  repository (reservations/main/new_one3.html) and needs only one thing from the
#  server: config2.php, which reads config2.json. This script starts PHP's built-in
#  server on reservations/main and points config2.php at the dev copy of config2.json
#  (the one the engine writes and Blocco Date edits), through the variable
#  RESERVATIONS_CONFIG_JSON that config2.php supports for exactly this.
#
#  Run it next to dev/run.sh (another terminal). Then open
#      http://localhost:8081/new_one3.html
#  Nothing is sent anywhere: the checks run in the browser; "Go to the payment" would
#  need a database and Stripe, which this server does not have.
# ============================================================
set -euo pipefail

REPO="$(cd "$(dirname "$0")/.." && pwd)"
PORT="${1:-8081}"
RES="${2:-$REPO/../reservations}"
CONFIG="$REPO/dev/.root/reservations/app/config2.json"

if [[ ! -f "$RES/main/new_one3.html" ]]; then
    echo "Cannot find $RES/main/new_one3.html. Pass the path of the reservations repository as the second argument." >&2
    exit 1
fi
if [[ ! -f "$CONFIG" ]]; then
    echo "Dev environment not set up: $CONFIG is missing (run dev/setup.sh)." >&2
    exit 1
fi

export RESERVATIONS_CONFIG_JSON="$CONFIG"
echo "Serving $RES/main on http://localhost:$PORT/new_one3.html  (blocks from $CONFIG)"
exec php -S "0.0.0.0:$PORT" -t "$RES/main"
