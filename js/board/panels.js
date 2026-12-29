/*
 * The HUD's sliding panel (PanelView), as js/hud.js runs it on the game's
 * page: a link whose page has a fragment version (load_*.php) opens it in
 * the panel instead of leaving the board — from the rail, the top bar, the
 * selection, the feeds or a panel itself. One panel at a time; the one
 * replaced can be reopened with the back arrow or the browser's Back. The
 * open panel and that history survive a reload (same keys as the game's
 * page).
 *
 * Most fragments are the game's own screens (forum, merchants…), with their
 * own scripts: legacy-bridge.js injects them and gives them the window.hud*
 * functions they call, in one place to retire screen by screen. The
 * screens rebuilt on data (inventory, characteristics, spells, the forum's
 * home and topic lists) are drawn by their own module.
 */

import { settings as store, tutorialRuns } from './page-state.js';
import { covered } from './sheet.js';
import { element } from './dom.js';
import { injectLegacyFragment, legacyScreenReads, refreshLegacyMailBadges } from './legacy-bridge.js';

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
        [/^cooking\.php(?=\?targetId=\d+$)/, 'load_cooking.php'],
        [/^notebook\.php(?=$|\?chapter=\w+(&page=\d+)?$)/, 'load_notebook.php'],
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
    const rest = [['faction', 'Faction'], ['cooking', 'Cuisine'], ['notebook', 'Carnet'], ['container', 'Contenant'], ['logs', 'Évènements'], ['pnjs', 'Personnages'],
        ['forum', 'Missives'], ['topic', 'Missives'], ['map', 'Carte']].find(([part]) => href.includes(part));
    return rest ? rest[1] : '';
}

const HISTORY_MAX = 10;

/* Legacy fragments carry chrome the panel's head already gives: a first
 * heading repeating the title goes, and a row of link buttons holding the
 * current page is a tab row, its current tab marked */
function tidy(content, url, title) {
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
            current.forEach((link) => {
                link.classList.add('hud-tab--current');
                link.setAttribute('aria-current', 'page');
            });
        }
    }
}

/* The forum's unread count on its buttons (top bar and drawer), counted
 * again by the server: reading a thread marks it seen */
async function refreshForumBadge() {
    const response = await fetch('check_forum.php');
    const n = response.ok ? (await response.json())?.n ?? 0 : 0;
    const badges = document.querySelectorAll('[id="forum-unread-badge"]');
    if (n < 1) {
        badges.forEach((badge) => badge.remove());
    } else if (badges.length) {
        badges.forEach((badge) => { badge.textContent = n; });
    } else {
        for (const button of document.querySelectorAll('#hud-topbar a[href="forum.php"] > button, #hud-rail a.hud-quick-clone[href="forum.php"] > button')) {
            const badge = element('span', 'cartouche bulle', String(n));
            badge.id = 'forum-unread-badge';
            button.append(badge);
        }
    }
}

/** The panel: what it shows, the way back, and keeping both across reloads. */
class PanelRouter {
    constructor(hud, screens) {
        this.hud = hud;
        this.screens = screens;
        this.panel = hud.querySelector('.hud-panel');
        this.content = this.panel.querySelector('.hud-panel-content');
        this.current = null; // { url, title }
        this.history = [];
    }

    /* A new element for each page: what a page asked for before is slow to
     * draw, it draws out of sight */
    freshContent() {
        const content = element('div', 'hud-panel-content', 'Chargement…');
        this.content.replaceWith(content);
        this.content = content;
        return content;
    }

    async load(url) {
        const content = this.freshContent();
        legacyScreenReads(url);
        const screen = this.screens.find(([pattern]) => pattern.test(url))?.[1];
        try {
            if (screen) {
                await screen(content, url);
            } else {
                const response = await fetch(url);
                if (!response.ok) {
                    throw new Error(String(response.status));
                }
                const html = await response.text();
                // Its scripts look for the page: not run for one already left
                if (content !== this.content) {
                    return;
                }
                injectLegacyFragment(content, html);
                tidy(content, url, this.current?.title ?? '');
            }
            if (content !== this.content) {
                return;
            }
            // The screen may name itself: a structure's sheet comes by the same URL as a character's, a missive as a topic
            const named = content.querySelector('[data-panel-title]')?.dataset.panelTitle;
            if (named && this.current) {
                this.current.title = named;
                this.sync();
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

    // The panel on screen as the state says, the state kept, the browser's history in step
    sync() {
        const { panel, current, history } = this;
        panel.classList.toggle('hud-panel--open', Boolean(current));
        panel.setAttribute('aria-hidden', current ? 'false' : 'true');
        panel.querySelector('.hud-panel-title').textContent = current?.title ?? '';
        panel.querySelector('.hud-panel-back').style.display = history.length ? '' : 'none';
        this.hud.classList.toggle('hud--panel-open', Boolean(current));
        // On a phone the sheet starts right under the top bar, whose height follows its content
        const topbar = document.getElementById('hud-topbar');
        if (topbar) {
            document.documentElement.style.setProperty('--hud-panel-top', `${topbar.getBoundingClientRect().bottom}px`);
        }
        store()?.set('hudPanels', JSON.stringify(current ? [current] : []));
        store()?.set('hudPanelHistory', JSON.stringify(history));
        // The browser's Back closes the panel or goes to the previous one: one history entry stands for "a panel is open"
        const onEntry = Boolean(window.history.state?.hudPanel);
        if (current && !onEntry) {
            window.history.pushState({ hudPanel: true }, '');
        } else if (!current && onEntry) {
            window.history.back();
        }
    }

    open(url, title, fromHistory = false) {
        if (this.current?.url === url) {
            this.current.title = title || this.current.title;
        } else {
            // The one replaced can be reopened, unless one is going back to it
            if (this.current && !fromHistory) {
                this.history = [...this.history, this.current].slice(-HISTORY_MAX);
            }
            this.current = { url, title: title || '' };
        }
        this.sync();
        this.load(url);
    }

    // Closed on purpose: the way back goes with it
    close() {
        if (this.current) {
            this.current = null;
            this.history = [];
            this.sync();
        }
    }

    back() {
        const previous = this.history.pop();
        if (previous) {
            this.open(previous.url, previous.title, true);
        }
    }

    // A second click on the same entry closes it
    toggle(url, title) {
        this.current?.url === url ? this.close() : this.open(url, title);
    }

    forget(part) {
        const keep = (entry) => !(entry?.url ?? '').includes(part);
        this.current = keep(this.current) ? this.current : null;
        this.history = this.history.filter(keep);
        this.sync();
    }

    // The panel left open before a reload comes back, with its way back
    restore() {
        try {
            this.current = JSON.parse(store()?.get('hudPanels') || '[]')[0] ?? null;
            this.history = JSON.parse(store()?.get('hudPanelHistory') || '[]');
        } catch {
            [this.current, this.history] = [null, []];
        }
        if (this.current) {
            this.sync();
            this.load(this.current.url);
        }
    }

    /* One delegate for every link with a fragment, wherever it is; in a
     * panel, the bare « Retour » (index.php) closes it, and the entry shown
     * reloads instead of closing */
    followLink(event) {
        const link = event.target.closest('a[href]');
        if (!link || event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey) {
            return;
        }
        const href = link.getAttribute('href');
        const inPanel = Boolean(link.closest('.hud-panel-content'));
        if (href === 'index.php' && inPanel) {
            event.preventDefault();
            this.close();
            return;
        }
        const fragment = panelUrl(href);
        if (fragment) {
            event.preventDefault();
            this.hud.classList.remove('hud--drawer-open');
            inPanel ? this.open(fragment, panelTitle(href)) : this.toggle(fragment, panelTitle(href));
        }
    }

    // A form whose action has a fragment is sent to it, its answer in the panel; any other is sent as usual
    async sendForm(event) {
        const form = event.target.closest('.hud-panel-content form');
        const fragment = form && !tutorialRuns() ? panelUrl(form.getAttribute('action') ?? '') : null;
        if (!fragment) {
            return;
        }
        event.preventDefault();
        const { content } = this;
        try {
            const response = await fetch(fragment, { method: 'POST', body: new URLSearchParams(new FormData(form)) });
            const html = await response.text();
            if (content === this.content) {
                injectLegacyFragment(content, html);
            }
        } catch {
            content.replaceChildren(element('p', 'hud-feed-empty', 'Impossible d\'envoyer le formulaire.'));
        }
    }

    // Wider: the panel over the whole width, without leaving the page
    setWide(wide) {
        this.hud.classList.toggle('hud--panel-wide', wide);
        store()?.set('hudPanelWide', wide ? '1' : '');
        this.panel.querySelector('.hud-panel-fullpage').title = wide ? 'Réduire le panneau' : 'Agrandir le panneau';
    }
}

/**
 * Brings the panel to life. `screens`: the panels drawn from data, each
 * [the fragment URLs it answers, a function drawing in the panel's content
 * given that URL]; the others are the game's HTML. Returns what the rest
 * of the page (and the legacy screens, through legacy-bridge.js) may ask
 * of it.
 */
export function mountPanels(hud, screens = []) {
    const router = new PanelRouter(hud, screens);
    window.addEventListener('popstate', () => {
        if (router.current) {
            router.history.length ? router.back() : router.close();
        }
    });
    document.addEventListener('click', (event) => router.followLink(event));
    document.addEventListener('submit', (event) => router.sendForm(event));
    // Escape closes what covers the panel first (a dialog, the result's sheet); a field that used it for itself says so (preventDefault)
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && router.current && !event.defaultPrevented
            && !covered()) {
            router.close();
        }
    });
    // Characteristics opens the upgrades straight away; inert during the tutorial
    document.getElementById('show-caracs')?.addEventListener('click', (event) => {
        event.preventDefault();
        if (!tutorialRuns()) {
            router.toggle('load_upgrades.php', 'Caractéristiques');
        }
    });
    router.panel.querySelector('.hud-panel-close').addEventListener('click', () => router.close());
    router.panel.querySelector('.hud-panel-back').addEventListener('click', () => router.back());
    router.panel.querySelector('.hud-panel-fullpage').addEventListener('click', () => router.setWide(!hud.classList.contains('hud--panel-wide')));
    router.setWide(store()?.get('hudPanelWide') === '1');
    if (!tutorialRuns()) {
        router.restore();
    }

    return {
        open: (url, title) => router.open(url, title),
        // The open panel read again, when `which` matches it
        reload: (which = /^/) => router.current && which.test(router.current.url) && router.load(router.current.url),
        navigate: (url) => {
            const fragment = panelUrl(url);
            fragment ? router.open(fragment, panelTitle(url)) : (document.location = url);
        },
        forget: (part) => router.forget(part),
        close: () => router.close(),
        refreshForumBadge,
    };
}
