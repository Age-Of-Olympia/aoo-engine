/*
 * The paper sheet over the board, as js/hud.js draws it (#hud-action-modal):
 * an action's result, or on phones the cell's contents. Closed by ×, a
 * click on the backdrop or Escape. Nodes shown in it go back where they
 * came from when it closes or shows something else.
 */

import { element } from './dom.js';
import { tutorialRuns } from './page-state.js';

let sheet = null;

const shown = () => sheet !== null && !sheet.hidden;
/** Whether the sheet or a dialog covers the page: the keys are theirs. */
export const covered = () => shown() || document.querySelector('dialog[open], .aoo-dialog-bg') !== null;
let parked = null; // { nodes, home }
let again = null;

function restore() {
    if (parked) {
        parked.home.append(...parked.nodes);
        parked = null;
    }
}

let before = null; // what had the focus, given back when the sheet closes

function hide() {
    restore();
    sheet.hidden = true;
    sheet.style.display = 'none';
    // The action's button may have been drawn again under the sheet
    const opener = before?.isConnected ? before : document.querySelector(`#hud-actions [data-action="${before?.dataset?.action}"]`);
    opener?.focus({ preventScroll: true });
    before = null;
    // A result that changed more than the panels show (a consecration)
    if (sheet.querySelector('.hud-reload-on-close')) {
        location.reload();
    }
}

function open() {
    if (!sheet) {
        sheet = element('div');
        sheet.id = 'hud-action-modal';
        sheet.setAttribute('role', 'dialog');
        sheet.setAttribute('aria-modal', 'true');
        sheet.hidden = true;
        const close = Object.assign(element('button', 'hud-action-modal-close', '×'), { title: 'Fermer' });
        close.setAttribute('aria-label', 'Fermer');
        const replayButton = Object.assign(element('button', 'hud-action-modal-again', 'Refaire la même action'), { type: 'button', hidden: true });
        const foot = element('div', 'hud-action-modal-foot');
        foot.append(replayButton);
        const paper = Object.assign(element('div', 'hud-action-modal-sheet'), { tabIndex: -1 });
        paper.style.outline = 'none';
        paper.append(close, element('div', 'hud-action-modal-body'), foot);
        sheet.append(paper);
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
            // A window over it (a new turn) closes alone
            if (event.key === 'Escape' && !sheet.hidden && !document.querySelector('dialog[open]')) {
                hide();
            }
        });
    }
    restore();
    if (sheet.hidden) {
        before = document.activeElement;
    }
    sheet.hidden = false;
    sheet.style.display = '';
    // Off the button behind it: Enter would do the action again
    sheet.firstElementChild.focus({ preventScroll: true });
    return sheet.querySelector('.hud-action-modal-body');
}

/**
 * Shows an action's result (message.js). A final result offers to do the
 * same again (`replay`), unless the action was refused. In a tutorial the
 * card says it: the sheet would cover what the next step shows, and the
 * tutorial blocks its ×.
 */
export function showResult(nodes, replay = null) {
    if (tutorialRuns()) {
        (document.querySelector('#ajax-data .card-text') ?? document.getElementById('board-status')).replaceChildren(...nodes);
        return;
    }
    const body = open();
    body.replaceChildren(...nodes);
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

function diceRoll(rolling) {
    const box = element('div', 'hud-dice-roll');
    if (rolling) {
        box.append(Object.assign(element('img'), { src: 'img/ui/paper/icon-caracs.png', alt: '' }));
    }
    box.append(element('i', '', rolling ? 'Lancé de dés…' : '…'));
    return box;
}

/**
 * Runs `request`, resolving to the result's nodes and whether it rolled
 * dice, with the HUD's dice in the sheet meanwhile; resolves to the nodes.
 */
export async function withDice(request) {
    const started = Date.now();
    showResult([diceRoll(false)]);
    const { nodes, rolls } = await request();
    if (rolls && !tutorialRuns()) {
        showResult([diceRoll(true)]);
        await new Promise((resolve) => setTimeout(resolve, Math.max(ROLL_FLOOR_MS, ROLL_MS - (Date.now() - started))));
    }
    return nodes;
}
