/*
 * The bar above the board: where the camera is and « Aller », undo, the
 * zoom, the blocked cells and the digging limits already passed.
 */

import { tell } from '../board/dialog.js';
import { legacyZoomGestures } from '../board/legacy-bridge.js';
import { send } from './server.js';

const ZOOM_STEP = 1.25;
const ZOOM_MAX = 4;
const byId = (id) => document.getElementById(id);
const onClick = (id, action) => byId(id).addEventListener('click', action);

/** What the board's data says in the bar. */
export function showPlace({ sight, editor }) {
    byId('tiled-where').textContent = editor.where;
    byId('goto-xy').value = `${sight.x},${sight.y}`;
    const undo = byId('tiled-undo');
    undo.disabled = !editor.undoNext;
    undo.title = editor.undoNext ? `Annuler : ${editor.undoNext} (Ctrl + Z)` : 'Rien à annuler';
    const limits = byId('dig-warnings');
    limits.hidden = editor.digWarnings.length === 0;
    limits.textContent = `⚠ Limites de creusage dépassées (${editor.digWarnings.length})`;
    limits.title = editor.digWarnings.join('\n');
}

/** Moves the camera, not the character, to a cell of the level on screen. */
export const moveCamera = ([x, y]) => send({ type: 'goto', plan: byId('goto-plan').value, z: byId('goto-z').value, x, y });

/* Another plan or level: the whole page again, the palette depends on them */
function mountGoto() {
    const go = async () => {
        const cell = byId('goto-xy').value.split(',').map((value) => value.trim());
        if (cell.length !== 2 || ![...cell, byId('goto-z').value].every((value) => /^-?\d+$/.test(value))) {
            await tell('Indiquez la case en x,y et le niveau en nombres entiers, par exemple 4,-2.');
            return;
        }
        try {
            await moveCamera(cell);
            location.reload();
        } catch (refusal) {
            await tell(refusal.message || 'Déplacement impossible.');
        }
    };
    const step = (delta) => {
        byId('goto-z').value = Number(byId('goto-z').value) + delta;
        go();
    };
    onClick('goto-apply', go);
    byId('goto-plan').addEventListener('change', go);
    onClick('goto-z-down', () => step(-1));
    onClick('goto-z-up', () => step(1));
    onClick('goto-self', async () => {
        await send({ type: 'goto_self' });
        location.reload();
    });
    for (const id of ['goto-z', 'goto-xy']) {
        byId(id).addEventListener('keydown', (event) => event.key === 'Enter' && go());
    }
}

function mountUndo(canvas, showMessage) {
    const undo = async () => {
        if (!byId('tiled-undo').disabled) {
            showMessage(await send({ type: 'undo' }));
            await canvas.refresh();
        }
    };
    onClick('tiled-undo', undo);
    document.addEventListener('keydown', (event) => {
        if ((event.ctrlKey || event.metaKey) && !event.shiftKey && event.key.toLowerCase() === 'z' && !event.target.closest('input, textarea, select')) {
            event.preventDefault();
            undo();
        }
    });
}

/* Zoom 1 fits the view's width, at most the board's own size; beyond, the
 * board gets a size and its frame scrolls, the point at its centre staying
 * there. Returns what sizes the board again once drawn. */
function mountZoom(svg) {
    const frame = byId('map-view-container');
    let zoom = 1;
    const size = () => {
        const { width, height } = svg.viewBox.baseVal;
        const drawn = Math.min(byId('view').clientWidth, width) * zoom;
        Object.assign(svg.style, zoom > 1
            ? { width: `${drawn}px`, height: `${drawn * height / width}px`, maxWidth: 'none' }
            : { width: '', height: '', maxWidth: `${width}px` });
        byId('tiled-zoom-in').disabled = zoom >= ZOOM_MAX;
        byId('tiled-zoom-out').disabled = zoom <= 1;
    };
    const set = (asked) => {
        const x = (frame.scrollLeft + frame.clientWidth / 2) / frame.scrollWidth;
        const y = (frame.scrollTop + frame.clientHeight / 2) / frame.scrollHeight;
        zoom = Math.min(ZOOM_MAX, Math.max(1, asked));
        size();
        frame.scrollLeft = x * frame.scrollWidth - frame.clientWidth / 2;
        frame.scrollTop = y * frame.scrollHeight - frame.clientHeight / 2;
    };
    onClick('tiled-zoom-in', () => set(zoom * ZOOM_STEP));
    onClick('tiled-zoom-out', () => set(zoom / ZOOM_STEP));
    legacyZoomGestures(frame, { get: () => zoom, set, step: ZOOM_STEP });
    return size;
}

/* The board's height follows the bar and the biomes' legend above it */
function followHeight() {
    const above = [document.querySelector('.top-toolbar'), byId('biome-legend')].filter(Boolean);
    const measure = () => document.documentElement.style.setProperty('--tiled-top', `${above.reduce((sum, part) => sum + part.offsetHeight, 0)}px`);
    const observer = new ResizeObserver(measure);
    above.forEach((part) => observer.observe(part));
}

/** Returns what sizes the board again once drawn. */
export function mountToolbar(canvas, showMessage) {
    mountGoto();
    mountUndo(canvas, showMessage);
    followHeight();
    onClick('toggle-blocked-tiles', async (event) => {
        const button = event.currentTarget;
        button.classList.toggle('active', await canvas.toggleBlocked());
    });
    onClick('dig-warnings', () => tell(`Les galeries de ce niveau dépassent déjà les limites de creusage. Les joueurs ne pourront pas creuser à ces endroits.\n\n${byId('dig-warnings').title}`));
    return mountZoom(canvas.svg);
}
