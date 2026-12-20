/*
 * The paper sheet over the board, as js/hud.js draws it (#hud-action-modal):
 * an action's result, or on phones the cell's contents. Closed by ×, a
 * click on the backdrop or Escape. Nodes shown in it go back where they
 * came from when it closes or shows something else.
 */

let sheet = null;
let parked = null; // { nodes, home }
let again = null;

function restore() {
    if (parked) {
        parked.home.append(...parked.nodes);
        parked = null;
    }
}

function hide() {
    restore();
    sheet.hidden = true;
    sheet.style.display = 'none';
    // A result that changed more than the panels show (a consecration)
    if (sheet.querySelector('.hud-reload-on-close')) {
        location.reload();
    }
}

function open() {
    if (!sheet) {
        sheet = document.createElement('div');
        sheet.id = 'hud-action-modal';
        sheet.setAttribute('role', 'dialog');
        sheet.innerHTML = '<div class="hud-action-modal-sheet">'
            + '<button class="hud-action-modal-close" title="Fermer" aria-label="Fermer">×</button>'
            + '<div class="hud-action-modal-body"></div>'
            + '<div class="hud-action-modal-foot">'
            + '<button type="button" class="hud-action-modal-again" hidden>Refaire la même action</button>'
            + '</div></div>';
        (document.getElementById('hud') ?? document.body).append(sheet);
        sheet.addEventListener('click', (event) => {
            if (event.target === sheet) {
                hide();
            }
        });
        sheet.querySelector('.hud-action-modal-close').addEventListener('click', hide);
        sheet.querySelector('.hud-action-modal-again').addEventListener('click', () => {
            const replay = again;
            hide();
            replay?.();
        });
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && !sheet.hidden) {
                hide();
            }
        });
    }
    restore();
    sheet.hidden = false;
    sheet.style.display = '';
    return sheet.querySelector('.hud-action-modal-body');
}

/**
 * Shows an action's result, the game's own HTML. A final result offers to
 * do the same again (`replay`), unless the action was refused.
 */
export function showResult(html, replay = null) {
    const body = open();
    body.innerHTML = html;
    again = replay;
    const blocked = body.querySelector('.action-blocked, .hud-reload-on-close') !== null;
    sheet.querySelector('.hud-action-modal-again').hidden = !replay || blocked;
}

/** Shows `nodes` in the sheet, made for it. */
export function showSheet(...nodes) {
    open().replaceChildren(...nodes);
    sheet.querySelector('.hud-action-modal-again').hidden = true;
}

/** Moves `nodes` into the sheet; they go back into `home` when it closes. */
export function showNodes(nodes, home) {
    const body = open();
    body.replaceChildren(...nodes);
    sheet.querySelector('.hud-action-modal-again').hidden = true;
    parked = { nodes, home };
}

/* While the request runs: a neutral state; an action that rolls dice shows
 * them ROLL_MS from the click, request included, at least ROLL_FLOOR_MS
 * (js/observe.js) */
const ROLL_MS = 600;
const ROLL_FLOOR_MS = 250;

/** Runs `request` (resolving to the result's HTML) with the HUD's dice in the sheet meanwhile. */
export async function withDice(request) {
    const started = Date.now();
    showResult('<div class="hud-dice-roll"><i>…</i></div>');
    const html = await request();
    if (!/Jet [^=]*=/.test(html)) {
        return html;
    }
    showResult('<div class="hud-dice-roll"><img src="img/ui/paper/icon-caracs.png" alt="" /><i>Lancé de dés…</i></div>');
    await new Promise((resolve) => setTimeout(resolve, Math.max(ROLL_FLOOR_MS, ROLL_MS - (Date.now() - started))));
    return html;
}
