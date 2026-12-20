/*
 * The side panel's feeds drawn from data (FeedRenderer::mdjData,
 * eventsData), as load_chat.php and load_events.php write them for the
 * game's page: same classes, same data-* for the unread count and the
 * editing of one's message.
 */

import { element } from './dom.js';
import { drawTree } from './tree.js';

function authorLink({ id, name }) {
    return Object.assign(element('a', '', name), { href: `infos.php?targetId=${id}` });
}

const empty = (text) => element('p', 'hud-feed-empty', text);

/** The messages of the day; one's current one can be edited. */
export function mdjItems(items) {
    if (!items.length) {
        return [empty('Aucun message du jour récent.')];
    }
    return items.map((item) => {
        const box = element('div', 'hud-feed-item hud-feed-item--mdj');
        const author = element('strong');
        author.append(authorLink(item.author));
        box.append(author);
        if (item.own) {
            box.dataset.logId = item.logId;
            box.dataset.text = item.raw;
            const edit = Object.assign(element('button', 'hud-mdj-edit'), { type: 'button', title: 'Modifier' });
            edit.append(element('span', 'ra ra-quill-ink'));
            box.append(edit);
        }
        const text = element('div', 'hud-mdj-text');
        text.append(drawTree(item.text));
        box.append(text, element('div', 'hud-feed-meta', item.when));
        return box;
    });
}

/* An event: its text, the action's detail folded when the reader shows
 * them, who, when and where */
function eventItem(item) {
    const box = element('div', `hud-feed-item${item.outcome ? ` hud-feed-item--${item.outcome}` : ''}`);
    box.dataset.time = item.time;
    if (item.own) {
        box.dataset.own = '1';
    }
    const text = element('span', `log-${item.type}`);
    text.append(drawTree(item.text));
    box.append(text);
    if (item.detail) {
        const detail = element('details', 'hud-feed-detail');
        detail.append(element('summary', '', 'Détails'), drawTree(item.detail));
        box.append(detail);
    }
    const meta = element('div', 'hud-feed-meta');
    meta.append(authorLink(item.author), ` · ${item.when} · ${item.plan}`);
    box.append(meta);
    return box;
}

/** The events seen, and the way to the whole log. */
export function eventItems({ lastLogId, items }) {
    if (!items.length) {
        const none = empty('Aucun évènement récent.');
        none.dataset.logId = lastLogId;
        return [none];
    }
    const all = Object.assign(element('a', 'hud-feed-all', 'Tout voir'), { href: 'logs.php?light' });
    all.dataset.logId = lastLogId;
    return [...items.map(eventItem), all];
}
