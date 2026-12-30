/*
 * Puts the actions grid (.card-actions) in frames, one per colour
 * (`data-group` on its buttons, in the server's order; a link without one
 * is neutral). All frames sit on the same columns, so the tiles line up
 * from one to the next. The actions the display context keeps out of here
 * (`data-refusal`) go behind a button, which shows them greyed.
 * Both boards use it: js/hud.js and js/board/selection.js.
 */
(function () {
    'use strict';

    var GROUPS = ['neutral', 'offensive', 'curse', 'blessing', 'defensive'];
    /* Narrowest column and gap of the grid (css/hud.css .card-actions--framed) */
    var COLUMN = 50;
    var COLUMN_GAP = 2;
    /* From one line of tiles to the next: tile, frame edges and gap */
    var LINE = 52;
    var CORNER = 8;
    var SVG = 'http://www.w3.org/2000/svg';
    /* Kept from one target to the next: who wants to see them all does not ask at each click */
    var refusedShown = false;

    function frames(entries) {
        return GROUPS.map(function (group) {
            var inside = entries.filter(function (entry) {
                return (entry.button.dataset.group || 'neutral') === group;
            });
            if (!inside.length) {
                return null;
            }
            var frame = document.createElement('div');
            frame.className = 'action-frame action-frame--' + group;
            var outline = document.createElementNS(SVG, 'svg');
            outline.setAttribute('aria-hidden', 'true');
            outline.append(document.createElementNS(SVG, 'path'));
            frame.append(outline);
            inside.forEach(function (entry) { frame.append(entry.node); });
            return frame;
        }).filter(Boolean);
    }

    /* A closed path through these corners, each one rounded */
    function rounded(corners) {
        return corners.map(function (corner, i) {
            var before = corners[(i || corners.length) - 1];
            var after = corners[(i + 1) % corners.length];
            var towards = function (other) {
                return (corner[0] + Math.sign(other[0] - corner[0]) * CORNER) + ' ' + (corner[1] + Math.sign(other[1] - corner[1]) * CORNER);
            };
            return (i ? 'L' : 'M') + towards(before) + 'Q' + corner.join(' ') + ' ' + towards(after);
        }).join('') + 'Z';
    }

    /* The border around lines of tiles, each given as [first column, last column]:
     * down their right ends, back up their left ends, a corner wherever they differ. */
    function outlinePath(spans, pitch) {
        /* Half a border inside the frame's edge; right and bottom edges stop before the gap */
        var near = function (index, size) { return index * size + 1; };
        var far = function (index, size) { return (index + 1) * size - COLUMN_GAP - 1; };
        var last = spans.length - 1;
        var right = [[far(spans[0][1], pitch), near(0, LINE)]];
        var left = [[near(spans[0][0], pitch), near(0, LINE)]];
        for (var i = 0; i < last; i++) {
            var next = spans[i + 1];
            if (next[1] !== spans[i][1]) {
                var turn = next[1] < spans[i][1] ? far(i, LINE) : near(i + 1, LINE);
                right.push([far(spans[i][1], pitch), turn], [far(next[1], pitch), turn]);
            }
            if (next[0] !== spans[i][0]) {
                var bend = next[0] > spans[i][0] ? far(i, LINE) : near(i + 1, LINE);
                left.push([near(spans[i][0], pitch), bend], [near(next[0], pitch), bend]);
            }
        }
        right.push([far(spans[last][1], pitch), far(last, LINE)]);
        left.push([near(spans[last][0], pitch), far(last, LINE)]);
        return rounded(right.concat(left.reverse()));
    }

    /* The tiles follow each other like a snake, every other line from right to
     * left: no hole, and a colour that turns at the end of a line stays whole. */
    function place(frames, columns, pitch) {
        var index = 0;
        frames.forEach(function (frame) {
            var firstLine = Math.floor(index / columns);
            var spans = [];
            frame.querySelectorAll('.action').forEach(function (tile) {
                var line = Math.floor(index / columns);
                var column = line % 2 ? columns - 1 - index % columns : index % columns;
                var span = spans[line - firstLine] || (spans[line - firstLine] = [column, column]);
                span[0] = Math.min(span[0], column);
                span[1] = Math.max(span[1], column);
                tile.style.setProperty('--place', (line - firstLine + 1) + ' / ' + (column + 1));
                index++;
            });
            frame.style.gridRow = (firstLine + 1) + ' / span ' + spans.length;
            frame.style.setProperty('--columns', columns);
            frame.querySelector('path').setAttribute('d', outlinePath(spans, pitch));
        });
    }

    function layOut(grid) {
        var columns = Math.max(1, Math.floor((grid.clientWidth + COLUMN_GAP) / (COLUMN + COLUMN_GAP)));
        [grid, grid.querySelector('.action-refused')].forEach(function (box) {
            if (box) {
                place(Array.from(box.children).filter(function (child) { return child.classList.contains('action-frame'); }), columns, (grid.clientWidth + COLUMN_GAP) / columns);
            }
        });
    }

    function toggleButton(refused, count) {
        var toggle = document.createElement('button');
        toggle.type = 'button';
        toggle.className = 'action-refused-toggle';
        var label = document.createElement('span');
        var short = document.createElement('span');
        short.className = 'action-refused-short';
        short.setAttribute('aria-hidden', 'true');
        toggle.append(label, short);
        function draw() {
            label.textContent = (refusedShown ? 'Masquer ' : 'Voir ')
                + (count > 1 ? 'les ' + count + ' actions impossibles ici' : 'l\'action impossible ici');
            short.textContent = (refusedShown ? '−' : '+') + count;
            toggle.setAttribute('aria-expanded', String(refusedShown));
            refused.hidden = !refusedShown;
        }
        toggle.addEventListener('click', function () {
            refusedShown = !refusedShown;
            draw();
        });
        draw();
        return toggle;
    }

    /* Another layout (theater, window) changes how many tiles fit */
    var resized = new ResizeObserver(function (changes) {
        changes.forEach(function (change) { layOut(change.target); });
    });

    window.frameActions = function (grid) {
        var entries = Array.from(grid.querySelectorAll('.action:not(.close-card)')).map(function (button) {
            return { button: button, node: button.closest('a') || button };
        });
        var refused = entries.filter(function (entry) { return entry.button.dataset.refusal !== undefined; });
        var possible = entries.filter(function (entry) { return entry.button.dataset.refusal === undefined; });
        refused.forEach(function (entry) { entry.button.hidden = false; });

        grid.classList.add('card-actions--framed');
        grid.prepend.apply(grid, frames(possible));
        if (refused.length) {
            var box = document.createElement('div');
            box.className = 'action-refused';
            box.append.apply(box, frames(refused));
            grid.append(toggleButton(box, refused.length), box);
        }
        resized.disconnect();
        resized.observe(grid);
    };
})();
