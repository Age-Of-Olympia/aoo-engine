/*
 * The map editor (tiled.php): what a click on the board does with the tool
 * chosen, the right-click menu, and the parts of the page put together.
 */

import { showAdminCoords } from '../board/admin-coords.js';
import { confirm } from '../board/dialog.js';
import { element } from '../board/dom.js';
import { cellAt } from '../board/svg.js';
import { Biomes } from './biomes.js';
import { EditorCanvas } from './canvas.js';
import { CellInfo } from './info.js';
import { Outline } from './outline.js';
import { Palette } from './palette.js';
import { plainText, send } from './server.js';
import { mountToolbar, moveCamera, showPlace } from './toolbar.js';
import { Zone } from './zone.js';

// What the server says of a plain paint: the layer's name, not worth a message
const PLAIN_ANSWER = /^(tiles|elements|marks|triggers|dialogs|matière|route|ombre|foregrounds \(\d+ morceaux\)|((plante|ressource|bâtiment|dieu) #\d+\s*)+)$/;

function showMessage(answer) {
    const text = plainText(answer);
    if (text === '' || PLAIN_ANSWER.test(text)) {
        return;
    }
    const box = document.getElementById('ajax-data');
    box.querySelector('.tiled-message')?.remove();
    box.append(element('div', 'tiled-message', text));
    box.classList.add('has-content');
}

function zoneButton(icon, title, action) {
    const button = element('button');
    button.title = title;
    button.append(element('span', `ra ${icon}`));
    button.addEventListener('click', action);
    return button;
}

export async function mountEditor() {
    const svg = document.getElementById('svg-view');
    let sizeBoard = () => {};
    const canvas = new EditorCanvas(svg, (data) => {
        showPlace(data);
        sizeBoard();
    });
    sizeBoard = mountToolbar(canvas, showMessage);
    new Biomes(canvas);
    const info = new CellInfo(canvas);
    const outline = new Outline(canvas, async (answer, isNew) => {
        showMessage(answer);
        // A new biome joins the page's list
        await (isNew ? location.reload() : canvas.refresh());
    });
    const palette = new Palette(document.getElementById('map-view-container'), (type) => {
        document.getElementById('dialogs-params-row').hidden = type !== 'dialogs';
        outline.choose(type === 'biome_outline');
    });
    const zone = new Zone(canvas, palette);

    const paint = async (cell) => {
        showMessage(await send({ ...palette.request(), coords: cell.join(',') }));
        await canvas.refresh();
    };
    const tools = {
        infos: (cell) => info.show(cell),
        biome_outline: (cell, event) => outline.click(event),
        biome_brush: async (cell) => {
            if (await confirm('Repeindre tout le biome de cette case sur ce niveau ? Le pinceau remplace le sol posé à la main dans ce biome.')) {
                await paint(cell);
            }
        },
    };

    svg.addEventListener('click', async (event) => {
        if (zone.endsDrag()) {
            return;
        }
        const cell = cellAt(svg, event);
        if (palette.tool) {
            await (tools[palette.type] ?? paint)(cell, event);
        } else {
            // No tool: the camera moves there, the character stays
            await moveCamera(cell);
            await canvas.refresh();
        }
    });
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
    document.getElementById('ajax-data-close').addEventListener('click', () => {
        const box = document.getElementById('ajax-data');
        box.querySelector('.tiled-message')?.remove();
        box.classList.remove('has-content');
    });
    await canvas.refresh();
}
