/*
 * Biome auto: the biomes the server suggests from the map's grounds, drawn
 * over the board and on an overview of the whole plan until they are
 * applied or discarded. Corners are cell corners, as for an outline.
 */

import { confirm, tell } from '../board/dialog.js';
import { element } from '../board/dom.js';
import { TILE, node, sightBox } from '../board/svg.js';
import { request } from './server.js';

const SETTINGS = ['smallest', 'smoothing', 'trees', 'patch'];
const UNKNOWN = { ground: 'Sols', element: 'Éléments', background: 'Image de fond' };
/* The overview's longest side, in pixels */
const OVERVIEW = 800;
const HATCHING = 'biome-auto-hatching';

const byId = (id) => document.getElementById(`biome-auto-${id}`);
const least = (values) => values.reduce((a, b) => Math.min(a, b));
const most = (values) => values.reduce((a, b) => Math.max(a, b));

/* The outline as a path; its holes are kept by the even-odd rule */
const pathOf = (zone, place) => `M${zone.map((corner) => place(corner).join(' ')).join('L')}Z`;

/* Red stripes over the transitions, where nothing grows */
function hatching() {
    const pattern = node('pattern', { id: HATCHING, width: 12, height: 12, patternUnits: 'userSpaceOnUse', patternTransform: 'rotate(45)' });
    pattern.append(node('rect', { width: 2.5, height: 12, fill: '#c2003f', 'fill-opacity': 0.75 }));

    return pattern;
}

export class BiomeAuto {
    constructor(canvas) {
        this.canvas = canvas;
        this.proposal = null;
        this.settings = null;
        // No panel while the biomes are off
        if (!byId('propose')) {
            return;
        }
        canvas.addLayer((data) => this.layer(data));
        byId('propose').addEventListener('click', () => this.propose());
        byId('overview').addEventListener('click', () => tell(this.overview()));
        byId('discard').addEventListener('click', () => this.show(null));
        byId('apply').addEventListener('click', () => this.apply());
        byId('blend').addEventListener('click', () => this.blend(0, 'Fondre les sols entre eux, sur tout ce plan ?'));
        byId('unblend').addEventListener('click', () => this.blend(1, 'Remettre partout les sols d\'origine de ce plan ?'));
    }

    async propose() {
        const button = byId('propose');
        button.disabled = true;
        button.textContent = 'Lecture de la carte…';
        try {
            this.settings = Object.fromEntries(SETTINGS.map((name) => [name, byId(name).value]));
            this.show(await request('biome_auto', this.settings));
        } finally {
            button.disabled = false;
            button.textContent = 'Proposer';
        }
    }

    show(proposal) {
        this.proposal = proposal;
        byId('result').hidden = proposal === null;
        if (proposal) {
            const unknown = Object.values(proposal.unknown).reduce((count, names) => count + Object.keys(names).length, 0);
            const transitions = proposal.zones.filter(({ transition }) => transition).length;
            byId('count').textContent = `${proposal.zones.length - transitions} zones${transitions ? ' et les transitions, hachurées en rouge : rien n\'y pousse' : ''} ; ${proposal.default ? `par défaut : ${proposal.default.name}` : 'pas de biome par défaut'}.${
                unknown ? ` ${unknown} noms sans règle, voir « Voir tout le plan ».` : ''}`;
        }
        this.canvas.drawLayers();
    }

    layer({ sight }) {
        if (!this.proposal || sight.z !== 0) {
            return [];
        }
        const { types, zones } = this.proposal;
        const [x, y, width, height] = sightBox(sight);
        const place = ([cx, cy]) => [cx * TILE, (1 - cy) * TILE];
        return [
            // The default biome only where no zone is: the zones are holes in it
            ...(this.proposal.default ? [node('path', {
                d: `M${x} ${y}h${width}v${height}h${-width}Z${zones.filter(({ transition }) => !transition).map(({ zone }) => pathOf(zone, place)).join('')}`,
                fill: types[this.proposal.default.type].color, 'fill-opacity': 0.25, 'fill-rule': 'evenodd',
            })] : []),
            hatching(),
            // No line around the patches of a transition: their seams would show
            ...zones.flatMap(({ type, zone, transition }) => {
                const shape = { d: pathOf(zone, place), 'fill-rule': 'evenodd' };
                const area = node('path', { ...shape, fill: types[type].color, 'fill-opacity': 0.55, ...(transition ? {} : { stroke: '#2b3440', 'stroke-width': 3 }) });

                return transition ? [area, node('path', { ...shape, fill: `url(#${HATCHING})` })] : [area];
            }),
        ];
    }

    /** The whole plan, its types and what has no rule, as the nodes of a dialog. */
    overview() {
        const { types, zones, unknown } = this.proposal;
        const nodes = [];
        if (zones.length) {
            const corners = zones.flatMap(({ zone }) => zone);
            const [xs, ys] = [corners.map(([x]) => x), corners.map(([, y]) => y)];
            const [left, top] = [least(xs), most(ys)];
            const [columns, rows] = [most(xs) - left, top - least(ys)];
            const size = OVERVIEW / Math.max(columns, rows);
            const map = element('canvas', 'biome-auto-overview');
            [map.width, map.height] = [columns * size, rows * size];
            const draw = map.getContext('2d');
            if (this.proposal.default) {
                draw.fillStyle = types[this.proposal.default.type].color;
                draw.fillRect(0, 0, map.width, map.height);
            }
            for (const { type, zone } of zones) {
                draw.fillStyle = types[type].color;
                draw.fill(new Path2D(pathOf(zone, ([x, y]) => [(x - left) * size, (top - y) * size])), 'evenodd');
            }
            nodes.push(map);
        }
        const shown = new Set([...(this.proposal.default ? [this.proposal.default.type] : []), ...zones.map(({ type }) => type)]);
        const legend = element('span', 'biome-auto-legend');
        legend.append(...[...shown].map((type) => {
            const chip = element('span', 'biome-chip', types[type].label);
            chip.style.setProperty('--biome-color', types[type].color);
            return chip;
        }));
        nodes.push(legend);
        for (const [kind, names] of Object.entries(unknown)) {
            nodes.push(element('span', 'biome-auto-unknown', `${UNKNOWN[kind]} sans règle : ${Object.keys(names).join(', ')}. À régler dans l'admin, Biomes, Biome auto.`));
        }
        return nodes;
    }

    async blend(undo, question) {
        if (!await confirm(question)) {
            return;
        }
        const buttons = [byId('blend'), byId('unblend')];
        buttons.forEach((button) => { button.disabled = true; });
        try {
            await this.canvas.change('blend_transitions', { undo, patch: byId('patch').value });
        } finally {
            buttons.forEach((button) => { button.disabled = false; });
        }
    }

    async apply() {
        const question = `Remplacer les biomes de ce plan par ces ${this.proposal.zones.length} zones ? `
            + 'Les biomes dessinés à la main et leurs réglages (pousse, messages) seront supprimés, sauf ceux du sous-sol. Ctrl + Z ne les rendra pas.';
        if (await confirm(question, { lasting: true }) && await this.canvas.change('biome_auto_apply', this.settings)) {
            this.show(null);
            // The outline tool's list of biomes comes with the page
            location.reload();
        }
    }
}
