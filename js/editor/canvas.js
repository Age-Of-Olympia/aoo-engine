/*
 * The editor's board: the new board's drawing around the editor's camera,
 * and over it what the tools draw (biomes, an outline, a zone, an object's
 * cells). Each tool gives a layer: a function from the board's data to SVG
 * nodes, drawn again after every change.
 */

import { failure, fetchEditorBoard } from '../board/api.js';
import { drawBoard } from '../board/draw.js';
import { latest } from '../board/latest.js';
import { cellPath, node, sightBox } from '../board/svg.js';
import { Refusal, request, showing } from './server.js';

export class EditorCanvas {
    /**
     * `onData` is told of the board's data each time the server sends it,
     * `say` of what the server answers a change, `onElsewhere` that the
     * camera is on another plan or level: the page has to load again.
     */
    constructor(svg, { onData, say, onElsewhere }) {
        this.svg = svg;
        this.onData = onData;
        this.say = say;
        this.onElsewhere = onElsewhere;
        this.data = null;
        this.layers = [];
        // The editor numbers the cells in its own tool: no border
        this.options = new Set(['hideBoardCoords']);
        this.over = node('g', { id: 'editor-layers', 'pointer-events': 'none' });
        // The cell under the pointer, moved without drawing the rest
        this.pointed = node('path', { class: 'pointed-cell', 'pointer-events': 'none' });
        svg.addEventListener('mouseleave', () => this.pointed.removeAttribute('d'));
        this.asked = latest();
        // Asked of the server, not drawn yet
        this.changes = [];
        this.burst = false;
    }

    addLayer(layer) {
        this.layers.push(layer);
    }

    /** The board read again; of two asked at once, only the last is drawn. Not loaded, it says why and stays as it was. */
    async refresh() {
        const isLast = this.asked();
        let data;
        try {
            data = await fetchEditorBoard();
        } catch (error) {
            this.say({ refusals: [`Le plateau ne charge pas : ${failure(error)}`] });
            return;
        }
        if (isLast()) {
            await this.show(data);
        }
    }

    async show(data) {
        if (this.data && (this.data.sight.plan !== data.sight.plan || this.data.sight.z !== data.sight.z)) {
            this.onElsewhere();
            return;
        }
        this.data = data;
        showing(data.sight);
        this.changes = this.changes.filter((change) => change.waiting);
        await this.draw();
        this.onData(data);
    }

    /** Asks for a change, says what the server answers and draws the board it brings; its answer, null when all of it was refused. */
    async change(name, body, preview = []) {
        try {
            const answer = await this.send(name, body, preview);
            this.say(answer);
            return answer;
        } catch (refusal) {
            if (!(refusal instanceof Refusal)) {
                throw refusal;
            }
            this.say({ refusals: [refusal.message] });
            return null;
        }
    }

    /**
     * The same, its answer returned and its refusal thrown. `preview`, SVG
     * nodes, shows at once what the change will do, until a board that has
     * it is drawn. Of changes asked while others wait, any board may lack
     * one: once all are answered, the board is read again.
     */
    async send(name, body, preview = []) {
        const change = { preview, waiting: true };
        this.burst = this.changes.some((other) => other.waiting);
        this.changes.push(change);
        // A board on its way does not have this change
        this.asked();
        this.drawLayers();
        let board = null;
        try {
            const answer = await request(name, body);
            board = answer.board;
            return answer;
        } catch (error) {
            change.preview = [];
            throw error;
        } finally {
            change.waiting = false;
            if (!this.changes.some((other) => other.waiting)) {
                await (board && !this.burst ? this.show(board) : this.refresh());
            }
        }
    }

    async draw() {
        await drawBoard(this.svg, this.data, this.options);
        this.svg.setAttribute('viewBox', sightBox(this.data.sight).join(' '));
        this.svg.append(this.over, this.pointed);
        this.drawLayers();
    }

    point([x, y]) {
        this.pointed.setAttribute('d', cellPath(x, y));
    }

    /** Only what the tools draw, the board under it untouched. */
    drawLayers() {
        if (this.data) {
            this.over.replaceChildren(...this.layers.flatMap((layer) => layer(this.data)), ...this.changes.flatMap((change) => change.preview));
        }
    }

    /** Shows or hides the ⛔ on the cells a step is refused on; true when shown. */
    async toggleBlocked() {
        const shown = !this.options.delete('showBlockedTiles');
        if (shown) {
            this.options.add('showBlockedTiles');
        }
        if (this.data) {
            await this.draw();
        }
        return shown;
    }
}
