/*
 * The HUD's side panel (SidePanelView), as js/hud.js runs it on the game's
 * page: the « Général » tab (messages of the day, and a form to post one
 * or edit one's own) and the « Événements » tab with its unread count.
 * The feeds are load_chat.php's and load_events.php's HTML (FeedRenderer),
 * shared with the game's page; the tab and the read mark are kept under
 * the same keys (window.aooStore).
 */

const FEEDS = {
    mdj: { url: 'load_chat.php', pane: 'hud-feed-mdj' },
    events: { url: 'load_events.php', pane: 'hud-feed-events' },
};
const SEEN_KEY = 'hudEventsSeen';
const store = () => window.aooStore;
const $ = (id) => document.getElementById(id);

const activeTab = () => document.querySelector('.hud-tab--active')?.dataset.tab ?? 'mdj';
const items = () => [...$('hud-feed-events').querySelectorAll('.hud-feed-item')];

/* Unread events: newer than the last visit to the tab, one's own actions
 * (data-own) never counted */
function updateBadge() {
    const lastSeen = Number(store()?.getLocal(SEEN_KEY)) || 0;
    const unread = items().filter((item) => !item.hasAttribute('data-own') && Number(item.dataset.time) > lastSeen).length;
    // Echoed on the phone bar's « Discussions » segment, the tab being out of sight there
    for (const badge of [$('hud-events-badge'), document.querySelector('.hud-seg[data-index="0"] .hud-seg-badge')].filter(Boolean)) {
        badge.textContent = unread;
        badge.style.display = unread > 0 && activeTab() !== 'events' ? '' : 'none';
    }
}

function markSeen() {
    const latest = Math.max(0, ...items().map((item) => Number(item.dataset.time) || 0));
    if (latest > 0) {
        store()?.setLocal(SEEN_KEY, String(latest));
    }
    for (const badge of [$('hud-events-badge'), document.querySelector('.hud-seg[data-index="0"] .hud-seg-badge')].filter(Boolean)) {
        badge.style.display = 'none';
    }
}

async function loadFeed(name) {
    const pane = $(FEEDS[name].pane);
    try {
        const response = await fetch(FEEDS[name].url, { method: 'POST' });
        if (!response.ok) {
            throw new Error(String(response.status));
        }
        pane.innerHTML = await response.text();
    } catch {
        pane.innerHTML = '<p class="hud-feed-empty">Impossible de charger le flux.</p>';
        return;
    }
    if (name === 'events') {
        activeTab() === 'events' ? markSeen() : updateBadge();
    }
}

/**
 * Brings the side panel to life. `onMessage` runs after one's message of
 * the day changed (it shows on one's card). Returns `refresh()`, for after
 * an action: both feeds again.
 */
export function mountSidePanel({ onMessage = () => {} } = {}) {
    const form = $('hud-mdj-form');
    const input = $('hud-mdj-input');
    let editId = 0;

    function selectTab(tab) {
        document.querySelectorAll('.hud-tab').forEach((button) => button.classList.toggle('hud-tab--active', button.dataset.tab === tab));
        $('hud-feed-mdj').style.display = tab === 'mdj' ? '' : 'none';
        $('hud-feed-events').style.display = tab === 'events' ? '' : 'none';
        form.style.display = tab === 'mdj' ? '' : 'none';
        if (tab === 'events') {
            markSeen();
        }
        // A reload opens the feed one was reading
        store()?.set('hudFeedTab', tab);
        loadFeed(tab);
    }
    document.querySelectorAll('.hud-tab').forEach((button) => button.addEventListener('click', () => selectTab(button.dataset.tab)));

    /* Editing one of one's own messages: the input refilled, the form
     * remembering which entry it replaces; Escape leaves */
    function editMode(item) {
        document.querySelectorAll('.hud-feed-item--editing').forEach((other) => other.classList.remove('hud-feed-item--editing'));
        editId = item ? Number(item.dataset.logId) : 0;
        form.classList.toggle('hud-mdj-form--editing', Boolean(item));
        if (item) {
            item.classList.add('hud-feed-item--editing');
            input.value = item.dataset.text ?? '';
            input.placeholder = 'Modifier le message… (Échap pour annuler)';
            input.focus();
        } else {
            input.value = '';
            input.placeholder = 'Votre message du jour…';
        }
    }
    $('hud-feed-mdj').addEventListener('click', (event) => {
        const edit = event.target.closest('.hud-mdj-edit');
        if (edit) {
            editMode(edit.closest('.hud-feed-item--mdj'));
        }
    });

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        const text = input.value.trim();
        if (!text) {
            return;
        }
        const send = form.querySelector('button');
        send.disabled = true;
        try {
            const response = await fetch('account.php?mdj', {
                method: 'POST',
                body: new URLSearchParams({ text, 'author-id': $('player-avatar')?.dataset.id ?? '', 'edit-id': String(editId) }),
            });
            const answer = await response.text();
            if (!response.ok || answer.includes('Changement de personnage') || answer.includes('Message introuvable')) {
                alert('Erreur lors de la sauvegarde du message du jour, veuillez réessayer.');
                return;
            }
            // Posted: the field emptied and let go, so a phone keyboard closes
            editMode(null);
            input.blur();
            loadFeed('mdj');
            onMessage();
        } finally {
            send.disabled = false;
        }
    });

    /* Enter sends, Shift+Enter breaks the line; on a touch keyboard (no
     * Shift) Enter breaks the line and the button sends */
    input.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && editId) {
            editMode(null);
        }
        if (event.key === 'Enter' && !event.shiftKey && !matchMedia('(pointer: coarse)').matches) {
            event.preventDefault();
            form.requestSubmit();
        }
    });

    const refresh = () => {
        loadFeed('mdj');
        loadFeed('events');
    };
    // Both feeds: the button belongs to both tabs
    $('hud-feed-refresh').addEventListener('click', () => {
        refresh();
        onMessage();
    });

    loadFeed('events');
    selectTab(store()?.get('hudFeedTab') === 'events' ? 'events' : 'mdj');
    return { refresh };
}
