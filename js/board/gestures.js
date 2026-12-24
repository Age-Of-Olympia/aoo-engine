/*
 * What the player's hand does on the board, as intentions: `click` a cell,
 * `trace` the line of fire to it (right click, long press), `hover` it,
 * `step` with the arrows. They answer `play` (board.js).
 */

import { cellAt } from './svg.js';

const LONG_PRESS_MS = 500;
// The click and the menu a long press ends with, on some phones, are not gestures of their own
const AFTER_PRESS_MS = 800;
const STEP_KEYS = { ArrowUp: [0, 1], ArrowDown: [0, -1], ArrowLeft: [-1, 0], ArrowRight: [1, 0] };
/* Where the arrows already have a use, or while something covers the board */
const ARROWS_TAKEN = 'input, textarea, select, [contenteditable], [role="radiogroup"]';

export function mountGestures(svg, play, covered) {
    let pressTimer = null;
    let pressedUntil = 0;
    svg.addEventListener('click', (event) => {
        if (Date.now() > pressedUntil) {
            play.click(cellAt(svg, event));
        }
    });
    svg.addEventListener('contextmenu', (event) => {
        event.preventDefault();
        // On some phones the menu's own delay is shorter: it traces, the press does not again
        clearTimeout(pressTimer);
        if (Date.now() > pressedUntil) {
            play.trace(cellAt(svg, event), event);
        }
    });
    svg.addEventListener('pointermove', (event) => play.hover(() => cellAt(svg, event)));
    // On a touch screen, a long press (without moving) traces the line of fire
    svg.addEventListener('touchstart', (event) => {
        const [touch] = event.touches;
        clearTimeout(pressTimer);
        pressTimer = setTimeout(() => {
            pressedUntil = Date.now() + AFTER_PRESS_MS;
            play.press(cellAt(svg, touch));
        }, LONG_PRESS_MS);
    }, { passive: true });
    for (const end of ['touchend', 'touchmove', 'touchcancel']) {
        svg.addEventListener(end, () => clearTimeout(pressTimer), { passive: true });
    }
    document.addEventListener('keydown', (event) => {
        const delta = STEP_KEYS[event.key];
        const modified = event.altKey || event.ctrlKey || event.metaKey || event.shiftKey;
        if (delta && !modified && !event.defaultPrevented && !event.target.closest?.(ARROWS_TAKEN) && !covered()) {
            event.preventDefault();
            play.step(...delta);
        }
    });
}
