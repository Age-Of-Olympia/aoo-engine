#!/bin/bash
# Plays and simulates every action on two versions, then compares the messages.
# Run from the HOST; about ten minutes, at low priority.
#
#   compare-versions.sh <old ref> <new ref> [action name filter, regex]
set -euo pipefail
[ $# -ge 2 ] || { sed -n '2,5s/^# \?//p' "$0"; exit 1; }

HERE=$(cd "$(dirname "$0")" && pwd)
WEB=${WEB_CONTAINER:-PHP-AOO4-Local}
export PORT=${PORT:-9100}
CODE=/tmp/aoo-throwaway/code
TOOLS=/tmp/aoo-throwaway/tools
REPORTS=/tmp/aoo-compare-reports
php_in_web() { docker exec "$WEB" nice -n 19 php "$@"; }

trap '"$HERE/throwaway-copy.sh" down' EXIT
docker exec "$WEB" mkdir -p "$REPORTS"

play() { # <up|use> <ref> <old|new>
    "$HERE/throwaway-copy.sh" "$1" "$2"
    php_in_web "$TOOLS/simulate-actions.php" "$CODE" "$REPORTS/simulated-$3.json"
    php_in_web "$TOOLS/play-actions.php" "$CODE" "$REPORTS/played-$3.json" "$PORT" "$FILTER"
}
FILTER=${3:-}
play up "$1" old
play use "$2" new

status=0
for kind in simulated played; do
    echo; echo "== $kind: $1 -> $2"
    php_in_web "$TOOLS/report.php" "$REPORTS/$kind-old.json" "$REPORTS/$kind-new.json" || status=1
done
exit $status
