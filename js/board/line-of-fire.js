/*
 * The line of fire on the board, as js/view.js draws it: from the
 * character to a cell, green while clear, orange past a character (-2),
 * red past an obstacle (-5 when the shot passes walls), each penalty marked
 * where the line meets it, an arrowhead at the end. Asked by a right click or a long press on a
 * cell (api/map/line_of_fire.php), or carried by an action's result
 * (RuleMessage::lineOfFire).
 */

import { latest } from './latest.js';
import { TILE, cellLeft, cellTop, node } from './svg.js';

const GREEN = 'rgba(60, 170, 60, 0.85)';
const ORANGE = 'rgba(235, 145, 20, 0.95)';
const RED = 'rgba(205, 40, 40, 0.9)';

const center = ([x, y]) => ({ x: cellLeft(x) + TILE / 2, y: cellTop(y) + TILE / 2 });
const key = ([x, y]) => `${x},${y}`;

function segment(from, to, color) {
    return node('line', {
        x1: from.x, y1: from.y, x2: to.x, y2: to.y, stroke: color, 'stroke-width': 4,
        'stroke-linecap': 'round', 'stroke-dasharray': '9 7', 'pointer-events': 'none',
    });
}

// The arrowhead at the end: the direction reads at a glance, even off screen
function arrowHead(from, to, color) {
    const angle = Math.atan2(to.y - from.y, to.x - from.x);
    const [length, half] = [14, 6];
    const [bx, by] = [to.x - length * Math.cos(angle), to.y - length * Math.sin(angle)];
    const points = [[to.x, to.y], [bx + half * Math.sin(angle), by - half * Math.cos(angle)], [bx - half * Math.sin(angle), by + half * Math.cos(angle)]];
    return node('polygon', { points: points.map((p) => p.join(',')).join(' '), fill: color, 'pointer-events': 'none' });
}

function penalty(at, color, label) {
    const dot = node('circle', { cx: at.x, cy: at.y, r: 6, fill: color, 'pointer-events': 'none' });
    const text = node('text', {
        x: at.x, y: at.y - 9, 'text-anchor': 'middle', fill: color, stroke: 'rgba(255,255,255,0.9)', 'stroke-width': 2,
        'paint-order': 'stroke', 'font-size': 12, 'font-weight': 'bold', 'pointer-events': 'none',
    });
    text.textContent = label;
    return [dot, text];
}

/* Where the line meets each penalty, in the order it meets them: the
 * characters it passes (unless an obstacle is on their cell), the walls
 * it passes through when it may, the blockers, the first blocker */
function penalties(trace, from, to) {
    const along = (tile) => {
        const c = center(tile);
        const [dx, dy] = [to.x - from.x, to.y - from.y];
        const t = Math.max(0, Math.min(1, ((c.x - from.x) * dx + (c.y - from.y) * dy) / (dx * dx + dy * dy)));
        return { x: from.x + t * dx, y: from.y + t * dy };
    };
    const blocked = new Set((trace.blockers ?? []).map(key));
    const marked = new Set();
    const events = (trace.characters ?? []).filter((tile) => !blocked.has(key(tile))).map((tile) => ({ at: along(tile), color: ORANGE, label: '-2' }));
    const red = (tile) => {
        if (!marked.has(key(tile))) {
            marked.add(key(tile));
            events.push({ at: along(tile), color: RED, label: trace.passWall ? '-5' : '' });
        }
    };
    (trace.passWall ? trace.obstacles ?? [] : []).forEach(red);
    (trace.blockers ?? []).forEach(red);
    if (trace.blocker && !blocked.has(key(trace.blocker))) {
        red(trace.blocker);
    }
    const distance = (event) => Math.hypot(event.at.x - from.x, event.at.y - from.y);
    return events.sort((a, b) => distance(a) - distance(b));
}

/** The line of fire's marks for `trace` ({from, to, blocker, blockers, characters, obstacles, passWall}). */
function lineOfFire(trace) {
    const [from, to] = [center(trace.from), center(trace.to)];
    const marks = node('g', { class: 'board-line-of-fire', 'pointer-events': 'none' });
    let cursor = from;
    let color = GREEN;
    for (const event of penalties(trace, from, to)) {
        marks.append(segment(cursor, event.at, color));
        color = event.color;
        marks.append(...penalty(event.at, event.color, event.label));
        cursor = event.at;
    }
    marks.append(segment(cursor, to, color), arrowHead(from, to, color));
    return marks;
}

/**
 * The line of fire on `svg`: show(trace) draws one in place of the last,
 * ask(x, y, passWall) asks the server for the one to a cell (again on the
 * same cell: cleared), through the walls or not (or a promise of it),
 * clear() takes it away. Of several asked, only the last is drawn, and
 * none once the board changed.
 */
export function mountLineOfFire(svg) {
    let shownFor = null;
    const asked = latest();
    const clear = () => {
        svg.querySelector('.board-line-of-fire')?.remove();
        shownFor = null;
    };
    const show = (trace) => {
        clear();
        svg.querySelector('#board-step-square')?.before(lineOfFire(trace));
    };
    return {
        show,
        clear() {
            asked();
            clear();
        },
        async ask(x, y, passWall = false) {
            const isLast = asked();
            if (shownFor === `${x},${y}`) {
                clear();
                return;
            }
            const through = await passWall;
            if (!isLast()) {
                return;
            }
            const response = await fetch(`api/map/line_of_fire.php?x=${x}&y=${y}&passWall=${through ? 1 : 0}`);
            const trace = response.ok ? await response.json() : null;
            if (!isLast()) {
                return;
            }
            // No tiles: a cell next to the character
            if (!trace?.tiles?.length) {
                clear();
                return;
            }
            show(trace);
            shownFor = `${x},${y}`;
        },
    };
}
