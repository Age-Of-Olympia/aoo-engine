/*
 * The biomes over the board: each cell in the colour of its top biome, a
 * line where the top biome changes, and the list of those on screen, whose
 * levels a click changes.
 */

import { askText, tell } from '../board/dialog.js';
import { element } from '../board/dom.js';
import { TILE, cellLeft, cellPath, cellTop, node } from '../board/svg.js';

const BORDER_WIDTH = 3;
const INSET = BORDER_WIDTH / 2 + 1;
const SIDES = [[1, 0], [-1, 0], [0, 1], [0, -1]];

/* The top biome of each cell in sight, column by column: the legend follows that order */
function topBiomes({ sight, editor }) {
    const tops = new Map();
    for (let x = sight.minX; x <= sight.maxX; x++) {
        for (let y = sight.maxY; y >= sight.minY; y--) {
            tops.set(`${x},${y}`, editor.biomes.cells[`${x},${y}`]?.[0]);
        }
    }
    return tops;
}

/* The cell's side toward [dx, dy], just inside it: each biome's line runs on its own side of the border */
function side(x, y, [dx, dy]) {
    const [left, top] = [cellLeft(x), cellTop(y)];
    if (dx) {
        return `M${dx > 0 ? left + TILE - INSET : left + INSET} ${top}v${TILE}`;
    }
    return `M${left} ${dy > 0 ? top + INSET : top + TILE - INSET}h${TILE}`;
}

const append = (paths, id, d) => paths.set(id, (paths.get(id) ?? '') + d);

function levelsText({ z_min: min, z_max: max }) {
    if (min === null) {
        return max === null ? 'tous niveaux' : `z ${max} et moins`;
    }
    if (max === null) {
        return `z ${min} et plus`;
    }
    return min === max ? `z ${min}` : `z ${min} à ${max}`;
}

export class Biomes {
    constructor(canvas) {
        this.canvas = canvas;
        this.on = false;
        this.legend = document.getElementById('biome-legend');
        const button = document.getElementById('toggle-biomes');
        // No button while the biomes are off
        if (button) {
            canvas.addLayer((data) => this.layer(data));
            this.button = button;
            button.addEventListener('click', () => this.show(!this.on));
        }
    }

    show(on) {
        this.on = on;
        this.button.classList.toggle('active', on);
        this.button.ariaPressed = String(on);
        this.canvas.drawLayers();
    }

    state() {
        return this.on;
    }

    restore(on) {
        if (this.button) {
            this.show(on);
        }
    }

    layer(data) {
        const tops = this.on ? topBiomes(data) : new Map();
        const fills = new Map();
        const borders = new Map();
        for (const [key, top] of tops) {
            if (top === undefined) {
                continue;
            }
            const [x, y] = key.split(',').map(Number);
            append(fills, top, cellPath(x, y));
            for (const [dx, dy] of SIDES) {
                const neighbour = `${x + dx},${y + dy}`;
                if (tops.has(neighbour) && tops.get(neighbour) !== top) {
                    append(borders, top, side(x, y, [dx, dy]));
                }
            }
        }
        const { biomes } = data.editor.biomes;
        this.fillLegend([...fills.keys()], biomes, data.editor.biomeLevels);
        const line = (d, stroke, width) => node('path', { d, stroke, 'stroke-width': width, 'stroke-linecap': 'square', fill: 'none' });
        return [
            ...[...fills].map(([id, d]) => node('path', { d, fill: biomes[id].color, 'fill-opacity': 0.45 })),
            // A dark line under each colour keeps it readable
            ...[...borders.values()].map((d) => line(d, 'rgba(0, 0, 0, 0.55)', BORDER_WIDTH + 2)),
            ...[...borders].map(([id, d]) => line(d, biomes[id].color, BORDER_WIDTH)),
        ];
    }

    fillLegend(shown, biomes, levels) {
        this.legend.replaceChildren(...shown.map((id) => {
            const chip = element('span', 'biome-chip', biomes[id].name);
            chip.style.setProperty('--biome-color', biomes[id].color);
            // A type found by default on this level has no levels of its own
            if (levels[id]) {
                chip.classList.add('biome-chip--levels');
                chip.title = `Niveaux : ${levelsText(levels[id])}. Cliquer pour les changer.`;
                chip.addEventListener('click', () => this.askLevels(levels[id]));
            } else {
                chip.title = 'Type de ce niveau sous les biomes du dessus';
            }
            return chip;
        }));
        this.legend.hidden = shown.length === 0;
    }

    async askLevels(biome) {
        const ask = (which, value) => askText(`Niveau z le plus ${which} de « ${biome.name} » (vide : aucune limite)`, value ?? '');
        const min = await ask('bas', biome.z_min);
        const max = min === null ? null : await ask('haut', biome.z_max);
        if (max === null) {
            return;
        }
        if (![min, max].every((z) => /^\s*(-?\d+)?\s*$/.test(z))) {
            await tell('Un niveau z est un nombre entier.');
            return;
        }
        await this.canvas.change('biome_levels', { biome: biome.id, zMin: min, zMax: max });
    }
}
