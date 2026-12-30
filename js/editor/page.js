/*
 * The map editor (tiled.php): what a click on the board does with the tool
 * chosen, the right-click menu, and the parts of the page put together.
 */

import { showAdminCoords } from '../board/admin-coords.js';
import { failure } from '../board/api.js';
import { confirm } from '../board/dialog.js';
import { element } from '../board/dom.js';
import { cellAt } from '../board/svg.js';
import { BiomeAuto } from './auto.js';
import { Biomes } from './biomes.js';
import { EditorCanvas } from './canvas.js';
import { CellInfo } from './info.js';
import { mountArrows } from './keys.js';
import { Outline } from './outline.js';
import { Palette } from './palette.js';
import { Refusal, request } from './server.js';
import { mountToolbar, moveTo, showPlace } from './toolbar.js';
import { Trail } from './trail.js';
import { keepWorkspace } from './workspace.js';
import { Zone } from './zone.js';

/* What the server answered a change: its notes, and in red what it refused; nothing to say closes the box */
const answers = {
    said: {},
    leaving: false,
    say({ notes = [], refusals = [] }) {
        const box = document.getElementById('ajax-data');
        box.querySelectorAll('p').forEach((line) => line.remove());
        box.append(...refusals.map((text) => element('p', 'refusal', text)), ...notes.map((text) => element('p', '', text)));
        box.classList.toggle('has-content', notes.length + refusals.length > 0);
        this.said = { notes, refusals };
    },
    // Said just before the page went to another plan or level: said again there
    state() {
        return this.leaving ? this.said : {};
    },
    restore(said) {
        this.say(said);
    },
};

function zoneButton(icon, title, action) {
    const button = element('button');
    button.append(element('span', `ra ${icon}`), ` ${title}`);
    button.addEventListener('click', action);
    return button;
}

export async function mountEditor() {
    const svg = document.getElementById('svg-view');
    const say = (answer) => answers.say(answer);
    // The last net under every gesture: one that fails says so
    window.addEventListener('unhandledrejection', ({ reason }) => reason instanceof Error && say({ refusals: [reason instanceof Refusal ? reason.message : failure(reason)] }));
    const canvas = new EditorCanvas(svg, {
        onData: (data) => {
            showPlace(data);
            zoom.drawn(data.sight);
        },
        say,
        onElsewhere: () => {
            answers.leaving = true;
            location.reload();
        },
    });
    const biomes = new Biomes(canvas);
    const info = new CellInfo(canvas);
    const outline = new Outline(canvas);
    new BiomeAuto(canvas);
    const { zoom, blocked } = mountToolbar(canvas, outline);
    const palette = new Palette(document.getElementById('map-view-container'), svg, (type) => {
        outline.choose(type === 'biome_outline');
    });

    // The server asks first when the eraser would take what an undo does not give back
    const paint = async (where, preview = [], tool = palette.stroke()) => {
        const stroke = { ...tool, ...where };
        const answer = await canvas.change('paint', stroke, preview);
        if (answer?.asks && await confirm(answer.asks, { lasting: true })) {
            await canvas.change('paint', { ...stroke, confirmed: 1 });
        }
    };
    const paintCells = (cells) => paint({ cells }, cells.flatMap((cell) => palette.preview(cell)));
    const zone = new Zone(canvas, palette, paint);
    const trail = new Trail(canvas, palette, paintCells);
    const tools = {
        infos: (cell) => info.show(cell),
        biome_outline: (cell, event) => outline.click(event),
        biome_brush: async (cell) => {
            // The tool may be let go while the question is open
            const brush = palette.stroke();
            const { name, cells } = await request('biome_extent', { x: cell[0], y: cell[1] });
            if (await confirm(`Repeindre les ${cells} cases de « ${name} » sur ce niveau ? Le sol posé à la main y sera remplacé.`)) {
                await paint({ cells: [cell] }, [], brush);
            }
        },
    };

    svg.addEventListener('click', async (event) => {
        if (zone.endsDrag() || trail.endsDrag()) {
            return;
        }
        const cell = cellAt(svg, event);
        if (palette.tool) {
            await (tools[palette.type] ?? ((only) => paintCells([only])))(cell, event);
        } else {
            await moveTo(canvas, cell);
        }
    });
    svg.addEventListener('mousemove', (event) => {
        const cell = cellAt(svg, event);
        canvas.point(cell);
        document.getElementById('pointed-cell').textContent = `Case ${cell.join(',')}`;
    });
    mountArrows(([dx, dy]) => moveTo(canvas, [canvas.data.sight.x + dx, canvas.data.sight.y + dy]));
    svg.addEventListener('contextmenu', (event) => {
        event.preventDefault();
        const cell = cellAt(svg, event);
        showAdminCoords(cell, canvas.data.sight, event, () => canvas.refresh(), {
            crossBiomes: false,
            buttons: [
                zoneButton('ra-overhead', 'Début de zone', () => zone.begin(cell)),
                zoneButton('ra-underhand', 'Fin de zone', () => zone.finish(cell)),
            ],
        });
    });
    document.getElementById('ajax-data-close').addEventListener('click', () => say({}));
    keepWorkspace({ palette, biomes, outline, zoom, blocked, answers });
    await canvas.refresh();
}
