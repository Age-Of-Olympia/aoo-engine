/*
 * The new board in play: it draws what api/board/view.php sends and the
 * view follows the character through the viewBox. A step slides the board
 * one cell at once and goes through api/board/move.php (the game's step
 * rules): moved, the board reads its data again and is drawn in its new
 * place, else it slides back; a question (dig bare-handed,
 * jump, a choice) opens a dialog and the answer goes with the same step
 * again. A click on a cell looks at it; on one of the eight around the
 * character it also shows the step arrow, a second click takes the step.
 */

import { showAdminCoords } from './admin-coords.js';
import { failure, fetchBoard, postAction, postStep } from './api.js';
import { LEVEL_SCALE } from './below.js';
import { BuildPicker } from './build-picker.js';
import { refreshCounters, showCharacter } from './counters.js';
import { ask, askText } from './dialog.js';
import { element } from './dom.js';
import { CHARACTERS, drawBoard, slideBoard } from './draw.js';
import { ARROW_LIFT, viewBoxOf } from './overlays.js';
import { mountLineOfFire } from './line-of-fire.js';
import { actionReport, deathReports, rollsDice, ruleMessage, traceOf } from './message.js';
import { motionOff } from './motion.js';
import { createSelection } from './selection-control.js';
import { showResult, withDice } from './sheet.js';
import { TILE, cellAt, cellLeft, cellTop, imageSize, node } from './svg.js';
import { latest } from './latest.js';
import { addTutorialHooks, tutorialActed, tutorialFollows, tutorialMoved } from './tutorial-hooks.js';

/* Where the arrows already have a use, or while something covers the board */
const ARROWS_TAKEN = 'input, textarea, select, [contenteditable], [role="radiogroup"]';
const covered = () => document.querySelector('dialog[open], #hud-action-modal:not([hidden])') !== null;

const STEP_KEYS = { ArrowUp: [0, 1], ArrowDown: [0, -1], ArrowLeft: [-1, 0], ArrowRight: [1, 0] };

// The page's skeleton gives way to a board already whole, or as far as this lets it come
const FIRST_PICTURES_MS = 1500;
const picturesOf = ({ background, placed, entities }) => {
    const pictures = new Set([background, ...placed.map((cell) => cell.image), ...entities.map((entity) => entity.avatar)].filter(Boolean));
    return Promise.race([
        Promise.all([...pictures].map(imageSize)),
        new Promise((resolve) => setTimeout(resolve, FIRST_PICTURES_MS)),
    ]);
};

/** The board in play: its data, its drawing, steps, actions, the step arrow. */
class BoardPlay {
    constructor(svg, status, panels, hooks) {
        this.svg = svg;
        this.status = status;
        this.hooks = hooks;
        this.board = null;
        this.options = new Set();
        this.moving = false;
        // A redraw asked while the character moves waits for the step's end
        this.missed = false;
        this.asked = latest();
        this.painted = Promise.resolve();
        this.aimed = null;
        this.lineOfFire = mountLineOfFire(svg);
        this.selection = createSelection(panels, {
            act: (card, action) => this.act(card, action),
            // What lies on one's own cell, picked up (pickup.php answers a sentence)
            pick: (fields) => this.pick(fields),
            // The passage under one's feet: a step onto one's own cell
            takePassage: () => this.step(0, 0),
        }, () => this.board?.weather?.label ?? '');
    }

    /* The board read again and drawn. A board read before a step would put
     * the character back: during one, it is read again once the step is over */
    async redraw() {
        if (this.moving) {
            this.missed = true;
            return;
        }
        const isLast = this.asked();
        // The page comes with the character's values: asked for from the second board on
        if (this.board) {
            refreshCounters();
        }
        let next;
        try {
            next = await fetchBoard(this.asks().projection);
        } catch (error) {
            // The page says so when there is no board at all (page.js)
            if (!this.board) {
                throw error;
            }
            this.tell({ message: failure(error) });
            return;
        }
        if (this.moving) {
            this.missed = true;
        } else if (isLast()) {
            await this.show(next);
        }
    }

    // What a request tells the server of the page: the levels it shows, the last event its feed has
    asks() {
        return { projection: this.hooks.projection?.wanted() ?? false, feedLogId: this.hooks.lastEvent() };
    }

    /* All that a step or an action changed, come with its result. Older
     * boards still on their way are dropped */
    async showScene({ board, character, cell, feedChanged }) {
        this.asked();
        this.missed = false;
        await this.show(board);
        showCharacter(character);
        if (feedChanged) {
            this.hooks.onEvents();
        }
        if (cell) {
            this.selection.showOwnCell(cell);
        }
    }

    async show(next) {
        if (!this.board) {
            await picturesOf(next);
        }
        this.lineOfFire.clear();
        this.board = next;
        this.options = new Set(next.options);
        await this.paint();
    }

    /* The board as it is known, drawn flat then tilted again if it was; one
     * drawing after the other, as each waits for its images' sizes */
    paint() {
        this.painted = this.painted.catch(() => {}).then(async () => {
            this.hooks.projection?.beforeRedraw();
            await this.draw();
            this.svg.setAttribute('viewBox', viewBoxOf(this.board.sight, this.options).join(' '));
            this.hooks.projection?.afterRedraw(this.board);
        });
        return this.painted;
    }

    // The character's own entity: the one of a character type on the cell in the middle
    viewerId() {
        const { sight, entities } = this.board;
        return entities.find((entity) => entity.x === sight.x && entity.y === sight.y && CHARACTERS.includes(entity.type))?.id ?? 0;
    }

    async draw() {
        await drawBoard(this.svg, this.board, this.options);
        addTutorialHooks(this.svg, this.board, this.viewerId());
        // A cell being chosen for a build stays over the board drawn again
        if (this.picker) {
            this.svg.append(this.pickerLayer);
            this.picker.board = this.board;
            this.picker.draw();
        }
    }

    /**
     * Chooses the cell for a build from the inventory (`pending`: the
     * action, the item, its form and picture, for whom), then builds there.
     */
    pickBuildCell(pending) {
        this.picker?.leave();
        this.aim(null);
        this.pickerLayer = node('g', { id: 'board-build-picker' });
        this.svg.append(this.pickerLayer);
        this.picker = new BuildPicker(pending, this.board, this.pickerLayer, (x, y) => this.perform({
            action: pending.action, itemId: pending.itemId, buildX: x, buildY: y, buildFor: pending.buildFor ?? 'self',
        }, null), () => {
            this.picker = null;
            this.pickerLayer.remove();
        });
        this.picker.start();
    }

    // What the server said of a step: deaths, its message, then what the biomes and the ground did
    tell({ deathReports: deaths = [], message = '', biomeNotices = [], notices = [] } = {}) {
        const said = [...deathReports(deaths), ...(message ? [message] : []), ...[...biomeNotices, ...notices].map(ruleMessage)];
        this.status.replaceChildren(...said.flatMap((line, i) => (i ? [element('br'), line] : [line])));
    }

    /* A step, its questions answered (dig bare-handed, jump, a choice) and
     * sent again with the answer. The board slides without waiting for the
     * server, unless the cell is known to be blocked, and slides back when
     * the character has not moved */
    async step(dx, dy) {
        // The projection is only a view: no step from it
        if (!this.board || this.moving || this.hooks.projection?.tilted()) {
            return;
        }
        this.moving = true;
        try {
            this.aim(null);
            this.tell();
            const request = { x: this.board.sight.x + dx, y: this.board.sight.y + dy };
            let { result, slid } = await this.attempt(request, this.blocked(request) ? null : [dx, dy]);
            while (result.status === 'asks') {
                const answer = await ask(result.question);
                if (answer === null) {
                    return;
                }
                request[result.question.field] = answer;
                ({ result, slid } = await this.attempt(request, [dx, dy]));
            }
            await this.stepped(result, slid);
        } catch (error) {
            this.tell({ message: failure(error) });
            // Slid or not, the board goes back to what the server knows
            this.missed = true;
        } finally {
            this.moving = false;
            if (this.missed) {
                this.missed = false;
                this.redraw();
            }
        }
    }

    blocked({ x, y }) {
        return this.board.blocked.some(([bx, by]) => bx === x && by === y);
    }

    // Asks for a step, the board sliding by `delta` meanwhile; `slid`: when the slide ends. Not moved, it is undone first
    async attempt(request, delta) {
        const slide = delta && (delta[0] || delta[1]) ? slideBoard(this.svg, delta, this.viewerId()) : null;
        tutorialFollows(slide?.finished);
        let moved = false;
        try {
            const result = await this.waiting(postStep({ ...request, ...this.asks() }));
            moved = result.status === 'moved';
            return { result, slid: slide?.finished };
        } finally {
            if (slide && !moved) {
                const undone = slide.back();
                tutorialFollows(undone);
                await undone;
            }
        }
    }

    /* A step the server is slow to answer: past 600 ms, a small gear
     * turns on the character's cell until the answer (js/hud.js) */
    async waiting(answer) {
        const { sight } = this.board;
        const gear = node('image', {
            id: 'board-step-pending', href: 'img/ui/view/gear.webp', width: 20, height: 20,
            x: cellLeft(sight.x) + 30, y: cellTop(sight.y), 'pointer-events': 'none',
            style: 'transform-box: fill-box; transform-origin: center',
        });
        const late = setTimeout(() => {
            this.svg.append(gear);
            if (!motionOff()) {
                gear.animate([{ transform: 'rotate(0deg)' }, { transform: 'rotate(360deg)' }], { duration: 1000, iterations: Infinity });
            }
        }, 600);
        try {
            return await answer;
        } finally {
            clearTimeout(late);
            gear.remove();
        }
    }

    async stepped(result, slid) {
        if (result.status === 'died') {
            // The death screen is armed: the game's page shows it
            location.href = 'index.php';
            return;
        }
        this.tell(result);
        if (result.scene) {
            // The new board, no sooner than the slide's end
            await slid;
            await this.showScene(result.scene);
            if (result.status === 'moved') {
                tutorialMoved(this.board.sight);
            }
            this.hooks.onMoved();
        }
    }

    /* An action from the card: its text first when it carries one; the
     * result in the HUD's sheet, dice first when it rolls some; the board
     * and the card read again (wounds, a building gone…) */
    async act(card, action, request = null) {
        const body = request ?? { action: action.name, targetId: card.id, seenAt: card.at };
        if (!request && action.askText) {
            const text = await askText(action.askText.label, action.askText.default);
            if (text === null) {
                return;
            }
            body.text = text;
        }
        if (await this.perform(body, () => this.act(card, action, body))) {
            await this.selection.lookAgain(card.id);
        }
    }

    /**
     * Runs the action `body`, its result in the sheet (`replay` behind
     * « Refaire ») and the board drawn again. True when it ran.
     */
    async perform(body, replay) {
        let ran = false;
        let trace = null;
        let scene = null;
        const refused = (message) => ({ nodes: [element('div', 'action-blocked', message)], rolls: false });
        const nodes = await withDice(async () => {
            let result;
            try {
                result = await postAction({ ...body, ...this.asks() });
            } catch (error) {
                return refused(failure(error));
            }
            ran = result.status === 'ran';
            scene = result.scene;
            trace = ran ? traceOf(result.report) : null;
            return ran
                ? { nodes: [...deathReports(result.deathReports), ...actionReport(result.report)], rolls: rollsDice(result.report) }
                : refused(result.message);
        });
        showResult(nodes, ran ? replay : null);
        if (ran) {
            tutorialActed(body.action);
            // During a step, the board is read again once it is over
            await (this.moving || !scene ? this.redraw() : this.showScene(scene));
            // A shot's line of fire, once the board is drawn again
            if (trace) {
                this.lineOfFire.show(trace);
            }
        }
        return ran;
    }

    async pick(fields) {
        try {
            const response = await fetch('pickup.php', { method: 'POST', body: new URLSearchParams(fields) });
            this.tell({ message: await response.text() });
        } catch (error) {
            this.tell({ message: failure(error) });
            return;
        }
        await this.redraw();
        await this.selection.lookAgain(0);
    }

    // The step arrow over a cell around the character, or hidden
    aim(cell) {
        if (!this.board) {
            return;
        }
        this.aimed = cell;
        const square = this.svg.querySelector('#board-step-square');
        const arrow = this.svg.querySelector('#board-step-arrow');
        for (const mark of [square, arrow]) {
            mark.setAttribute('visibility', cell ? 'visible' : 'hidden');
        }
        if (cell) {
            const { x, y, size } = this.stepMark(cell);
            for (const [name, value] of [['x', x], ['y', y], ['width', size], ['height', size]]) {
                square.setAttribute(name, value);
                arrow.setAttribute(name, name === 'y' ? y - ARROW_LIFT * size / TILE : value);
            }
        }
    }

    /* Where the step's mark goes: on the cell, or for a jump from an empty
     * cell, on the cell it lands on, where the shrunk level below shows it (below.js) */
    stepMark([x, y]) {
        const { sight, landings = [] } = this.board;
        const depth = landings.find(([lx, ly]) => lx === x && ly === y)?.[2] ?? 0;
        const scale = LEVEL_SCALE ** depth;
        const [cx, cy] = [cellLeft(sight.x) + TILE / 2, cellTop(sight.y) + TILE / 2];
        return { x: cx + scale * (cellLeft(x) - cx), y: cy + scale * (cellTop(y) - cy), size: TILE * scale };
    }

    /* A click looks at the cell; on one of the eight around the character
     * it shows the step arrow there unless the step would be refused, and
     * a second click on it takes the step */
    // A right click selects the cell and traces the line of fire to it: what one traces is what one hits
    async traceTo(event) {
        event.preventDefault();
        if (!this.board) {
            return;
        }
        const cell = cellAt(this.svg, event);
        // An admin also gets the cell's coordinates and a way to teleport there
        if (this.board.admin) {
            showAdminCoords(cell, this.board.sight, event, async () => {
                await this.redraw();
                this.hooks.onMoved();
                this.hooks.onChanged();
            });
        }
        const card = await this.selection.look(...cell);
        // Through the walls when an action on the target passes them
        await this.lineOfFire.ask(...cell, card?.actions.some((action) => action.passWall));
    }

    click(event) {
        if (!this.board) {
            return;
        }
        const cell = cellAt(this.svg, event);
        if (this.picker) {
            this.picker.click(cell);
            return;
        }
        const [dx, dy] = [cell[0] - this.board.sight.x, cell[1] - this.board.sight.y];
        if (this.aimed && this.aimed[0] === cell[0] && this.aimed[1] === cell[1]) {
            this.aim(null);
            this.step(dx, dy);
            return;
        }
        const blocked = this.blocked({ x: cell[0], y: cell[1] });
        const tilted = this.hooks.projection?.tilted() ?? false;
        this.aim(Math.max(Math.abs(dx), Math.abs(dy)) === 1 && !blocked && !tilted ? cell : null);
        this.selection.look(...cell);
    }

    // A display option switched (map-controls.js): drawn again at once
    async switchOption({ option, on }) {
        on ? this.options.add(option) : this.options.delete(option);
        if (this.board) {
            await this.paint();
        }
    }
}

/**
 * Draws the board in `svg` and plays it; the selection lives in
 * `panels.strip` and `panels.actions`, `status` tells what the server
 * answered. Hooks: onMoved after a step, onChanged after anything that
 * changes the feeds, onEvents when the events feed has news since
 * lastEvent(), `projection` around a redraw.
 */
export async function loadBoard(svg, status, panels, {
    onMoved = () => {}, onChanged = () => {}, onEvents = onChanged, lastEvent = () => 0, projection = null,
} = {}) {
    const play = new BoardPlay(svg, status, panels, { onMoved, onChanged, onEvents, lastEvent, projection });
    svg.addEventListener('click', (event) => {
        // The click a long press ends with is not one
        if (Date.now() > pressedUntil) {
            play.click(event);
        }
    });
    svg.addEventListener('contextmenu', (event) => {
        // On Android a long press also opens the menu: the press has traced already
        if (Date.now() < pressedUntil) {
            event.preventDefault();
            return;
        }
        play.traceTo(event);
    });
    svg.addEventListener('pointermove', (event) => play.picker?.hover(cellAt(svg, event)));
    // On a touch screen, a long press (half a second without moving) traces it
    let pressTimer = null;
    let pressedUntil = 0;
    svg.addEventListener('touchstart', (event) => {
        const [touch] = event.touches;
        clearTimeout(pressTimer);
        pressTimer = setTimeout(() => {
            pressedUntil = Date.now() + 800;
            const cell = cellAt(svg, touch);
            play.lineOfFire.ask(...cell);
        }, 500);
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
    document.addEventListener('board:option', ({ detail }) => play.switchOption(detail));
    // Tilted, the step's mark goes: the projection is only a view
    document.addEventListener('board:tilted', () => play.aim(null));

    await play.redraw();
    // A tutorial drives the selection itself: looking at a cell behind its back would validate steps not taken
    if (!play.board.tutorial) {
        play.selection.reopen(play.board.sight);
    }

    return {
        // The cell in the strip again (one's message of the day shows on one's card)
        refreshSelection: () => play.selection.lookAgain(),
        redraw: () => play.redraw(),
        // A build from the inventory: its cell chosen on the board
        pickBuildCell: (pending) => play.pickBuildCell(pending),
        // An action on oneself from a screen in the panel (equipping…): its result in the sheet, the card looked at again
        async actOnSelf(body, replay) {
            if (await play.perform(body, replay)) {
                await play.selection.lookAgain();
            }
        },
        // After something done elsewhere (a screen in the panel): the board, the counters, the feeds, the card
        async refresh() {
            await play.redraw();
            onChanged();
            await play.selection.lookAgain();
        },
    };
}
