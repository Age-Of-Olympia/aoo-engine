/*
 * The editor's board: the new board's drawing around the editor's camera,
 * and over it what the tools draw (biomes, an outline, a zone, an object's
 * cells). Each tool gives a layer: a function from the board's data to SVG
 * nodes, drawn again after every change.
 */

import { fetchEditorBoard } from '../board/api.js';
import { drawBoard } from '../board/draw.js';
import { node, sightBox } from '../board/svg.js';
import { Refusal, request } from './server.js';

export class EditorCanvas {
    /** `onData` is told of the board's data each time the server sends it, `say` of what the server answers a change. */
    constructor(svg, { onData, say }) {
        this.svg = svg;
        this.onData = onData;
        this.say = say;
        this.data = null;
        this.layers = [];
        // The editor numbers the cells in its own tool: no border
        this.options = new Set(['hideBoardCoords']);
        this.over = node('g', { id: 'editor-layers', 'pointer-events': 'none' });
        this.asked = 0;
    }

    addLayer(layer) {
        this.layers.push(layer);
    }

    /** The board after a change; of two asked at once, only the last is drawn. Not loaded, it says why and stays as it was. */
    async refresh() {
        const asked = ++this.asked;
        let data;
        try {
            data = await fetchEditorBoard();
        } catch (error) {
            this.say({ refusals: [`Le plateau ne charge pas : ${error.message}`] });
            return;
        }
        if (asked === this.asked) {
            this.data = data;
            await this.draw();
            this.onData(data);
        }
    }

    /** Asks for a change, says what the server answers and draws the board again; false when all of it was refused. */
    async change(name, body) {
        try {
            this.say(await request(name, body));
        } catch (refusal) {
            if (!(refusal instanceof Refusal)) {
                throw refusal;
            }
            this.say({ refusals: [refusal.message] });
            return false;
        }
        await this.refresh();
        return true;
    }

    async draw() {
        await drawBoard(this.svg, this.data, this.options);
        this.svg.setAttribute('viewBox', sightBox(this.data.sight).join(' '));
        this.svg.append(this.over);
        this.drawLayers();
    }

    /** Only what the tools draw, the board under it untouched. */
    drawLayers() {
        if (this.data) {
            this.over.replaceChildren(...this.layers.flatMap((layer) => layer(this.data)));
        }
    }

    /** Shows or hides the ⛔ on the cells a step is refused on; true when shown. */
    async toggleBlocked() {
        const shown = !this.options.delete('showBlockedTiles');
        if (shown) {
            this.options.add('showBlockedTiles');
        }
        await this.draw();
        return shown;
    }
}
