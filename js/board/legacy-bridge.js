/*
 * What the game's legacy screens need on the new board's page, in one
 * place. The screens shown in the panel (load_*.php: inventory, forum,
 * merchants, crafting…) come as HTML with their own jQuery scripts and call
 * the window.hud* functions js/hud.js gives them on the game's page. This
 * file is the only one in js/board/ that touches jQuery or sets window
 * globals: a screen rebuilt on data takes its part out of here.
 */

/**
 * A screen's HTML into `element`, through jQuery as on the game's page so
 * its scripts run in order. They read their parameters (targetId…) from
 * window.hudPanelQuery: the page's URL does not carry them.
 */
export function injectLegacyFragment(element, html, url = '') {
    window.hudPanelQuery = url.includes('?') ? url.slice(url.indexOf('?') + 1) : '';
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

/**
 * A build from the inventory: its cell is picked on the game's board
 * (js/build_picker.js reads `pending` there); the new board has no picker yet.
 */
export function buildOnLegacyBoard(pending) {
    window.aooStore.set('pendingBuild', JSON.stringify(pending));
    document.location = 'index.php';
}

/** The missives' unread counts (js/main.js), after a thread was read. */
export const refreshLegacyMailBadges = () => window.refreshMailBadges?.();

/**
 * The window.hud* functions the legacy screens call: open a panel, reload
 * it, navigate, forget a panel, recount the forum, refresh what an action
 * changed, and show an action's result in the HUD's sheet, « Refaire »
 * sending window.hudLastAction again.
 */
export function installLegacyBridge({ panels, refresh, refreshCounters, showResult }) {
    let again = null;
    const showActionResult = (html, final) => {
        if (final) {
            again = window.hudLastAction ?? null;
            window.hudLastAction = null;
            refresh();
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
        hudReloadPanels: panels.reload,
        hudNavigate: panels.navigate,
        hudForgetPanel: panels.forget,
        hudRefreshForumBadge: panels.refreshForumBadge,
        hudRefreshAfterAction: refresh,
        hudRefreshAfterMove: refresh,
        hudRefreshTopBar: refreshCounters,
        hudShowActionResult: showActionResult,
    });
}
