/*
 * The new board in play: it draws what api/board/view.php sends and the
 * view follows the character through the viewBox. A step goes through
 * api/board/move.php (the game's step rules): moved, the board reads its
 * data again and the view slides one cell; a question (dig bare-handed,
 * jump, a choice) opens a dialog and the answer goes with the same step
 * again. A click on a cell looks at it; on one of the eight around the
 * character it also shows the step arrow, a second click takes the step.
 */

import { fetchBoard, postAction, postStep } from './api.js';
import { showCounters } from './counters.js';
import { ask, askText } from './dialog.js';
import { element } from './dom.js';
import { CHARACTERS, drawBoard, slideView } from './draw.js';
import { ARROW_LIFT, viewBoxOf } from './overlays.js';
import { createSelection } from './selection-control.js';
import { showResult, withDice } from './sheet.js';
import { TILE, cellLeft, cellTop } from './svg.js';

const STEP_KEYS = { ArrowUp: [0, 1], ArrowDown: [0, -1], ArrowLeft: [-1, 0], ArrowRight: [1, 0] };

/**
 * Draws the board in `svg` and plays it; the selection lives in
 * `panels.strip` and `panels.actions`, `status` tells what the server
 * answered. Hooks: onMoved after a step, onChanged after anything that
 * changes the feeds, `projection` around a redraw.
 */
export async function loadBoard(svg, status, panels, { onMoved = () => {}, onChanged = () => {}, projection = null } = {}) {
    let board = null;
    let options = new Set();

    // step: the cell moved by, for the projection's slide
    async function redraw(step = null) {
        showCounters();
        const next = await fetchBoard();
        const tilted = projection?.beforeRedraw() ?? false;
        board = next;
        options = new Set(board.options);
        await drawBoard(svg, board, options);
        // Tilted, the projection slides its planes itself
        tilted ? svg.setAttribute('viewBox', viewBoxOf(board.sight, options).join(' ')) : slideView(svg, viewBoxOf(board.sight, options));
        const viewer = board.entities.find((entity) => entity.x === board.sight.x && entity.y === board.sight.y && CHARACTERS.includes(entity.type));
        projection?.afterRedraw(board, step, viewer?.id ?? 0);
    }

    /* Notices are the game's own HTML (biome names in colour…), as the
     * current board shows them */
    const tell = (html) => { status.innerHTML = html; };

    let moving = false;
    async function step(dx, dy) {
        if (moving) {
            return;
        }
        moving = true;
        aim(null);
        tell('');
        try {
            const request = { x: board.sight.x + dx, y: board.sight.y + dy };
            let result = await postStep(request);
            while (result.status === 'asks') {
                const answer = await ask(result.question);
                if (answer === null) {
                    return;
                }
                request[result.question.field] = answer;
                result = await postStep(request);
            }
            if (result.status === 'died') {
                // The death screen is armed: the game's page shows it
                location.href = 'index.php';
                return;
            }
            tell([result.deathReport, element('span', '', result.message).innerHTML, ...result.biomeNotices, ...result.notices].filter(Boolean).join('<br>'));
            if (result.status === 'moved' || result.paid) {
                await redraw(result.status === 'moved' ? [dx, dy] : null);
                onMoved();
                onChanged();
                selection.lookAtOwnCell(board.sight);
            }
        } finally {
            moving = false;
        }
    }

    /* An action from the card: its text first when it carries one; the
     * result in the HUD's sheet, dice first when it rolls some; the board
     * and the card read again (wounds, a building gone…) */
    async function act(card, action, request = null) {
        const body = request ?? { action: action.name, targetId: card.id, seenAt: card.at };
        if (!request && action.askText) {
            const text = await askText(action.askText.label, action.askText.default);
            if (text === null) {
                return;
            }
            body.text = text;
        }
        let ran = false;
        const html = await withDice(async () => {
            const result = await postAction(body);
            ran = result.status === 'ran';
            return ran ? result.deathReport + result.report : element('div', 'action-blocked', result.message).outerHTML;
        });
        showResult(html, ran ? () => act(card, action, body) : null);
        if (ran) {
            onChanged();
            await redraw();
            await selection.lookAgain(card.id);
        }
    }

    const selection = createSelection(panels, {
        act,
        // What lies on one's own cell, picked up (pickup.php answers a sentence)
        pick: async (fields) => {
            const response = await fetch('pickup.php', { method: 'POST', body: new URLSearchParams(fields) });
            tell(element('span', '', await response.text()).outerHTML);
            await redraw();
            await selection.lookAgain(0);
        },
        // The passage under one's feet: a step onto one's own cell
        takePassage: () => step(0, 0),
    }, () => board?.weather?.label ?? '');

    let aimed = null;
    function aim(cell) {
        aimed = cell;
        const arrow = svg.querySelector('#board-step-arrow');
        arrow.setAttribute('visibility', cell ? 'visible' : 'hidden');
        if (cell) {
            arrow.setAttribute('x', cellLeft(cell[0]));
            arrow.setAttribute('y', cellTop(cell[1]) - ARROW_LIFT);
        }
    }

    svg.addEventListener('click', (event) => {
        const point = new DOMPoint(event.clientX, event.clientY).matrixTransform(svg.getScreenCTM().inverse());
        const cell = [Math.floor(point.x / TILE), -Math.floor(point.y / TILE)];
        const [dx, dy] = [cell[0] - board.sight.x, cell[1] - board.sight.y];
        if (aimed && aimed[0] === cell[0] && aimed[1] === cell[1]) {
            aim(null);
            step(dx, dy);
            return;
        }
        const blocked = board.blocked.some(([x, y]) => x === cell[0] && y === cell[1]);
        aim(Math.max(Math.abs(dx), Math.abs(dy)) === 1 && !blocked ? cell : null);
        selection.look(...cell);
    });

    document.addEventListener('keydown', (event) => {
        const delta = STEP_KEYS[event.key];
        if (delta) {
            event.preventDefault();
            step(...delta);
        }
    });

    // A display option switched (map-controls.js): drawn again at once
    document.addEventListener('board:option', async ({ detail }) => {
        detail.on ? options.add(detail.option) : options.delete(detail.option);
        await drawBoard(svg, board, options);
        svg.setAttribute('viewBox', viewBoxOf(board.sight, options).join(' '));
    });

    await redraw();
    selection.reopen(board.sight);

    return {
        // The cell in the strip again (one's message of the day shows on one's card)
        refreshSelection: () => selection.lookAgain(),
        // After something done elsewhere (a screen in the panel): the board, the counters, the feeds, the card
        async refresh() {
            await redraw();
            onChanged();
            await selection.lookAgain();
        },
    };
}
