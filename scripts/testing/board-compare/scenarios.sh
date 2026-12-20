#!/bin/bash
# Places a character on each scenario cell, compares the two boards, then puts it back.
# PERF=1 measures what each board costs instead of comparing the pictures.
# Moves the character by SQL: a local database only, never a shared one.
#
#   scenarios.sh <database> <player id> <AOO_LOCAL cookie> name:plan:x:y:z [...]
set -euo pipefail
[ $# -ge 4 ] || { sed -n '2,6s/^# \?//p' "$0"; exit 1; }
HERE=$(cd "$(dirname "$0")" && pwd)
DB=$1 PLAYER=$2 COOKIE=$3; shift 3
MARIADB=${MARIADB_CONTAINER:-aoo-engine-mariadb-aoo4-1}
BASE=${BASE:-http://localhost:8126}
OUT=${OUT:-/tmp/board-compare}
mkdir -p "$OUT"

sql() { docker exec "$MARIADB" mariadb -uroot -p"${MARIADB_ROOT_PASSWORD:-passwordRoot}" --default-character-set=utf8mb4 "$DB" -N -e "$1"; }
put() { # <coords id>
    sql "UPDATE players SET coords_id = $1 WHERE id = $PLAYER;
         UPDATE entity_cells e JOIN coords c ON c.id = $1 SET e.coords_id = c.id, e.plan = c.plan, e.x = c.x, e.y = c.y, e.z = c.z WHERE e.player_id = $PLAYER"
    # The board cache does not see an SQL move
    curl -s -o /dev/null -b "AOO_LOCAL=$COOKIE" "$BASE/refresh_view.php"
}

home=$(sql "SELECT coords_id FROM players WHERE id = $PLAYER")
trap 'put "$home"' EXIT
for spec in "$@"; do
    IFS=: read -r name plan x y z <<<"$spec"
    id=$(sql "SELECT id FROM coords WHERE plan = '$plan' AND x = $x AND y = $y AND z = $z")
    [ -n "$id" ] || { echo "$name: no cell $plan $x,$y,$z"; continue; }
    put "$id"
    echo -n "$name "
    if [ -n "${PERF:-}" ]; then
        node "$HERE/board-perf.cjs" "$COOKIE" "$BASE"
    else
        node "$HERE/board-compare.cjs" "$COOKIE" "$OUT/$name" "$BASE"
    fi
done
