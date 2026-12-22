/*
 * The admins' coordinate tool on the board, as js/view.js offers it: a
 * right click shows, where it was made, the cell's full coordinates
 * (x,y,z,plan, as the console takes them; a click copies them) and a
 * button to teleport there (tiled.php, crossing the biomes as a step).
 */

import { ask } from './dialog.js';
import { element } from './dom.js';

let box = null;

function close() {
    box?.replaceChildren();
}

async function teleport([x, y], onMoved, crossBiomes) {
    if (await ask({ text: `Téléporter vers ${x},${y} ?`, choices: [] }) === null) {
        return;
    }
    await fetch('tiled.php', { method: 'POST', body: new URLSearchParams({ coords: `${x},${y}`, type: 'tp', src: '1', events: crossBiomes ? '1' : '0' }) });
    close();
    await onMoved();
}

/**
 * Shows the tool for `cell` ([x, y] on `sight`'s level and plan) at the
 * pointer of `event`; `onMoved` redraws what a teleport changed. The map
 * editor adds its own `buttons`, and its teleport crosses no biome.
 */
export function showAdminCoords(cell, sight, event, onMoved, { crossBiomes = true, buttons = [] } = {}) {
    box ??= document.getElementById('admin-coords') ?? document.body.appendChild(Object.assign(element('div'), { id: 'admin-coords' }));
    const full = `${cell[0]},${cell[1]},${sight.z},${sight.plan}`;
    const closeButton = Object.assign(element('button', '', '✕'), { id: 'admin-coords-close', title: 'Fermer' });
    closeButton.addEventListener('click', (e) => {
        e.stopPropagation();
        close();
    });
    const copy = element('button', '', full);
    copy.addEventListener('click', async () => {
        await navigator.clipboard?.writeText(full);
        copy.textContent = 'Copié!';
    });
    const tp = element('button', '', 'TP');
    tp.addEventListener('click', () => teleport(cell, onMoved, crossBiomes));
    const coords = element('div');
    coords.id = 'case-coords';
    coords.append(copy, element('br'), tp, ...(buttons.length ? [element('br'), ...buttons] : []));
    box.replaceChildren(closeButton, coords);
    // Where the click was, kept inside the screen
    Object.assign(box.style, { right: 'auto', bottom: 'auto' });
    box.style.left = `${Math.max(6, Math.min(event.clientX + 10, innerWidth - box.offsetWidth - 12))}px`;
    box.style.top = `${Math.max(6, Math.min(event.clientY + 10, innerHeight - box.offsetHeight - 12))}px`;
}
