/*
 * The new board's page (plateau.php): the HUD the server drew, brought to
 * life around the board. Each part is its own module; this one only wires
 * them together.
 */

import { loadBoard } from './board.js';
import { showCounters } from './counters.js';
import { showForum } from './forum.js';
import { showInventory } from './inventory.js';
import { installLegacyBridge } from './legacy-bridge.js';
import { keepLive } from './live.js';
import { mountMapControls } from './map-controls.js';
import { mountAnimationQuality } from './motion.js';
import { mountPanels } from './panels.js';
import { mountPhone } from './phone.js';
import { mountProjection } from './projection.js';
import { showResult } from './sheet.js';
import { mountSidePanel } from './side-panel.js';
import { showSpells } from './spells.js';
import { showTopic } from './topic.js';
import { showUpgrades } from './upgrades.js';

export async function mountPage() {
    const hud = document.getElementById('hud');
    const svg = document.getElementById('svg-view');
    const frame = document.getElementById('game-map');
    const controls = mountMapControls(svg, frame, hud);
    mountPhone(hud, controls.zoom);
    const projection = mountProjection(svg, frame, controls.zoom.get);
    let board = null;
    const side = mountSidePanel({ onMessage: () => board?.refreshSelection() });
    let panels = null;
    // The panels rebuilt on data, with what they may ask of the panel and the board
    const inventory = (content) => showInventory(content, {
        open: (url, title) => panels.open(url, title),
        reload: () => panels.reload(),
        close: () => panels.close(),
        refresh: () => board?.refresh(),
        build: (pending) => board?.pickBuildCell(pending),
        act: (body, replay) => board?.actOnSelf(body, replay),
    });
    const upgrades = (content) => showUpgrades(content, { reload: () => panels.reload(), refresh: () => board?.refresh() });
    const spells = (content) => showSpells(content, { reload: () => panels.reload(), refresh: () => board?.refresh() });
    const forum = (content, url) => showForum(content, url, {
        open: (to, title) => panels.open(to, title),
        reload: () => panels.reload(),
        refreshBadges: () => panels.refreshForumBadge(),
    });
    const topic = (content, url) => showTopic(content, url, { open: (to, title) => panels.open(to, title), reload: () => panels.reload() });
    panels = mountPanels(hud, [
        [/^load_inventory\.php$/, inventory],
        [/^load_upgrades\.php$/, upgrades],
        [/^load_upgrades\.php\?spells$/, spells],
        // The forum's home and one forum's topics; a topic and writing stay the game's screens
        [/^load_forum\.php(\?forum=[^&]+)?$/, forum],
        [/^load_forum\.php\?topic=\d+(&page=\d+)?(#.*)?$/, topic],
    ]);
    installLegacyBridge({ panels, refresh: () => board?.refresh(), refreshCounters: showCounters, showResult });
    board = await loadBoard(svg, document.getElementById('board-status'), {
        strip: document.getElementById('ajax-data'),
        actions: document.getElementById('hud-actions'),
    }, { onMoved: controls.recenter, onChanged: side.refresh, projection });
    controls.refit();
    mountAnimationQuality();
    keepLive({ refresh: () => board.refresh(), refreshCounters: showCounters });
}
