/*
 * The board on the page: the one owner of its data and of its drawing.
 * Whoever changes something hands it the new board (show) or asks it to
 * read it again (refresh); the last asked wins, and nothing is drawn under
 * a character who is moving (hold, release).
 */

import { fetchBoard } from './api.js';
import { LEVEL_SCALE } from './below.js';
import { CHARACTERS, drawBoard, slideBoard } from './draw.js';
import { latest } from './latest.js';
import { mountLineOfFire } from './line-of-fire.js';
import { motionOff } from './motion.js';
import { prepareWalks } from './monsters.js';
import { ARROW_LIFT, viewBoxOf } from './overlays.js';
import { TILE, cellLeft, cellTop, imageSize } from './svg.js';
import { addTutorialHooks } from './tutorial-hooks.js';

// The page's skeleton gives way to a board already whole, or as far as this lets it come
const FIRST_PICTURES_MS = 1500;
const APPEAR_MS = 200;
const picturesOf = ({ background, placed, entities }) => {
    const pictures = new Set([background, ...placed.map((cell) => cell.image), ...entities.map((entity) => entity.avatar)].filter(Boolean));
    return Promise.race([
        Promise.all([...pictures].map(imageSize)),
        new Promise((resolve) => setTimeout(resolve, FIRST_PICTURES_MS)),
    ]);
};

export class Stage {
    /**
     * `projection`: the hooks of the projection view (projection.js), if
     * any; `onFailure(error)`: a board that could not be read again.
     */
    constructor(svg, { projection = null, onFailure }) {
        this.svg = svg;
        this.projection = projection;
        this.onFailure = onFailure;
        this.board = null;
        this.options = new Set();
        this.aimed = null;
        this.held = false;
        // Asked to read the board again while held, and who waits for it
        this.missed = false;
        this.waiting = [];
        this.asked = latest();
        this.painted = Promise.resolve();
        this.lineOfFire = mountLineOfFire(svg);
        // Drawn over the board each time: a build's choice of cell
        this.over = null;
    }

    /** Nothing is read nor drawn until release(): a board read before a step would put the character back. */
    hold() {
        this.held = true;
    }

    release() {
        this.held = false;
        if (this.missed || this.waiting.length) {
            this.missed = false;
            const [read, waiting] = [this.refresh(), this.waiting.splice(0)];
            waiting.forEach((settle) => settle(read));
        }
    }

    /** The board read again and drawn; held, once released. Whether it could be read. */
    async refresh() {
        if (this.held) {
            this.missed = true;
            return new Promise((resolve) => { this.waiting.push(resolve); });
        }
        const isLast = this.asked();
        let next;
        try {
            next = await fetchBoard(this.projection?.wanted());
        } catch (error) {
            // The page says so itself when there is no board at all (page.js)
            if (!this.board) {
                throw error;
            }
            this.onFailure(error);
            return false;
        }
        if (this.held) {
            return this.refresh();
        }
        if (isLast()) {
            await this.draw(next);
        }
        return true;
    }

    /** A board come with what changed it, a step or an action: older ones still on their way are dropped. `walked`: the cells the monsters went through. */
    async show(next, walked = {}) {
        this.asked();
        await this.draw(next, walked);
    }

    async draw(next, walked = {}) {
        const first = !this.board;
        if (first) {
            await picturesOf(next);
        }
        this.lineOfFire.clear();
        await this.settled();
        const walk = prepareWalks(this.svg, this.board, next, walked, first ? 0 : this.viewerId());
        this.board = next;
        this.options = new Set(next.options);
        await this.paint();
        if (!this.tilted()) {
            walk();
        }
        if (first && !motionOff()) {
            // Its frame, as the moving layers lie beside the svg
            this.svg.closest('#svg-container').animate({ opacity: [0, 1] }, APPEAR_MS);
        }
    }

    /** A display option switched (map-controls.js): drawn again at once. */
    async switchOption({ option, on }) {
        on ? this.options.add(option) : this.options.delete(option);
        if (this.board) {
            await this.paint();
        }
    }

    /* The board as it is known, drawn flat then tilted again if it was; one
     * drawing after the other, as each waits for its images' sizes */
    paint() {
        this.painted = this.painted.catch(() => {}).then(async () => {
            this.projection?.beforeRedraw();
            await drawBoard(this.svg, this.board, this.options);
            addTutorialHooks(this.svg, this.board, this.viewerId());
            this.over?.(this.board);
            this.svg.setAttribute('viewBox', viewBoxOf(this.board.sight, this.options).join(' '));
            this.projection?.afterRedraw(this.board);
            // The mark is drawn hidden: shown again where the player aimed, if the step still can be
            this.aim(this.aimed && this.steppable(this.aimed) ? this.aimed : null);
        });
        return this.painted;
    }

    // The character's own entity: the one of a character type on the cell in the middle
    viewerId() {
        const { sight, entities } = this.board;
        return entities.find((entity) => entity.x === sight.x && entity.y === sight.y && CHARACTERS.includes(entity.type))?.id ?? 0;
    }

    /** Once the drawing under way, if any, is done: a slide moves what is on the page. */
    async settled() {
        await this.painted.catch(() => {});
    }

    /** Where the character stands, [x, y]. */
    here() {
        return [this.board.sight.x, this.board.sight.y];
    }

    /** Whether a step to that cell is known to be refused. */
    blocked([x, y]) {
        return this.board.blocked.some(([bx, by]) => bx === x && by === y);
    }

    /** Whether a click there may step: a cell around the character, not known to be refused. */
    steppable(cell) {
        const [x, y] = this.here();
        return Math.max(Math.abs(cell[0] - x), Math.abs(cell[1] - y)) === 1 && !this.blocked(cell) && !this.tilted();
    }

    /** Only a view: no step from a tilted board. */
    tilted() {
        return this.projection?.tilted() ?? false;
    }

    /** The board slides by one cell under the character, before the server answers (draw.js slideBoard). */
    slide(delta) {
        return slideBoard(this.svg, delta, this.viewerId());
    }

    /** The step arrow over a cell around the character, or hidden. */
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
}
