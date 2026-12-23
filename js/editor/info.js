/*
 * What lies on a cell (the magnifying glass): each thing with its delete
 * button, and the scenery object it belongs to, outlined on the board with
 * the cells where a piece is missing.
 */

import { confirm } from '../board/dialog.js';
import { element } from '../board/dom.js';
import { cellPath, node } from '../board/svg.js';
import { request } from './server.js';

const cellsPath = (cells) => cells.map((cell) => cellPath(...cell)).join('');

export class CellInfo {
    constructor(canvas) {
        this.canvas = canvas;
        this.object = null;
        this.panel = document.getElementById('tile-info');
        this.panel.addEventListener('click', (event) => {
            if (event.target === this.panel || event.target.closest('.closeButton')) {
                this.close();
            }
        });
        canvas.addLayer((data) => this.outline(data));
    }

    close() {
        this.panel.style.display = 'none';
    }

    async show([x, y]) {
        const { things } = await request('cell', { x, y });
        const object = things.find((thing) => thing.type === 'objet');
        this.object = object ? { ...object, data: this.canvas.data } : null;
        this.canvas.drawLayers();
        document.getElementById('info-display').replaceChildren(...things.map((thing) => (thing === object ? this.objectRow(thing, { x, y }) : this.row(thing, { x, y }))));
        this.panel.style.display = 'flex';
    }

    row(thing, cell) {
        const row = element('div', 'info-row');
        // A shade goes one level at a time, as it was put
        const remove = element('button', 'delete-btn', thing.type === 'ombre' ? 'Éclaircir' : 'Supprimer');
        remove.addEventListener('click', () => this.remove({ ...cell, type: thing.type }));
        row.append(element('span', '', `Type: ${thing.type}, Name: ${thing.name}, Params: ${thing.params || 'N/A'}`), remove);
        return row;
    }

    objectRow(object, cell) {
        const row = element('div', 'info-row info-row--objet');
        const text = element('span');
        text.append(element('strong', '', 'Objet :'), ` ${object.name}`, element('br'), element('em', '', object.params || 'N/A'));
        row.append(text);
        if (object.missing.length) {
            const complete = element('button', 'object-complete-btn', `Compléter (${object.missing.length})`);
            complete.addEventListener('click', async () => {
                complete.disabled = true;
                await this.canvas.change('complete', { ...cell, piece: object.piece });
                this.close();
            });
            row.append(complete);
        }
        return row;
    }

    /* A refused erase says why (a protected building…); confirmed, it is asked again with force */
    async remove(layer) {
        const { refusals } = await request('erase', layer);
        this.close();
        if (refusals.length && await confirm(`${refusals.join('\n')} — supprimer quand même ?`)) {
            await request('erase', { ...layer, force: true });
        }
        await this.canvas.refresh();
    }

    // Until the board changes: the object may no longer be the same
    outline(data) {
        if (this.object?.data !== data) {
            return [];
        }
        return [
            node('path', { class: 'scenery-outline', d: cellsPath(this.object.cells) }),
            node('path', { class: 'scenery-hole', d: cellsPath(this.object.missing) }),
        ];
    }
}
