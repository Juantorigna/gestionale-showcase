#!/usr/bin/env bash
# ============================================================
#  watch_engine.sh — Re-run the pitch engine every few seconds (DEV only)
#  Location : dev/watch_engine.sh
#  Usage    : dev/watch_engine.sh [seconds]        (default 5; stop with Ctrl+C)
#
#  Why it exists: in production the engine will be started by the reservations
#  email script (README, Step 4), which does not exist yet. For testing, this
#  loop plays that role: add a reservation in the app with the Piazzola field
#  left empty, wait a few seconds, reload the map, and see where it went.
#
#  Each pass runs `pitch_engine.php --write --changes-only` and prints only
#  the interesting lines. --write is refused by the engine unless the database
#  is local and named *_dev. It also rewrites the Plate of a reservation that
#  was MOVED to "Moved from <old pitch>" (test aid, dev only).
# ============================================================
set -euo pipefail

REPO="$(cd "$(dirname "$0")/.." && pwd)"
SECONDS_BETWEEN="${1:-5}"
export GESTIONALE_ROOT="$REPO/dev/.root"

echo "Engine watcher: every ${SECONDS_BETWEEN}s. Ctrl+C to stop."
while true; do
    echo "--- $(date +%H:%M:%S)"
    php "$REPO/app/includes/pitch_engine.php" --write --changes-only 2>&1 \
        | grep --line-buffered -E '^Frozen|NEW|MOVED|^Saved|^Refusing|FAILED|^Warnings|^  prenotazioni|^Length blocks|^Dates with no pitch|^  [0-9]{2}/[0-9]{2}/[0-9]{4} ->' || true
    sleep "$SECONDS_BETWEEN"
done
