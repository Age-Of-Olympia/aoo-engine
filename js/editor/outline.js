/*
 * A biome's outline drawn corner by corner. Corners are cell corners: the
 * cell (x, y) spans the corners x to x+1 and y to y+1 (BiomeCellService).
 * A click on a corner picks it, the next one moves it.
 */

import { confirm, tell } from '../board/dialog.js';
import { TILE, node, pointAt } from '../board/svg.js';

const byId = (id) => document.getElementById(`biome-outline-${id}`);
const onBoard = ([x, y]) => [x * TILE, (1 - y) * TILE];

export class Outline {
    constructor(canvas) {
        this.canvas = canvas;
        this.chosen = false;
        this.corners = [];
        this.picked = null;
        this.inserting = false;
        this.target = byId('target');
        // No outline tool while the biomes are off
        if (this.target) {
            canvas.addLayer(() => this.layer());
            this.bind();
        }
    }

    bind() {
        const buttons = {
            load: () => this.set((this.target.selectedOptions[0].dataset.zone ?? '').split(/[\s;]+/).filter(Boolean).map((corner) => corner.split(',').map(Number))),
            remove: () => this.set(this.corners.filter((corner, i) => i !== this.picked)),
            insert: () => {
                this.inserting = true;
                this.show();
            },
            back: () => this.back(),
            clear: () => this.set([]),
            save: () => this.save(),
        };
        for (const [id, action] of Object.entries(buttons)) {
            byId(id).addEventListener('click', action);
        }
        const showNewFields = () => {
            byId('new').hidden = this.target.value !== '0';
            byId('load').hidden = this.target.value === '0';
        };
        this.target.addEventListener('change', showNewFields);
        showNewFields();
    }

    /** Its controls show with the tool, or while a draft is on the board. */
    choose(chosen) {
        this.chosen = chosen;
        if (this.target) {
            this.show();
        }
    }

    /** Whether corners not saved yet are on the board. */
    get drafted() {
        return this.corners.length > 0;
    }

    back() {
        this.set(this.corners.slice(0, -1));
    }

    /** The draft stays when the page loads again; it belongs to its plan. */
    state() {
        return { plan: this.canvas.data?.sight.plan, corners: this.corners, target: this.target?.value };
    }

    restore({ plan, corners, target }) {
        if (this.target && plan === document.getElementById('goto-plan').value && corners.length) {
            this.target.value = target;
            this.target.dispatchEvent(new Event('change'));
            this.set(corners);
        }
    }

    set(corners) {
        this.corners = corners;
        this.picked = null;
        this.inserting = false;
        this.show();
    }

    /** A click on the board: the nearest corner is added, picked, moved to, or inserted after the picked one. */
    click(event) {
        const point = pointAt(this.canvas.svg, event);
        const corner = [Math.round(point.x / TILE), Math.round(1 - point.y / TILE)];
        if (this.picked !== null && this.inserting) {
            this.corners.splice(++this.picked, 0, corner);
            this.inserting = false;
        } else if (this.picked !== null) {
            this.corners[this.picked] = corner;
            this.picked = null;
        } else {
            const at = this.corners.findIndex(([x, y]) => x === corner[0] && y === corner[1]);
            if (at === -1) {
                this.corners.push(corner);
            } else {
                this.picked = at;
            }
        }
        this.show();
    }

    show() {
        byId('controls').hidden = !this.chosen && this.corners.length === 0;
        byId('picked').hidden = this.picked === null;
        byId('count').textContent = this.status();
        this.canvas.drawLayers();
    }

    status() {
        if (this.corners.length === 0) {
            return 'Aucun coin.';
        }
        if (this.picked === null) {
            return `${this.corners.length} coin${this.corners.length > 1 ? 's' : ''} : ${this.corners.join('  ')}`;
        }
        const corner = this.corners[this.picked];
        return this.inserting
            ? `Cliquez la place du nouveau coin, après le coin ${corner}.`
            : `Coin ${corner} choisi : cliquez sa nouvelle place.`;
    }

    layer() {
        if (this.corners.length === 0) {
            return [];
        }
        const points = this.corners.map(onBoard);
        return [
            node(points.length > 2 ? 'polygon' : 'polyline', {
                points: points.join(' '), class: 'biome-outline-draft', fill: 'rgba(192, 57, 43, 0.15)', stroke: '#c0392b', 'stroke-width': 3, 'stroke-dasharray': '8 4',
            }),
            ...points.map(([cx, cy], i) => node('circle', {
                cx, cy, r: i === this.picked ? 9 : 5, class: 'biome-outline-draft', fill: i === this.picked ? '#f1c40f' : '#c0392b', stroke: '#2b3440',
            })),
        ];
    }

    async save() {
        if (this.corners.length < 3) {
            await tell("Un contour a besoin d'au moins trois coins.");
            return;
        }
        const isNew = this.target.value === '0';
        const name = byId('name').value;
        const question = isNew
            ? `Créer le biome « ${name} » avec ce contour ?`
            : `Remplacer le contour de « ${this.target.selectedOptions[0].text} » ? Ses cases changent sur tous ses niveaux.`;
        if (!await confirm(question)) {
            return;
        }
        const saved = await this.canvas.change('biome_outline', { biome: this.target.value, zone: this.corners.join(' '), biomeType: byId('type').value, name });
        if (saved && isNew) {
            // It joins the page's list
            this.set([]);
            location.reload();
        } else if (saved) {
            this.set([]);
        }
    }
}
