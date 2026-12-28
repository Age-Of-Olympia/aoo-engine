/*
 * The bar above the board: where the camera is and « Aller », undo, the
 * zoom, the blocked cells and the digging limits already passed.
 */

import { confirm, tell } from '../board/dialog.js';
import { legacyZoomGestures } from '../board/legacy-bridge.js';
import { TILE } from '../board/svg.js';
import { request } from './server.js';
import { TYPED_IN, covered } from './keys.js';

const ZOOM_STEP = 1.25;
const ZOOM_MAX = 4;
// A finger needs a cell this wide, in pixels
const TOUCHED_CELL = 36;
const LIMITS_AFTER_MS = 800;
const byId = (id) => document.getElementById(id);
const onClick = (id, action) => byId(id).addEventListener('click', action);

/** What the board's data says in the bar. */
export function showPlace({ sight, editor }) {
    byId('goto-plan').value = sight.plan;
    byId('goto-z').value = sight.z;
    byId('goto-xy').value = `${sight.x},${sight.y}`;
    const undo = byId('tiled-undo');
    const next = editor.undoNext;
    undo.disabled = !next;
    undo.classList.toggle('undo--refused', next?.undoable === false);
    undo.title = undoTitle(next);
    clearTimeout(limitsAsked);
    limitsAsked = setTimeout(showLimits, LIMITS_AFTER_MS);
}

function undoTitle(next) {
    if (!next) {
        return 'Rien à annuler';
    }
    return next.undoable ? `Annuler : ${next.label} (Ctrl + Z)` : `Ne s'annule pas : ${next.label}. Un clic passe à l'action d'avant.`;
}

/* The digging limits passed: the server reads the whole level for them, so
 * they are asked for once the edits pause */
let limitsAsked;
async function showLimits() {
    const { warnings } = await request('limits');
    const limits = byId('dig-warnings');
    limits.hidden = warnings.length === 0;
    limits.textContent = `⚠ Limites de creusage dépassées (${warnings.length})`;
    limits.title = warnings.join('\n');
}

/** Moves the camera, not the character, to a cell of the level on screen. */
export const moveTo = (canvas, [x, y]) => canvas.change('camera', { plan: canvas.data.sight.plan, z: canvas.data.sight.z, x, y });

/* Another plan or level loads the page again (EditorCanvas.show): the palette depends on them */
function mountGoto(canvas, outline) {
    const travel = async (body) => {
        const leaves = body.plan !== undefined && body.plan !== canvas.data.sight.plan;
        const stays = leaves && outline.drafted
            && !await confirm('Le contour en cours n\'est pas enregistré : le perdre en changeant de plan ?', { lasting: true });
        // Not gone, the bar says again where one is
        if (stays || !await canvas.change('camera', body)) {
            showPlace(canvas.data);
        }
    };
    const go = async () => {
        const cell = byId('goto-xy').value.split(',').map((value) => value.trim());
        if (cell.length !== 2 || ![...cell, byId('goto-z').value].every((value) => /^-?\d+$/.test(value))) {
            await tell('Indiquez la case en x,y et le niveau en nombres entiers, par exemple 4,-2.');
            return;
        }
        await travel({ plan: byId('goto-plan').value, z: byId('goto-z').value, x: cell[0], y: cell[1] });
    };
    const step = (delta) => {
        byId('goto-z').value = Number(byId('goto-z').value) + delta;
        go();
    };
    onClick('goto-apply', go);
    byId('goto-plan').addEventListener('change', go);
    onClick('goto-z-down', () => step(-1));
    onClick('goto-z-up', () => step(1));
    onClick('goto-self', () => travel({}));
    for (const id of ['goto-z', 'goto-xy']) {
        byId(id).addEventListener('keydown', (event) => event.key === 'Enter' && go());
    }
}

/* With the outline tool in hand, its last corner is what one takes back */
function mountUndo(canvas, outline) {
    let undoing = false;
    // One at a time: each takes back the action the button names
    const undo = async () => {
        if (undoing || byId('tiled-undo').disabled) {
            return;
        }
        undoing = true;
        try {
            await canvas.change('undo', { expected: canvas.data.editor.undoNext.label });
        } finally {
            undoing = false;
        }
    };
    onClick('tiled-undo', undo);
    document.addEventListener('keydown', (event) => {
        if ((event.ctrlKey || event.metaKey) && !event.shiftKey && event.key.toLowerCase() === 'z' && !event.target.closest(TYPED_IN)) {
            event.preventDefault();
            // Held down, it would empty the list
            if (!covered() && !event.repeat) {
                outline.chosen && outline.drafted ? outline.back() : undo();
            }
        }
    });
}

/* Zoom 1 shows the whole board in its frame, at most at its own size;
 * beyond, the frame scrolls, the point at its centre staying there. A touch
 * screen starts where a finger hits one cell. */
function mountZoom(svg) {
    const frame = byId('map-view-container');
    let zoom = null;
    const size = () => {
        const { width, height } = svg.viewBox.baseVal;
        // No board yet
        if (!width) {
            return;
        }
        const { paddingLeft, paddingTop } = getComputedStyle(frame);
        const fits = Math.min(1, (frame.clientWidth - 2 * parseFloat(paddingLeft)) / width, (frame.clientHeight - 2 * parseFloat(paddingTop)) / height);
        zoom ??= matchMedia('(pointer: coarse)').matches ? Math.min(ZOOM_MAX, Math.max(1, TOUCHED_CELL / (TILE * fits))) : 1;
        Object.assign(svg.style, { width: `${width * fits * zoom}px`, height: `${height * fits * zoom}px`, maxWidth: 'none' });
        byId('tiled-zoom-in').disabled = zoom >= ZOOM_MAX;
        byId('tiled-zoom-out').disabled = zoom <= 1;
    };
    const centre = () => {
        frame.scrollLeft = (frame.scrollWidth - frame.clientWidth) / 2;
        frame.scrollTop = (frame.scrollHeight - frame.clientHeight) / 2;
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
    window.addEventListener('resize', size);
    let seen = '';
    return {
        /** The board just drawn: sized, its middle in view when the camera moved. */
        drawn({ x, y }) {
            size();
            if (seen !== `${x},${y}`) {
                seen = `${x},${y}`;
                centre();
            }
        },
        state: () => zoom,
        restore: (kept) => {
            zoom = kept;
        },
    };
}

/** Returns the zoom, and the button of the blocked cells. */
export function mountToolbar(canvas, outline) {
    mountGoto(canvas, outline);
    mountUndo(canvas, outline);
    const blocked = byId('toggle-blocked-tiles');
    const toggleBlocked = async () => blocked.classList.toggle('active', await canvas.toggleBlocked());
    blocked.addEventListener('click', toggleBlocked);
    onClick('dig-warnings', () => tell(`Les galeries de ce niveau dépassent déjà les limites de creusage. Les joueurs ne pourront pas creuser à ces endroits.\n\n${byId('dig-warnings').title}`));
    return {
        zoom: mountZoom(canvas.svg),
        blocked: { state: () => blocked.classList.contains('active'), restore: (shown) => shown && toggleBlocked() },
    };
}
