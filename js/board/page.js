/*
 * The new board's page (board.php): the HUD the server drew, brought to
 * life around the board. Each part is its own module; this one only wires
 * them together.
 */

import { failure } from './api.js';
import { showAccount } from './account.js';
import { loadBoard } from './board.js';
import { refreshCounters } from './counters.js';
import { showCraft } from './craft.js';
import { showForum } from './forum.js';
import { showInventory } from './inventory.js';
import { installLegacyBridge } from './legacy-bridge.js';
import { keepLive } from './live.js';
import { mountMapControls } from './map-controls.js';
import { mountAnimationQuality } from './motion.js';
import { forgetEndedTutorial } from './page-state.js';
import { mountPanels } from './panels.js';
import { mountPhone } from './phone.js';
import { mountProjection } from './projection.js';
import { showResult, showSheet } from './sheet.js';
import { mountSidePanel } from './side-panel.js';
import { showSpells } from './spells.js';
import { showTopic } from './topic.js';
import { showUpgrades } from './upgrades.js';

/**
 * The panels rebuilt on data: each [the fragment URLs it answers, a
 * function drawing it], all given the same `host`, what they may ask of the
 * panel and the board (`panels()` and `board()`, both made later).
 */
function dataScreens(panels, board) {
    const host = {
        open: (url, title) => panels().open(url, title),
        close: () => panels().close(),
        reload: () => panels().reload(),
        refresh: () => board()?.refresh(),
        refreshBadges: () => panels().refreshForumBadge(),
        build: (pending) => board()?.pickBuildCell(pending),
        act: (body, replay) => board()?.actOnSelf(body, replay),
        // « Créer »: the `fabriquer` action, « Refaire » making another, the panel's counts drawn again after each
        make(recipeId) {
            const body = { action: 'fabriquer', recipeId };
            const run = async () => {
                await board()?.actOnSelf(body, run);
                panels().reload();
            };
            return run();
        },
    };
    return [
        [/^load_inventory\.php$/, (content) => showInventory(content, host)],
        [/^load_inventory\.php\?craft(&itemId=\d+)?$/, (content, url) => showCraft(content, url, host)],
        [/^load_upgrades\.php$/, (content) => showUpgrades(content, host)],
        // The profile; its sub-pages (mail, password, pictures, story) stay the game's screens
        [/^load_account\.php$/, (content) => showAccount(content)],
        [/^load_upgrades\.php\?spells$/, (content) => showSpells(content, host)],
        // The forum's home and one forum's topics, then a topic; writing stays the game's screens
        [/^load_forum\.php(\?forum=[^&]+)?$/, (content, url) => showForum(content, url, host)],
        [/^load_forum\.php\?topic=\d+(&page=\d+)?(#.*)?$/, (content, url) => showTopic(content, url, host)],
    ];
}

export async function mountPage() {
    forgetEndedTutorial();
    const hud = document.getElementById('hud');
    const svg = document.getElementById('svg-view');
    const frame = document.getElementById('game-map');
    const controls = mountMapControls(svg, frame, hud);
    mountPhone(hud, controls.zoom);
    let board = null;
    const projection = mountProjection(svg, frame, controls.zoom.get, () => board?.redraw());
    let panels = null;
    const side = mountSidePanel({
        onMessage: () => {
            board?.refreshSelection();
            // Where one's message of the day shows
            panels.reload(/^load_(infos|account)\.php/);
        },
        onRefresh: () => {
            board?.refreshSelection();
            panels.reload();
        },
    });
    panels = mountPanels(hud, dataScreens(() => panels, () => board));
    installLegacyBridge({ panels, refresh: () => board?.refresh(), refreshCounters, showResult, showSheet });
    const status = document.getElementById('board-status');
    // The last net under every gesture: one that fails says so
    window.addEventListener('unhandledrejection', ({ reason }) => {
        // The browser's own refusals (a clipboard, a picture given up) are nobody's failure
        if (reason instanceof Error && !(reason instanceof DOMException)) {
            status.textContent = failure(reason);
        }
    });
    try {
        board = await loadBoard(svg, status, {
            strip: document.getElementById('ajax-data'),
            actions: document.getElementById('hud-actions'),
        }, { onMoved: controls.recenter, onChanged: side.refresh, onEvents: side.refreshEvents, lastEvent: side.lastEvent, projection });
    } catch (error) {
        // The skeleton stops promising a board that is not coming
        hud.classList.add('hud--broken');
        status.textContent = `Le plateau ne charge pas : ${failure(error)}`;
        console.error(error);
        return;
    }
    controls.refit();
    mountAnimationQuality();
    keepLive({ refresh: () => board.refresh(), refreshCounters });
}
