/*
 * The reach radar, as js/reach-radar.js draws it on the current board:
 * while an action waits for its second click (action-hint.js), the cells up
 * to its target say what the player's own dice can do there. Green: the
 * threshold is always reached, orange: it depends on the dice, red: never.
 */

import { latest } from './latest.js';
import { TILE, cellLeft, cellTop, node } from './svg.js';

const COLORS = { certain: 'rgb(30, 150, 50)', possible: 'rgb(245, 150, 0)', impossible: 'rgb(200, 20, 30)' };

const asked = latest();
const hidden = () => document.querySelector('.hud-layer[data-option="hideReachRadar"]')?.classList.contains('hud-layer--on');
const erase = () => document.querySelector('.board-reach')?.remove();

/* The tint alone takes the colour of the ground (red on sand reads as
 * orange): a plain dot on each cell keeps the three colours apart. */
function marks({ x, y, outlook }, isTarget) {
    const [left, top, color] = [cellLeft(x), cellTop(y), COLORS[outlook]];
    const tint = node('rect', {
        x: left, y: top, width: TILE, height: TILE, fill: color, 'fill-opacity': 0.3, stroke: isTarget ? color : 'none', 'stroke-width': 5,
    });
    return isTarget ? [tint] : [tint, node('circle', {
        cx: left + TILE / 2, cy: top + TILE / 2, r: TILE / 8, fill: color, stroke: 'white', 'stroke-width': 1.5,
    })];
}

export function clearReach() {
    asked();
    erase();
}

/** The radar of `action` on the entity `targetId`; gives back what it says of the target, in words, or null. */
export async function showReach(action, targetId) {
    const isLast = asked();
    erase();
    if (hidden()) {
        return null;
    }
    const response = await fetch(`api/map/reach_radar.php?${new URLSearchParams({ action, targetId })}`);
    const radar = response.ok ? await response.json() : null;
    if (!radar || !isLast()) {
        return null;
    }
    const drawn = node('g', { class: 'board-reach', 'pointer-events': 'none' });
    drawn.append(...radar.cells.flatMap((cell, i) => marks(cell, i === radar.cells.length - 1)));
    document.getElementById('board-step-square')?.before(drawn);
    return radar.label;
}
