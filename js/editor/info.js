/*
 * What lies on a cell (the magnifying glass): each thing with a delete
 * button of its own, and the scenery object it belongs to, outlined on the board with
 * the cells where a piece is missing.
 */

import { confirm } from '../board/dialog.js';
import { element } from '../board/dom.js';
import { cellPath, node } from '../board/svg.js';
import { request } from './server.js';

// What each layer the server lists is called in the palette
const LAYERS = {
    map_tiles: 'Sol', map_triggers: 'Déclencheur', map_dialogs: 'Dialogue', map_elements: 'Élément', map_marks: 'Marque', map_materials: 'Matière',
    map_foregrounds: 'Décor', ressource: 'Ressource', plante: 'Plante', route: 'Route', buildings: 'Bâtiment', objet_pose: 'Objet posé', ombre: 'Ombre',
};
// Linked records: « Annuler » does not bring them back
const LASTING = ['map_foregrounds', 'ressource', 'plante', 'route', 'buildings', 'objet_pose'];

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
        // Closed first: the tool stays in hand (this one listens before the palette)
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && this.opened && !document.querySelector('dialog[open]')) {
                event.stopImmediatePropagation();
                this.close();
            }
        });
        canvas.addLayer((data) => this.outline(data));
    }

    get opened() {
        return this.panel.style.display === 'flex';
    }

    close() {
        this.panel.style.display = 'none';
    }

    async show([x, y]) {
        const { things } = await request('cell', { x, y });
        const object = things.find((thing) => thing.type === 'objet');
        this.object = object ? { ...object, data: this.canvas.data } : null;
        this.canvas.drawLayers();
        const rows = things.map((thing) => (thing === object ? this.objectRow(thing, { x, y }) : this.row(thing, { x, y })));
        this.panel.querySelector('h3').textContent = `Case ${x},${y} (z ${this.canvas.data.sight.z})`;
        document.getElementById('info-display').replaceChildren(...(rows.length ? rows : [element('p', '', 'Case vide.')]));
        this.panel.style.display = 'flex';
        this.panel.querySelector('.closeButton').focus();
    }

    row(thing, cell) {
        const row = element('div', 'info-row');
        // A shade goes one level at a time, as it was put
        const remove = element('button', 'delete-btn', thing.type === 'ombre' ? 'Éclaircir' : 'Supprimer');
        remove.addEventListener('click', () => this.remove({ ...cell, type: thing.type, id: thing.id }, thing.name));
        const text = element('span');
        text.append(element('strong', '', LAYERS[thing.type] ?? thing.type), ` ${thing.name}`, ...(thing.params ? [' ', element('small', '', thing.params)] : []));
        row.append(text, remove);
        return row;
    }

    objectRow(object, cell) {
        const row = element('div', 'info-row info-row--objet');
        const text = element('span');
        text.append(element('strong', '', 'Figure'), ` ${object.name}`, ...(object.params ? [element('br'), element('small', '', object.params)] : []));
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
    async remove(thing, name) {
        const lasting = LASTING.includes(thing.type);
        if (lasting && !await confirm(`Supprimer « ${name} » ? « Annuler » ne pourra pas le rendre.`, { lasting })) {
            return;
        }
        const { refusals } = await this.canvas.send('erase', thing);
        this.close();
        if (refusals.length && await confirm(`${refusals.join('\n')} : supprimer quand même ?`, { lasting })) {
            await this.canvas.send('erase', { ...thing, force: 1 });
        }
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
