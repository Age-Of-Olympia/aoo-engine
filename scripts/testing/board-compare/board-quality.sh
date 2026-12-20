#!/bin/bash
# Compares the code of the current board (as at <old ref>) with the new board's
# (the working tree): size, function length, cyclomatic complexity, legacy markers.
# Run from the HOST at the root of a checkout; PHP runs in the web container.
#
#   board-quality.sh <old ref, e.g. origin/experimental>
set -euo pipefail
[ $# -ge 1 ] || { sed -n '2,6s/^# \?//p' "$0"; exit 1; }
HERE=$(cd "$(dirname "$0")" && pwd)
WEB=${WEB_CONTAINER:-PHP-AOO4-Local}
ROOT=$(git rev-parse --show-toplevel)
WORK=$(mktemp -d)
trap 'rm -rf "$WORK"; docker exec "$WEB" rm -rf /tmp/board-quality' EXIT

# The current board: its drawing, its pages, the HUD scripts that drive it
OLD=(Classes/View.php src/View/LowerLevelView.php src/View/AnimatedLayersView.php src/View/MainView.php
     go.php action.php observe.php scripts/map/triggers src/View/Observe src/View/Hud
     js/view.js js/hud.js js/observe.js js/blocked-tiles.js js/level-projection.js js/zoom-gestures.js)
# The new board, and the services both boards now share
NEW=(src/Board api/board plateau.php js/board src/Service/Map/Step src/Service/Observe
     src/Service/Action/ActionRunService.php src/Service/Action/ActionRunResult.php
     src/Service/Player/CharacterCounters.php src/View/Hud/HudRailView.php)

for file in $(git -C "$ROOT" ls-tree -r --name-only "$1" -- "${OLD[@]}"); do
    mkdir -p "$WORK/old/$(dirname "$file")"
    git -C "$ROOT" show "$1:$file" > "$WORK/old/$file"
done
for file in $(git -C "$ROOT" ls-files -- "${NEW[@]}"); do
    mkdir -p "$WORK/new/$(dirname "$file")"
    cp "$ROOT/$file" "$WORK/new/$file"
done

docker cp "$WORK" "$WEB:/tmp/board-quality" > /dev/null
docker cp "$HERE/code-metrics.php" "$WEB:/tmp/board-quality/code-metrics.php" > /dev/null
for side in old new; do
    docker exec "$WEB" php /tmp/board-quality/code-metrics.php /var/www/html/vendor/autoload.php "/tmp/board-quality/$side" > "$WORK/$side-php.jsonl"
    node "$HERE/code-metrics.cjs" "$WORK/$side" > "$WORK/$side-js.jsonl"
done

node - "$WORK" <<'EOF'
const fs = require('fs');
const dir = process.argv[2];
const median = (list) => list.length ? list[Math.floor(list.length / 2)] : 0;
for (const lang of ['php', 'js']) {
    for (const side of ['old', 'new']) {
        const rows = fs.readFileSync(`${dir}/${side}-${lang}.jsonl`, 'utf8').trim().split('\n').filter(Boolean).map(JSON.parse);
        const files = rows.filter((r) => 'loc' in r);
        const fns = rows.filter((r) => 'cc' in r);
        const lines = fns.map((f) => f.lines).sort((a, b) => a - b);
        const ccs = fns.map((f) => f.cc).sort((a, b) => a - b);
        const sum = (key) => files.reduce((total, f) => total + (f[key] ?? 0), 0);
        const worst = fns.reduce((a, b) => (b.cc > a.cc ? b : a), { cc: 0 });
        const markers = lang === 'php'
            ? `echo ${sum('echo')}, SQL concatenated ${sum('sqlConcat')}, superglobals ${sum('globals')}`
            : `jQuery ${sum('jquery')}, window globals ${sum('windowGlobals')}`;
        console.log(`${lang} ${side}: ${files.length} files, ${sum('loc')} lines, ${fns.length} functions; `
            + `lines median ${median(lines)} max ${lines.at(-1) ?? 0} (>50: ${lines.filter((l) => l > 50).length}); `
            + `complexity median ${median(ccs)} max ${ccs.at(-1) ?? 0} in ${(worst.file ?? '').replace(/.*\/(old|new)\//, '')} ${worst.fn ?? ''} `
            + `(>10: ${ccs.filter((c) => c > 10).length}, >20: ${ccs.filter((c) => c > 20).length}); ${markers}`);
    }
}
EOF
