/*
 * What the game's legacy screens need on the new board's page, in one
 * place. The screens shown in the panel (load_*.php: inventory, forum,
 * merchants, crafting…) come as HTML with their own jQuery scripts and call
 * the window.hud* functions js/hud.js gives them on the game's page. This
 * file is the only one in js/board/ that touches jQuery or sets window
 * globals: a screen rebuilt on data takes its part out of here.
 */

import { make } from './dom.js';
import { RULER_BAND, rulerParts } from './overlays.js';
import { node } from './svg.js';

/**
 * The open panel's URL: the legacy screens read their parameters
 * (targetId…) from window.hudPanelQuery, at any click.
 */
export function legacyScreenReads(url) {
    window.hudPanelQuery = url.includes('?') ? url.slice(url.indexOf('?') + 1) : '';
}

/** A screen's HTML into `element`, through jQuery as on the game's page so its scripts run in order. */
export function injectLegacyFragment(element, html) {
    window.jQuery ? window.jQuery(element).html(html) : element.replaceChildren(document.createRange().createContextualFragment(html));
}

/** Two-finger zoom on `frame` (js/zoom-gestures.js, shared with the game's page). */
export const legacyZoomGestures = (frame, zoom) => window.zoomGestures?.(frame, zoom.get, zoom.set, zoom.step);

/* The HTML a legacy screen's action answers (action.php), as nodes for the
 * result sheet; a template keeps its scripts inert, as innerHTML did */
function legacyNodes(html) {
    const template = document.createElement('template');
    template.innerHTML = html;
    return [...template.content.childNodes];
}

/* An item pictured by a legacy screen (Item::sheetAttributes,
 * EquipmentSlotsView) opens in the sheet; the capture keeps the screen's
 * own script out */
function openItemSheets(showSheet) {
    document.addEventListener('click', (event) => {
        const image = event.target.closest('#hud .infos-item[data-name], #hud .item-sheet-link[data-name]');
        if (!image) {
            return;
        }
        event.stopPropagation();
        event.preventDefault();
        const { name, text = '', img, caracs = '' } = image.dataset;
        const part = (tag, className, html) => make(tag, { className }, ...legacyNodes(html));
        showSheet(make('div', { className: 'hud-item-sheet' },
            make('img', { className: 'hud-item-sheet-img', alt: '', src: img || image.src }),
            make('div', { className: 'hud-item-sheet-main' },
                part('h1', '', name), part('p', 'hud-item-sheet-text', text), part('p', 'hud-item-sheet-caracs', caracs),
                // The slot's title says the hand and the wear
                make('p', { className: 'hud-item-sheet-meta' }, image.classList.contains('infos-item') ? image.title : ''))));
    }, true);
}

/* Screen pixels per board unit: the maps' border takes the board's size */
function boardScale() {
    const svg = document.getElementById('svg-view');
    const { width } = svg.viewBox.baseVal;
    return width > 0 ? svg.getBoundingClientRect().width / width : 0;
}

function mapRulers(box, band, columns, rows) {
    const rulers = node('g');
    rulers.append(...rulerParts(box, band, Object.entries(columns), Object.entries(rows)));
    return rulers;
}

/** The admin console (js/console.js), its command line ready. */
export function openLegacyConsole() {
    window.create_console?.();
    document.getElementById('input-line')?.focus();
}

/** The missives' unread counts (js/main.js), after a thread was read. */
export const refreshLegacyMailBadges = () => window.refreshMailBadges?.();

/**
 * The window.hud* functions the legacy screens call: open a panel, reload
 * it, navigate, forget a panel, recount the forum, refresh what an action
 * changed, and show an action's result in the HUD's sheet, « Refaire »
 * sending window.hudLastAction again.
 */
export function installLegacyBridge({ panels, acted, refreshCounters, showResult, showSheet }) {
    openItemSheets(showSheet);
    let again = null;
    const showActionResult = (html, final) => {
        if (final) {
            again = window.hudLastAction ?? null;
            window.hudLastAction = null;
            acted();
        }
        const request = final ? again : null;
        showResult(legacyNodes(html), request ? async () => {
            window.hudLastAction = request;
            const response = await fetch(request.url, { method: 'POST', body: new URLSearchParams(request.data) });
            showActionResult(await response.text(), true);
            panels.reload();
        } : null);
    };
    Object.assign(window, {
        hudOpenPanel: panels.open,
        hudReloadPanels: () => panels.reload(),
        hudNavigate: panels.navigate,
        hudForgetPanel: panels.forget,
        hudRefreshForumBadge: panels.refreshForumBadge,
        hudRefreshAfterAction: acted,
        hudRefreshAfterMove: acted,
        hudRefreshTopBar: refreshCounters,
        hudShowActionResult: showActionResult,
        // The border of the maps (load_map.php)
        hudDrawRulers: mapRulers,
        hudBoardScale: boardScale,
        hudRulerBand: RULER_BAND,
    });
}
