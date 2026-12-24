/*
 * The selection's life, as js/hud.js leads it on the game's page: a look
 * at a cell fills the selection strip and the actions grid; the cell looked
 * at is kept per tab and reopened after a reload (same keys); a click
 * outside the strips closes it, and the strip names the place again.
 */

import { mountActionHints } from './action-hint.js';
import { settings as store } from './page-state.js';
import { fetchCell } from './api.js';
import { element } from './dom.js';
import { latest } from './latest.js';
import { showSelectionPane } from './phone.js';
import { renderActions, renderIdleSelection, renderSelection } from './selection.js';
import { showNodes } from './sheet.js';

const phone = () => matchMedia('(max-width: 1023px)').matches && matchMedia('(pointer: coarse)').matches;
/* What a click may hit without closing the selection */
const KEEPS_SELECTION = '#ajax-data, #hud-actions, #hud-zoom, #hud-layers, #hud-side, #hud-topbar, #svg-view, .aoo-dialog-bg,'
    + ' #hud-action-modal, .hud-panel, #hud-rail, #hud-dots, #hud-carousel, #hud-backdrop, .board-dialog,'
    + ' .tutorial-tooltip, #tutorial-overlay, #tutorial-controls, .tutorial-modal-overlay';

/**
 * The selection in `panels.strip` and `panels.actions`. `handlers` answer
 * the card's gestures: act(card, action), pick(fields), takePassage();
 * `weather()` names the weather for the resting strip.
 */
export function createSelection(panels, handlers, weather) {
    let looked = null;
    const asked = latest();
    mountActionHints(panels.actions);

    // Gives back the card shown, if any; a cell looked at meanwhile wins
    async function look(x, y, entity = 0) {
        looked = [x, y];
        const isLast = asked();
        const { cell, error } = await fetchCell(x, y, entity);
        return isLast() ? show(x, y, cell, error) : null;
    }

    function show(x, y, cell, error = null) {
        looked = [x, y];
        if (!cell) {
            const note = element('div', 'case-infos');
            note.append(element('div', 'text', error));
            panels.strip.replaceChildren(note);
            renderActions(null, panels.actions);
            return null;
        }
        store()?.set('hudSelCoords', `${x},${y}`);
        cell.card ? store()?.set('hudSelEntity', String(cell.card.id)) : store()?.remove('hudSelEntity');
        renderSelection(cell, panels.strip, { ...handlers, showNodes, look: (id) => look(x, y, id) });
        renderActions(cell.card, panels.actions, handlers.act);
        return cell.card;
    }

    function rest() {
        // A look still on its way would fill the strip again
        asked();
        store()?.remove('hudSelCoords');
        const place = (document.getElementById('hud-location')?.textContent ?? '').split('—')[0].trim();
        renderIdleSelection(panels.strip, place, weather());
        renderActions(null, panels.actions);
    }

    document.addEventListener('click', (event) => {
        if (panels.strip.querySelector('.hud-sel') && event.target.isConnected && !event.target.closest(KEEPS_SELECTION)) {
            rest();
        }
    });

    return {
        // A cell the player asks for: on a narrow screen, its pane comes back
        look(...cell) {
            showSelectionPane();
            return look(...cell);
        },
        // The cell in the strip again, at the entity it shows
        lookAgain(entity = Number(store()?.get('hudSelEntity')) || 0) {
            return looked && panels.strip.querySelector('.hud-sel') ? look(...looked, entity) : null;
        },
        // After a step: one's own cell, come with it, the old selection being stale
        showOwnCell(cell) {
            asked();
            show(cell.x, cell.y, cell);
        },
        // At load: the selection left open before the reload, else one's own cell (not on phones: the drawer would open)
        reopen(sight) {
            const saved = phone() ? null : store()?.get('hudSelCoords');
            if (!saved) {
                return look(sight.x, sight.y);
            }
            const [x, y] = saved.split(',').map(Number);
            return look(x, y, Number(store()?.get('hudSelEntity')) || 0);
        },
    };
}
