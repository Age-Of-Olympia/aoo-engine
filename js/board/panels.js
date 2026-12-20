/*
 * The HUD's sliding panel (PanelView), as js/hud.js runs it on the game's
 * page: a link whose page has a fragment version (load_*.php) opens it in
 * the panel instead of leaving the board — from the rail, the top bar, the
 * selection, the feeds or a panel itself. One panel at a time; the one
 * replaced can be reopened with the back arrow or the browser's Back. The
 * open panel and that history survive a reload (same keys as the game's
 * page).
 *
 * The fragments are the game's own screens (inventory, forum, merchants…),
 * with their own scripts: legacy-bridge.js injects them and gives them the
 * window.hud* functions they call, in one place to retire screen by screen.
 */

import { element } from './dom.js';
import { injectLegacyFragment, refreshLegacyMailBadges } from './legacy-bridge.js';

/* A full page's fragment, or null when it has none (normal navigation) */
function panelUrl(href) {
    const rules = [
        [/^inventory\.php/, 'load_inventory.php'],
        // A character's sheet, its reputation and rewards; negative ids are NPCs
        [/^infos\.php(?=\?targetId=-?\d+(&reputation|&rewards)?$)/, 'load_infos.php'],
        [/^merchant\.php(?=\?)/, 'load_merchant.php'],
        [/^warschool\.php(?=\?)/, 'load_warschool.php'],
        // Upgrades and spells, forgetting included; ?caracTables stays a full page
        [/^upgrades\.php(?=(\?spells(&forget(_p)?)?)?$)/, 'load_upgrades.php'],
        // The profile and its sub-pages; the message of the day has its form in the side panel
        [/^account\.php(?=$|\?(changePsw|changeMail|portraits|avatars|story)$)/, 'load_account.php'],
        // The forum's pages; the search stays a full page
        [/^forum\.php(?=$|\?(forum=|topic=|lastPosts|reply=|edit=|newTopic=))/, 'load_forum.php'],
        [/^map\.php(?=$|\?(world|local(=1)?)$)/, 'load_map.php'],
        [/^classements\.php/, 'load_classements.php'],
        [/^faction\.php(?=\?faction=)/, 'load_faction.php'],
        [/^container\.php(?=\?targetId=\d+$)/, 'load_container.php'],
        [/^give\.php(?=\?targetId=-?\d+(&exchangeId=\d+)?$)/, 'load_give.php'],
        [/^logs\.php/, 'load_logs.php'],
        [/^pnjs\.php$/, 'load_pnjs.php'],
    ];
    for (const [pattern, fragment] of rules) {
        if (pattern.test(href)) {
            return href.replace(pattern, fragment);
        }
    }
    return null;
}

/* The panel's title, from the page: the sub-pages first, before the generic tests they contain */
const TITLES = [
    ['craft', 'Artisanat'], ['changePsw', 'Mot de passe'], ['changeMail', 'Email'], ['portraits', 'Portrait'],
    ['avatars', 'Avatar'], ['story', 'Histoire'], ['reply=', 'Répondre'], ['edit=', 'Éditer'],
    ['newTopic=Missives', 'Nouvelle missive'], ['newTopic=', 'Nouveau sujet'], ['bank', 'Banque'],
    ['inventory', 'Inventaire'], ['classements', 'Classements'], ['reputation', 'Réputation'],
    ['rewards', 'Récompenses'], ['merchant', 'Marchand'], ['warschool', 'École de guerre'], ['infos', 'Personnage'],
    ['spells', 'Sorts & Techniques'], ['upgrades', 'Améliorations'], ['account', 'Profil'],
];
function panelTitle(href) {
    const found = TITLES.find(([part]) => href.includes(part));
    if (found) {
        return found[1];
    }
    if (href === 'forum.php' || href.includes('lastPosts')) {
        return 'Forum';
    }
    const rest = [['faction', 'Faction'], ['container', 'Contenant'], ['logs', 'Évènements'], ['pnjs', 'Personnages'],
        ['forum', 'Missives'], ['topic', 'Missives'], ['map', 'Carte']].find(([part]) => href.includes(part));
    return rest ? rest[1] : '';
}

const HISTORY_MAX = 10;
const store = () => window.aooStore;
const tutorial = () => sessionStorage.getItem('tutorial_active') === 'true';

/**
 * Brings the panel to life. Returns what the rest of the page (and the
 * legacy screens, through legacy-bridge.js) may ask of it.
 */
export function mountPanels(hud) {
    const panel = hud.querySelector('.hud-panel');
    const content = panel.querySelector('.hud-panel-content');
    let open = [];
    let history = [];

    /* Legacy fragments carry chrome the panel's head already gives: a first
     * heading repeating the title goes, and a row of link buttons holding
     * the current page is a tab row, its current tab marked */
    function tidy(url, title) {
        const norm = (text) => text.trim().toLowerCase().replace(/s$/, '');
        const heading = content.querySelector('h1');
        if (title && heading && norm(heading.textContent) === norm(title)) {
            heading.remove();
        }
        for (const row of content.querySelectorAll('div')) {
            const links = [...row.children].filter((child) => child.matches('a[href]') && child.querySelector(':scope > button'));
            const current = links.filter((link) => panelUrl(link.getAttribute('href')) === url);
            if (links.length >= 2 && current.length) {
                row.classList.add('hud-tabs-row');
                current.forEach((link) => link.classList.add('hud-tab--current') || link.setAttribute('aria-current', 'page'));
            }
        }
    }

    async function load(url) {
        content.textContent = 'Chargement…';
        try {
            const response = await fetch(url);
            if (!response.ok) {
                throw new Error(String(response.status));
            }
            const html = await response.text();
            injectLegacyFragment(content, html, url);
            tidy(url, open[0]?.title ?? '');
            // The fragment may name itself: a structure's sheet comes by the same URL as a character's
            const named = content.querySelector('[data-panel-title]')?.dataset.panelTitle;
            if (named && open[0]) {
                open[0].title = named;
                sync();
            }
            // Opening a thread marks it seen: the missives' and the forum's counts follow at once
            if (/^load_forum\.php\?topic=/.test(url)) {
                refreshLegacyMailBadges();
                refreshForumBadge();
            }
        } catch {
            content.replaceChildren(element('p', 'hud-feed-empty', 'Impossible de charger cette page.'));
        }
    }

    function sync() {
        const entry = open[0];
        panel.classList.toggle('hud-panel--open', Boolean(entry));
        panel.setAttribute('aria-hidden', entry ? 'false' : 'true');
        panel.querySelector('.hud-panel-title').textContent = entry?.title ?? '';
        panel.querySelector('.hud-panel-back').style.display = history.length ? '' : 'none';
        hud.classList.toggle('hud--panel-open', open.length > 0);
        // On a phone the sheet starts right under the top bar, whose height follows its content
        const topbar = document.getElementById('hud-topbar');
        if (topbar) {
            document.documentElement.style.setProperty('--hud-panel-top', `${topbar.getBoundingClientRect().bottom}px`);
        }
        store()?.set('hudPanels', JSON.stringify(open));
        store()?.set('hudPanelHistory', JSON.stringify(history));
        // The browser's Back closes the panel or goes to the previous one: one history entry stands for "a panel is open"
        const onEntry = Boolean(window.history.state?.hudPanel);
        if (open.length && !onEntry) {
            window.history.pushState({ hudPanel: true }, '');
        } else if (!open.length && onEntry) {
            window.history.back();
        }
    }

    function openPanel(url, title, fromHistory = false) {
        if (open[0]?.url === url) {
            open[0].title = title || open[0].title;
            sync();
            load(url);
            return;
        }
        // The one replaced can be reopened, unless one is going back to it
        if (open[0] && !fromHistory) {
            history.push(open[0]);
            history = history.slice(-HISTORY_MAX);
        }
        open = [{ url, title: title || '' }];
        sync();
        load(url);
    }

    function closePanel() {
        if (!open.length) {
            return;
        }
        open = [];
        // Closed on purpose: the way back goes with it
        history = [];
        sync();
    }

    function goBack() {
        const previous = history.pop();
        if (previous) {
            openPanel(previous.url, previous.title, true);
        }
    }

    // A second click on the same entry closes it
    function toggle(url, title) {
        open[0]?.url === url ? closePanel() : openPanel(url, title);
    }

    async function refreshForumBadge() {
        const response = await fetch('check_forum.php');
        const n = response.ok ? (await response.json())?.n ?? 0 : 0;
        const badges = document.querySelectorAll('[id="forum-unread-badge"]');
        if (n < 1) {
            badges.forEach((badge) => badge.remove());
            return;
        }
        if (badges.length) {
            badges.forEach((badge) => { badge.textContent = n; });
            return;
        }
        for (const button of document.querySelectorAll('#hud-topbar a[href="forum.php"] > button, #hud-rail a.hud-quick-clone[href="forum.php"] > button')) {
            button.insertAdjacentHTML('beforeend', `<span id="forum-unread-badge" class="cartouche bulle">${n}</span>`);
        }
    }

    window.addEventListener('popstate', () => {
        if (open.length) {
            history.length ? goBack() : closePanel();
        }
    });

    /* One delegate for every link with a fragment, wherever it is; in a
     * panel, the bare « Retour » (index.php) closes it. Inside a panel,
     * clicking the entry shown reloads it instead of closing it */
    document.addEventListener('click', (event) => {
        const link = event.target.closest('a[href]');
        if (!link || event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey) {
            return;
        }
        const href = link.getAttribute('href');
        const inPanel = Boolean(link.closest('.hud-panel-content'));
        if (href === 'index.php' && inPanel) {
            event.preventDefault();
            closePanel();
            return;
        }
        const fragment = panelUrl(href);
        if (!fragment) {
            return;
        }
        event.preventDefault();
        hud.classList.remove('hud--drawer-open');
        inPanel ? openPanel(fragment, panelTitle(href)) : toggle(fragment, panelTitle(href));
    });

    // Characteristics opens the upgrades straight away; inert during the tutorial
    document.getElementById('show-caracs')?.addEventListener('click', (event) => {
        event.preventDefault();
        if (!tutorial()) {
            toggle('load_upgrades.php', 'Caractéristiques');
        }
    });

    /* A form whose action has a fragment is sent to it and its answer
     * replaces the panel's content; any other form is sent as usual */
    document.addEventListener('submit', async (event) => {
        const form = event.target.closest('.hud-panel-content form');
        const fragment = form && !tutorial() ? panelUrl(form.getAttribute('action') ?? '') : null;
        if (!fragment) {
            return;
        }
        event.preventDefault();
        try {
            const response = await fetch(fragment, { method: 'POST', body: new URLSearchParams(new FormData(form)) });
            injectLegacyFragment(content, await response.text());
        } catch {
            content.replaceChildren(element('p', 'hud-feed-empty', 'Impossible d\'envoyer le formulaire.'));
        }
    });

    panel.querySelector('.hud-panel-close').addEventListener('click', closePanel);
    panel.querySelector('.hud-panel-back').addEventListener('click', goBack);
    // Wider: the panel over the whole width, without leaving the page
    const wideButton = panel.querySelector('.hud-panel-fullpage');
    const setWide = (wide) => {
        hud.classList.toggle('hud--panel-wide', wide);
        store()?.set('hudPanelWide', wide ? '1' : '');
        wideButton.title = wide ? 'Réduire le panneau' : 'Agrandir le panneau';
    };
    wideButton.addEventListener('click', () => setWide(!hud.classList.contains('hud--panel-wide')));
    setWide(store()?.get('hudPanelWide') === '1');

    // The panel left open before a reload comes back, with its way back
    if (!tutorial()) {
        try {
            open = JSON.parse(store()?.get('hudPanels') || '[]').slice(0, 1);
            history = JSON.parse(store()?.get('hudPanelHistory') || '[]');
        } catch {
            open = [];
            history = [];
        }
        if (open.length) {
            sync();
            load(open[0].url);
        }
    }

    return {
        open: openPanel,
        reload: () => open[0] && load(open[0].url),
        navigate: (url) => {
            const fragment = panelUrl(url);
            fragment ? openPanel(fragment, panelTitle(url)) : (document.location = url);
        },
        forget(part) {
            const keep = (entry) => !(entry?.url ?? '').includes(part);
            open = open.filter(keep);
            history = history.filter(keep);
            sync();
        },
        refreshForumBadge,
    };
}
