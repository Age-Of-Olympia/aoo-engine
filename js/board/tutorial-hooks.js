/*
 * The tutorial on the new board, for the transition. Its steps (the
 * tutorial_step_* tables) target the current board's markup: a cell
 * .case[data-coords="x,y"], the character #current-player-avatar, the
 * session's enemies .tutorial-enemy. While a tutorial runs, the new board
 * adds those same hooks, and tells the tutorial (js/tutorial,
 * window.tutorialUI) of its moves and actions as js/view.js and
 * TutorialGameIntegration.js do on the game's page.
 *
 * Once the new board is the only one, the steps take the new board's own
 * selectors (a migration) and this file goes.
 */

import { TILE, cellLeft, cellTop, node } from './svg.js';

const tutorial = () => (window.tutorialUI?.isActive ? window.tutorialUI : null);

/** The current board's hooks on the drawn board, while a tutorial runs; `viewerId` is the character's entity. */
export function addTutorialHooks(svg, board, viewerId) {
    if (!board.tutorial) {
        return;
    }
    const { minX, maxX, minY, maxY } = board.sight;
    const cells = node('g', { class: 'board-tutorial-hooks' });
    for (let y = maxY; y >= minY; y--) {
        for (let x = minX; x <= maxX; x++) {
            cells.append(node('rect', { class: 'case', 'data-coords': `${x},${y}`, x: cellLeft(x), y: cellTop(y), width: TILE, height: TILE, fill: 'transparent' }));
        }
    }
    svg.querySelector('#board-step-square')?.before(cells);
    const avatar = svg.querySelector(`.board-entities image[data-id="${viewerId}"]`);
    if (avatar) {
        avatar.id = 'current-player-avatar';
        avatar.classList.add('current-player');
        avatar.dataset.coords = `${board.sight.x},${board.sight.y}`;
    }
    for (const id of board.tutorial.enemies) {
        svg.querySelector(`.board-entities image[data-id="${id}"]`)?.classList.add('tutorial-enemy');
    }
    // The board moved under the highlights: they follow once it settled
    requestAnimationFrame(() => tutorial()?.highlighter?.updatePositions());
}

/** While the board slides, the highlights, drawn over the page, follow their cells until `slid`. */
export function tutorialFollows(slid) {
    if (!slid || !tutorial()) {
        return;
    }
    let moving = true;
    slid.finally(() => { moving = false; });
    const follow = () => {
        tutorial()?.highlighter?.updatePositions();
        if (moving) {
            requestAnimationFrame(follow);
        }
    };
    follow();
}

/** Whether the tutorial's current step leaves no walking, saying so: it holds the clicks itself, not the keys. */
export function tutorialHolds() {
    const mode = document.getElementById('tutorial-overlay')?.classList;
    const held = tutorial() && (mode?.contains('blocking')
        || (mode?.contains('semi-blocking') && !tutorial().allowedSelectors?.some((selector) => selector.includes('#go-rect'))));
    if (held) {
        tutorial().showBlockedInteractionWarning('Suivez les instructions du tutoriel.');
    }
    return Boolean(held);
}

/** A step taken: the tutorial checks it against its step. */
export const tutorialMoved = (sight) => tutorial()?.onMoved(`${sight.x},${sight.y}`);

/** An action that ran: the tutorial checks it against its step. */
export const tutorialActed = (name) => tutorial()?.notifyAction('action_used', { action_name: name });
