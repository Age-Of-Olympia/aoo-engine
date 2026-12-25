/* The keyboard over the board: the arrows move the camera, the tool stays in hand. */

/** Where a key is a character or a choice, not a shortcut. */
export const TYPED_IN = 'input, textarea, select';

/** Whether a question or the cell panel covers the board: the keys are theirs. */
export const covered = () => document.querySelector('dialog[open]') !== null || document.getElementById('tile-info').style.display === 'flex';

const STEP = 5;
const DIRECTIONS = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, 1], ArrowDown: [0, -1] };

/** `move` is told by how many cells, and answered once the board is there; Shift moves by one. */
export function mountArrows(move) {
    let moving = false;
    document.addEventListener('keydown', async (event) => {
        const direction = DIRECTIONS[event.key];
        if (!direction || event.ctrlKey || event.altKey || event.metaKey || event.target.closest(TYPED_IN) || covered()) {
            return;
        }
        event.preventDefault();
        if (moving) {
            return;
        }
        moving = true;
        try {
            await move(direction.map((way) => way * (event.shiftKey ? 1 : STEP)));
        } finally {
            moving = false;
        }
    });
}
