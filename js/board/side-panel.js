/*
 * The HUD's side panel (SidePanelView), as js/hud.js runs it on the game's
 * page: the « Général » tab (messages of the day, and a form to post one
 * or edit one's own) and the « Événements » tab with its unread count.
 * The feeds come as data (api/board/feed.php, FeedRenderer) and are drawn
 * as the game's page shows them (feeds.js); the tab and the read mark are
 * kept under the same keys (window.aooStore).
 */

import { tell } from './dialog.js';
import { settings as store } from './page-state.js';
import { element } from './dom.js';
import { eventItems, mdjItems } from './feeds.js';

const FEEDS = {
    mdj: { pane: 'hud-feed-mdj', draw: mdjItems },
    events: { pane: 'hud-feed-events', draw: eventItems },
};
const SEEN_KEY = 'hudEventsSeen';
const byId = (id) => document.getElementById(id);

const activeTab = () => document.querySelector('.hud-tab--active')?.dataset.tab ?? 'mdj';
const items = () => [...byId('hud-feed-events').querySelectorAll('.hud-feed-item')];

/* Unread events: newer than the last visit to the tab, one's own actions
 * (data-own) never counted */
function updateBadge() {
    const lastSeen = Number(store()?.getLocal(SEEN_KEY)) || 0;
    const unread = items().filter((item) => !item.hasAttribute('data-own') && Number(item.dataset.time) > lastSeen).length;
    // Echoed on the phone bar's « Discussions » segment, the tab being out of sight there
    for (const badge of [byId('hud-events-badge'), document.querySelector('.hud-seg[data-index="0"] .hud-seg-badge')].filter(Boolean)) {
        badge.textContent = unread;
        badge.style.display = unread > 0 && activeTab() !== 'events' ? '' : 'none';
    }
}

function markSeen() {
    const latest = Math.max(0, ...items().map((item) => Number(item.dataset.time) || 0));
    if (latest > 0) {
        store()?.setLocal(SEEN_KEY, String(latest));
    }
    for (const badge of [byId('hud-events-badge'), document.querySelector('.hud-seg[data-index="0"] .hud-seg-badge')].filter(Boolean)) {
        badge.style.display = 'none';
    }
}

/** The last event the feed shows, 0 while it shows none: the server says whether there is more recent. */
const lastEvent = () => Number(byId(FEEDS.events.pane).querySelector('[data-log-id]')?.dataset.logId) || 0;

async function loadFeed(name) {
    const pane = byId(FEEDS[name].pane);
    try {
        const response = await fetch(`api/board/feed.php?feed=${name}`);
        if (!response.ok) {
            throw new Error(String(response.status));
        }
        pane.replaceChildren(...FEEDS[name].draw(await response.json()));
    } catch {
        pane.replaceChildren(element('p', 'hud-feed-empty', 'Impossible de charger le flux.'));
        return;
    }
    if (name === 'events') {
        activeTab() === 'events' ? markSeen() : updateBadge();
    }
}

function selectTab(tab) {
    document.querySelectorAll('.hud-tab').forEach((button) => button.classList.toggle('hud-tab--active', button.dataset.tab === tab));
    byId('hud-feed-mdj').style.display = tab === 'mdj' ? '' : 'none';
    byId('hud-feed-events').style.display = tab === 'events' ? '' : 'none';
    byId('hud-mdj-form').style.display = tab === 'mdj' ? '' : 'none';
    if (tab === 'events') {
        markSeen();
    }
    // A reload opens the feed one was reading
    store()?.set('hudFeedTab', tab);
    loadFeed(tab);
}

/** The message-of-the-day form: posting, or editing one of one's own messages. */
class MessageForm {
    constructor(onPosted) {
        this.form = byId('hud-mdj-form');
        this.input = byId('hud-mdj-input');
        this.editId = 0;
        this.onPosted = onPosted;
    }

    /* Editing: the input refilled, the form remembering which entry it
     * replaces; null leaves */
    edit(item) {
        document.querySelectorAll('.hud-feed-item--editing').forEach((other) => other.classList.remove('hud-feed-item--editing'));
        this.editId = item ? Number(item.dataset.logId) : 0;
        this.form.classList.toggle('hud-mdj-form--editing', Boolean(item));
        item?.classList.add('hud-feed-item--editing');
        this.input.value = item?.dataset.text ?? '';
        this.input.placeholder = item ? 'Modifier le message… (Échap pour annuler)' : 'Votre message du jour…';
        item && this.input.focus();
    }

    async send() {
        const text = this.input.value.trim();
        const button = this.form.querySelector('button');
        // Disabled: a first Enter is on its way
        if (!text || button.disabled) {
            return;
        }
        button.disabled = true;
        try {
            const response = await fetch('account.php?mdj', {
                method: 'POST',
                body: new URLSearchParams({ text, 'author-id': byId('player-avatar')?.dataset.id ?? '', 'edit-id': String(this.editId) }),
            });
            const answer = await response.text();
            if (!response.ok || answer.includes('Changement de personnage') || answer.includes('Message introuvable')) {
                tell('Erreur lors de la sauvegarde du message du jour, veuillez réessayer.');
                return;
            }
            // Posted: the field emptied and let go, so a phone keyboard closes
            this.edit(null);
            this.input.blur();
            this.onPosted();
        } finally {
            button.disabled = false;
        }
    }

    /* Enter sends, Shift+Enter breaks the line; on a touch keyboard (no
     * Shift) Enter breaks the line and the button sends; Escape leaves an edit */
    key(event) {
        if (event.key === 'Escape' && this.editId) {
            event.preventDefault();
            this.edit(null);
        }
        if (event.key === 'Enter' && !event.shiftKey && !matchMedia('(pointer: coarse)').matches) {
            event.preventDefault();
            this.form.requestSubmit();
        }
    }
}

/**
 * Brings the side panel to life: the two feeds, their tabs, the message of
 * the day. `onMessage` runs after one's message changed (it shows on one's
 * card), `onRefresh` when the player asks for fresh feeds. Returns refresh(), both feeds read again, refreshEvents() and
 * lastEvent().
 */
export function mountSidePanel({ onMessage = () => {}, onRefresh = () => {} } = {}) {
    const message = new MessageForm(() => {
        loadFeed('mdj');
        onMessage();
    });
    document.querySelectorAll('.hud-tab').forEach((button) => button.addEventListener('click', () => selectTab(button.dataset.tab)));
    byId('hud-feed-mdj').addEventListener('click', (event) => {
        const edit = event.target.closest('.hud-mdj-edit');
        if (edit) {
            message.edit(edit.closest('.hud-feed-item--mdj'));
        }
    });
    message.form.addEventListener('submit', (event) => {
        event.preventDefault();
        message.send();
    });
    message.input.addEventListener('keydown', (event) => message.key(event));

    const refresh = () => {
        loadFeed('mdj');
        loadFeed('events');
    };
    // Both feeds: the button belongs to both tabs
    byId('hud-feed-refresh').addEventListener('click', () => {
        refresh();
        onRefresh();
    });
    const tab = store()?.get('hudFeedTab') === 'events' ? 'events' : 'mdj';
    selectTab(tab);
    if (tab !== 'events') {
        // For its badge
        loadFeed('events');
    }
    return { refresh, refreshEvents: () => loadFeed('events'), lastEvent };
}
