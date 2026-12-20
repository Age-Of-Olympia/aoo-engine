/*
 * The forum in the HUD's panel, drawn from api/board/forum.php with the
 * game's panel markup (load_forum.php): its home, the forums by category
 * with their unread topics, and one forum's topics, the pinned first.
 * A topic, the last posts, the search and writing open the game's screens
 * by their links (panels.js).
 */

import { element } from './dom.js';
import { refreshLegacyMailBadges } from './legacy-bridge.js';

const cell = (row, tag, attributes = {}, ...children) => {
    const node = Object.assign(element(tag), attributes);
    node.append(...children);
    row.append(node);
    return node;
};
const link = (href, ...children) => {
    const a = Object.assign(element('a'), { href });
    a.append(...children);
    return a;
};
const buttonLink = (href, text, icon = '') => {
    const button = element('button', icon ? 'newTopic' : '');
    button.append(...(icon ? [element('span', `ra ${icon}`), ` ${text}`] : [text]));
    return link(href, button);
};
// The unread topics, orange as the Forum button's badge; nothing when all are read
const unread = (n) => (n > 0 ? [' ', element('span', 'cartouche bulle-mini forum-unread-mini tx-bg-unread', String(n))] : []);

async function fetchForum(query = '') {
    const response = await fetch(`api/board/forum.php${query}`);
    if (!response.ok) {
        throw new Error(String(response.status));
    }
    return response.json();
}

/* The home: a heading row per category, a row per forum; a click on a
 * forum opens its topics */
async function showHome(content, panel) {
    const { categories } = await fetchForum();
    const table = Object.assign(element('table'), { border: '0', align: 'center', width: '500' });
    const rows = element('tbody');
    for (const category of categories) {
        const head = element('tr');
        cell(head, 'th', { width: '50', height: '50' });
        cell(head, 'th', {}, category.name, ...unread(category.unread));
        cell(head, 'th', { width: '1%' }, 'Sujets');
        rows.append(head);
        for (const forum of category.forums) {
            const tr = element('tr', 'tr-cat');
            const image = Object.assign(element('img'), { src: forum.image, width: 50, height: 50 });
            cell(tr, 'td', { className: 'forum' }, image);
            cell(tr, 'td', { className: 'forum' }, forum.name, ...unread(forum.unread));
            cell(tr, 'td', { className: 'forum', align: 'center' }, String(forum.topics));
            tr.addEventListener('click', () => panel.open(`load_forum.php?forum=${encodeURIComponent(forum.name)}`, forum.name));
            rows.append(tr);
        }
    }
    table.append(rows);
    const markAll = element('button', '', 'Tout marquer comme lu');
    markAll.id = 'forum-mark-all-read';
    // Every topic read at once: the counts are made again, on the home and the badges
    markAll.addEventListener('click', async () => {
        await fetch('api/forum/markAllAsRead.php', { method: 'POST' });
        panel.refreshBadges();
        refreshLegacyMailBadges();
        panel.reload();
    });
    const actions = element('div');
    actions.append(buttonLink('forum.php?lastPosts', 'Derniers messages'), ' ', buttonLink('forum.php?search', 'Recherche'), ' ', markAll);
    content.replaceChildren(table, actions);
}

// A topic's row: its title (bold, with a quill, while not all read), its author, its posts, who wrote last and when
function topicLine(topic) {
    const tr = element('tr', 'tr-forum');
    const href = `forum.php?topic=${encodeURIComponent(topic.id)}${topic.unread ? topic.nextLink : topic.lastLink}`;
    const title = element('div');
    if (topic.pinned) {
        title.append(element('i', 'ra ra-gavel'));
    }
    title.append(...(topic.unread ? [element('span', 'ra ra-quill-ink'), element('b', '', topic.title)] : [topic.title]));
    const waiting = element('i');
    waiting.append(Object.assign(element('font', '', '(en attente de traduction)'), { color: 'red' }));
    cell(tr, 'td', { align: 'left' }, link(href, ' ', title, ' ', ...(topic.waiting ? [waiting, ' '] : []), element('i', '', `Par ${topic.author}`), ' '));
    cell(tr, 'td', { align: 'center' }, link(href, ` ${topic.posts} `));
    const when = element('div');
    when.append(` ${topic.lastDate}`, element('br'), ` à ${topic.lastTime} `);
    const last = cell(tr, 'td', { align: 'right' }, link(`forum.php?topic=${encodeURIComponent(topic.id)}${topic.lastLink}`, ' ', element('span', '', `Par ${topic.lastAuthor}`), ' ', when, ' '));
    last.style.fontSize = '88%';
    return tr;
}

// One forum: where it is, its topics, and the way to start one, above and below the list
async function showTopics(content, name) {
    const forum = await fetchForum(`?forum=${encodeURIComponent(name)}`);
    const newTopic = () => buttonLink(`forum.php?newTopic=${encodeURIComponent(name)}`, 'Nouveau sujet', 'ra-quill-ink');
    const trail = element('div');
    trail.style.cssText = 'position: relative; text-align: left;';
    const top = newTopic();
    top.style.cssText = 'position: absolute; right: 0px; top: -10px;';
    trail.append(' ', link('forum.php', `Forum (${forum.category})`), ' > ', link(`forum.php?forum=${encodeURIComponent(forum.name)}`, forum.name), ' ', top);
    const table = Object.assign(element('table', 'marbre'), { border: '1', align: 'center' });
    const rows = element('tbody');
    const head = element('tr');
    cell(head, 'th', {}, 'Sujet');
    cell(head, 'th', { width: '1%' }, 'Réponses');
    cell(head, 'th', { width: '100px' }, 'Dernière');
    rows.append(head, ...forum.topics.map(topicLine));
    table.append(rows);
    const bottom = element('div');
    bottom.append(newTopic());
    content.replaceChildren(trail, table, bottom);
}

/**
 * Draws the forum screen `url` asks for in `content`: its home
 * (load_forum.php) or a forum's topics (?forum=). `panel`: open, reload
 * and refreshBadges (the Forum button's unread count).
 */
export function showForum(content, url, panel) {
    const forum = new URLSearchParams(url.split('?')[1] ?? '').get('forum');
    return forum ? showTopics(content, forum) : showHome(content, panel);
}
