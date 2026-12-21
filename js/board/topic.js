/*
 * A forum topic or a missive in the HUD's panel, drawn from
 * api/board/topic.php with the game's panel markup (load_forum.php?topic=,
 * TopicView): one page of posts, each with its author, its text, its
 * rewards and cookies, and what the reader may do (give, edit, moderate),
 * then the way to reply and the pages. A missive's recipients and the
 * reward picker are still the game's HTML, through legacy-bridge.js.
 */

import { askText, confirm, tell } from './dialog.js';
import { element } from './dom.js';
import { injectLegacyFragment } from './legacy-bridge.js';
import { drawTree } from './tree.js';

const MODERATION_ASKS = {
    delete: 'Supprimer ce message ? Les joueurs verront « Message supprimé par la modération ». Restaurable.',
    hide: 'Masquer ce message ? Il disparaît pour les joueurs, sans trace. Restaurable.',
};

const node = (tag, attributes = {}, ...children) => {
    const made = Object.assign(element(tag), attributes);
    made.append(...children);
    return made;
};
const link = (href, ...children) => node('a', { href }, ...children);

async function postJson(url, payload) {
    const response = await fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload) });
    return response.ok ? response.json() : { error: 'Erreur lors de la requête.' };
}

// The author's block: portrait, name and number, race and standing, faction and role, and the post's number and date
function authorRow(post, topic, greyed) {
    const { author } = post;
    const tr = node('tr', { className: 'tr-topic2 box-shadow' });
    tr.style.cssText = greyed;
    const portrait = node('img', { className: 'box-shadow', src: author.mini, width: 50 });
    tr.append(node('td', { width: '50' }, link(`infos.php?targetId=${author.id}`, portrait)));
    const who = node('td', { align: 'left', vAlign: 'top' });
    who.style.position = 'relative';
    const meta = (...children) => {
        const div = node('div', { className: 'post-author-meta' }, ...children);
        div.style.fontSize = '88%';
        return div;
    };
    const standing = node('i', {}, `${author.race}${author.npc ? ' - PNJ' : ''} - `, link(`infos.php?targetId=${author.id}&reputation`, author.reputation), ` Rang ${author.rank}`);
    const factionIcon = node('span', { className: `ra ${author.faction.icon}` });
    factionIcon.style.fontSize = '1.3em';
    const date = node('div', { id: post.name, className: 'post-date' },
        ' ', link(`forum.php?topic=${topic.name}&page=${post.page}#${post.name}`, `#${post.number}`), ' ', element('br'), ' ',
        node('span', { className: 'tx-grey' }, element('span', '', post.date), element('br'), element('span', '', post.time)), ' ');
    date.style.cssText = 'position: absolute; right: 0; top: 0; text-align: right';
    date.lastElementChild.style.fontSize = '75%';
    who.append(
        node('div', {}, link(`infos.php?targetId=${author.id}`, author.name), `, mat.${author.matricule}`),
        meta(standing),
        meta(link(`faction.php?faction=${author.faction.id}`, author.faction.name), ' ', factionIcon, ' (', node('i', {}, author.faction.role), ')'),
        ' ', date, ' ',
    );
    tr.append(who);
    return tr;
}

/* Under the text: the rewards given (a click shows who gave it), the gift
 * and edit links, the moderation, then the cookies */
function rewardsBox(post, gestures) {
    const rewards = node('div', { className: 'post-rewards' }, ' ');
    for (const reward of post.rewards) {
        const image = node('img', { src: reward.image, title: reward.title });
        const said = node('span', {}, '\u00a0');
        image.addEventListener('click', () => {
            rewards.querySelectorAll('span:not(.give-reward-span)').forEach((span) => { span.textContent = ''; });
            said.textContent = reward.title;
        });
        rewards.append(image, said);
    }
    const edit = () => link(`forum.php?edit=${post.name}`, 'Edit');
    if (post.gift) {
        const gift = node('img', { className: 'give-reward', src: 'img/ui/forum/gift.webp' });
        const answer = node('span', { className: 'give-reward-span' }, ...(post.edit ? [edit()] : []));
        gift.addEventListener('click', () => gestures.reward(post, answer));
        rewards.append(' ', gift, ' ', answer);
    } else if (post.edit) {
        rewards.append(' ', node('span', { className: 'give-reward-span' }, ' ', edit(), ' '));
    }
    for (const [action, label] of Object.entries(post.moderation)) {
        const act = link('#', label);
        act.addEventListener('click', (event) => {
            event.preventDefault();
            gestures.moderate(action, post);
        });
        rewards.append(' ', node('span', { className: 'give-reward-span' }, act));
    }
    const box = node('div', { className: 'post-rewards-container' }, ' ', rewards);
    if (post.cookies) {
        box.append(cookies(post, gestures));
    }
    box.append(' ');
    return box;
}

// The cookies: how many and who gave them; the reader gives one unless refused why
function cookies(post, gestures) {
    const { refusal, tooltip, count } = post.cookies;
    const image = node('img', { className: `give-cookie${refusal !== null ? ' disable' : ''}`, src: 'img/ui/forum/cookie.png' });
    const counter = node('span', { className: 'cookie-giver' }, String(count));
    counter.setAttribute('tooltip', tooltip);
    counter.setAttribute('flow', 'right');
    if (refusal !== null) {
        image.title = refusal;
    } else {
        // Given, it is greyed and gives no more; refused, it may be tried again
        image.addEventListener('click', () => image.classList.contains('disable') || gestures.cookie(post, image, counter));
    }
    return node('div', { className: 'cookie-container' }, ...(refusal !== null ? [' '] : []), image, counter);
}

function postRows(post, topic, gestures) {
    // Deleted or hidden: greyed out, spotted without reading the text
    const greyed = post.deleted ? 'opacity: .45; filter: grayscale(1);' : '';
    const text = node('td', { colSpan: 2, align: 'left', vAlign: 'top' }, drawTree(post.text), rewardsBox(post, gestures));
    text.dataset.post = post.name;
    const body = node('tr', { className: 'tr-topic1' }, text);
    body.style.cssText = greyed;
    return [authorRow(post, topic, greyed), body];
}

// The posts' count, the last post, and the pages, the current one underlined
function pages(topic) {
    const list = [`${topic.total} posts: `, link(`forum.php?topic=${topic.name}&page=${topic.pages}#last`, 'dernier'), element('br')];
    for (let page = 1; page <= topic.pages; page++) {
        const label = page === topic.page ? node('u', {}, node('b', {}, `page ${page}`)) : `page ${page}`;
        list.push(link(`forum.php?topic=${topic.name}&page=${page}`, label), ' ');
    }
    return list;
}

/** The topic's gestures, each followed by `done` (the panel drawn again). */
class TopicGestures {
    constructor(topic, done) {
        this.topic = topic;
        this.done = done;
    }

    // The game's reward picker, in place of the answer next to the gift
    async reward(post, answer) {
        const response = await fetch('forum.php?rewards', { method: 'POST', body: new URLSearchParams({ post: post.name }) });
        const page = document.createElement('template');
        page.innerHTML = await response.text();
        injectLegacyFragment(answer, page.content.querySelector('#data')?.innerHTML ?? '');
    }

    async cookie(post, image, counter) {
        const answer = await postJson('api/forum/cookie.php', { 'post-name': post.name });
        if (answer.error) {
            await tell(answer.error);
            return;
        }
        image.classList.add('disable');
        counter.setAttribute('tooltip', answer.message);
        counter.textContent = String(Number(counter.textContent) + 1);
    }

    async moderate(action, post) {
        if (MODERATION_ASKS[action] && !(await confirm(MODERATION_ASKS[action]))) {
            return;
        }
        await this.send({ action, name: String(post.name) });
    }

    async rename() {
        const title = await askText('Nouveau titre du sujet :', this.topic.title);
        if (title && title.trim()) {
            await this.send({ action: 'rename', name: this.topic.name, title: title.trim() });
        }
    }

    async send(payload) {
        const answer = await postJson('api/forum/moderate.php', payload);
        answer.error ? await tell(answer.error) : this.done();
    }
}

/**
 * Draws the topic `url` asks for (load_forum.php?topic=&page=, and the post
 * after #) in `content`. `panel`: open (the reply form) and reload. The
 * panel recounts the unread badges after a topic (panels.js).
 */
export async function showTopic(content, url, panel) {
    const [query, anchor] = url.split('#');
    const asked = new URLSearchParams(query.split('?')[1] ?? '');
    const response = await fetch(`api/board/topic.php?topic=${encodeURIComponent(asked.get('topic'))}${asked.get('page') ? `&page=${encodeURIComponent(asked.get('page'))}` : ''}`);
    if (!response.ok) {
        throw new Error(String(response.status));
    }
    const topic = await response.json();
    const gestures = new TopicGestures(topic, () => panel.reload());
    const title = node('h2', { className: 'hud-panel-topic-title' }, topic.title);
    if (topic.rename) {
        const rename = link('#', 'Renommer');
        rename.style.fontSize = '50%';
        rename.addEventListener('click', (event) => {
            event.preventDefault();
            gestures.rename();
        });
        title.append(' ', rename);
    }
    const named = node('div', { hidden: true });
    named.dataset.panelTitle = topic.missive ? 'Missives' : 'Forum';
    const recipients = element('div');
    const trail = node('div', {}, ' ', link('forum.php', `Forum (${topic.category})`), ' > ', link(`forum.php?forum=${topic.forum}`, topic.forum), ' > ', link(`forum.php?topic=${topic.name}`, topic.title), ' ');
    const table = node('table', { border: '0', align: 'center', className: 'marbre box-shadow', cellSpacing: '0' });
    table.style.width = '100%';
    table.append(node('tbody', {}, ...topic.posts.flatMap((post) => postRows(post, topic, gestures))));
    const after = [node('div', { id: 'last' })];
    if (topic.reply !== null) {
        const reply = node('button', { className: 'reply' }, `${topic.reply} `);
        reply.addEventListener('click', () => panel.open(`load_forum.php?reply=${topic.name}`, 'Répondre'));
        after.push(node('div', {}, ' ', reply, ' '));
    }
    if (topic.closed) {
        after.push(node('div', {}, 'Sujet fermé.'));
    }
    content.replaceChildren(named, title, recipients, trail, table, ...after, ...pages(topic));
    // The posts are in: the recipients' block may grey their rewards as on the game's page
    if (topic.missive) {
        const fragment = await fetch(`load_forum.php?recipients=${topic.name}`);
        injectLegacyFragment(recipients, fragment.ok ? await fragment.text() : '');
        recipients.replaceWith(...recipients.childNodes);
    }
    if (anchor) {
        content.querySelector(`[id="${CSS.escape(anchor)}"]`)?.scrollIntoView();
    }
}
