/*
 * The spells, techniques and passives one has, in the HUD's panel, drawn
 * from api/board/spells.php with the game's panel markup
 * (load_upgrades.php?spells): the skills learned against the cap, a row
 * per skill with its button to forget it, then the skill trees, each
 * loaded when the player unfolds it (load_upgrades.php?tree=).
 */

import { confirm } from './dialog.js';
import { element } from './dom.js';
import { injectLegacyFragment } from './legacy-bridge.js';
import { drawTree } from './tree.js';

const COLUMNS = 11;
const NOTE_STYLE = 'text-align: center; margin: 6px 0; font-family: sans-serif; font-size: 1.05em;';

const cell = (row, tag, attributes = {}, ...children) => {
    const node = Object.assign(element(tag), attributes);
    node.append(...children);
    row.append(node);
    return node;
};
const image = (src) => Object.assign(element('img'), { src, width: 50 });
// A table and its body, where the rows go: the browser makes one when it parses the game's HTML
function table() {
    const node = Object.assign(element('table', 'box-shadow marbre'), { border: '1', cellSpacing: '0', align: 'center' });
    node.append(element('tbody'));
    return node;
}
const spacer = () => Object.assign(element('div'), { style: 'margin-top: 20px;' });

// The skills learned against the cap; over it, a second line says how to come back under
function count(data) {
    const over = data.learned > data.max;
    const line = (text) => Object.assign(element('p', '', text), { style: `color: ${over ? 'red' : 'var(--ink)'}; ${NOTE_STYLE}` });
    const lines = [line(`Compétences apprises : ${data.learned}/${data.max} (sorts + passifs cumulés)`)];
    if (over) {
        lines.push(line(`Vous dépassez la limite : oubliez-en pour repasser sous ${data.max}.`));
    }
    return lines;
}

function forgetButton(kind, row, over, forget) {
    const button = element('button', `row-action forget${over ? ' blink' : ''}`);
    button.title = `Oublier ${row.label}`;
    button.append(element('span', 'ra ra-burning-book'), 'Oublier');
    button.addEventListener('click', () => forget(kind, row));
    return button;
}

/* What a spell's last cell holds: who lends it (a worn item), « Sort de
 * base » for an innate one, else the button to forget it */
function spellAction(row, over, forget) {
    const note = (title, icon, text) => {
        const span = Object.assign(element('span', 'text-muted'), { title });
        span.append(element('span', `ra ${icon}`), ` ${text}`);
        return span;
    };
    if (row.grantedBy !== null) {
        return note('Sort accordé par un objet porté — hors plafond de compétences', 'ra-vest', row.grantedBy);
    }
    if (row.innate) {
        return note('Sort inné — hors plafond de compétences', 'ra-player', 'Sort de base');
    }
    return forgetButton('spell', row, over, forget);
}

function spellLine(row, over, forget) {
    const tr = element('tr');
    if (row.broken) {
        if (over) {
            tr.style.opacity = '0.5';
        }
        cell(tr, 'td', { colSpan: COLUMNS }, `Désolé, il y a un soucis : problème à remonter aux admins : le sort "${row.name}" semble mal configuré.`);
        return tr;
    }
    if (!row.usable || over) {
        tr.className = 'spell-row-muted';
    }
    if (!row.usable) {
        tr.title = 'Pré-requis ou emplacement de sort manquant';
    }
    cell(tr, 'td', { vAlign: 'top', width: '50' }, image(row.image));
    cell(tr, 'td', { align: 'left' }, element('strong', `action-type-name${row.tone ? ` action-type-name--${row.tone}` : ''}`, row.label));
    cell(tr, 'td', {}, drawTree(row.icon));
    cell(tr, 'td', {}, drawTree(row.cost));
    cell(tr, 'td', { align: 'center' }, row.bonus);
    cell(tr, 'td', { align: 'center' }, row.toHit);
    const durations = row.durations.length ? row.durations : ['—'];
    cell(tr, 'td', { align: 'center' }, ...durations.flatMap((line, i) => (i ? [element('br'), line] : [line])));
    cell(tr, 'td', { align: 'left' }, drawTree(row.effect));
    cell(tr, 'td', {}, row.type);
    cell(tr, 'td', { align: 'center' }, String(row.level));
    cell(tr, 'td', { className: 'item-actions' }, spellAction(row, over, forget));
    return tr;
}

function spellsTable(data, forget) {
    const over = data.learned > data.max;
    const spells = table();
    const head = (...titles) => {
        const tr = element('tr');
        titles.forEach(([title, span]) => cell(tr, 'th', span ? { colSpan: span } : {}, title));
        return tr;
    };
    const rows = spells.tBodies[0];
    rows.append(head(['Sorts et Techniques Possédés', COLUMNS]));
    if (data.spells.length) {
        rows.append(head(['Sort', 2], [''], ['Coût'], ['Bonus'], ['Touche'], ['Durée'], ['Description'], ['Type'], ['Niveau'], ['Action']));
        rows.append(...data.spells.map((row) => spellLine(row, over, forget)));
    } else {
        const tr = element('tr');
        cell(tr, 'td', { colSpan: COLUMNS, align: 'center' }, 'Aucun sort ni technique appris : les arbres ci-dessous montrent ce qui vous est ouvert.');
        rows.append(tr);
    }
    return spells;
}

function passivesTable(data, forget) {
    const passives = table();
    const title = element('tr');
    const font = Object.assign(element('font', '', 'Compétences Passives Possédées'), { color: 'blue' });
    cell(title, 'th', { colSpan: 6, style: 'background-color: rgba(0,0,139,0.1);' }, font);
    const head = element('tr');
    cell(head, 'th', { colSpan: 2 }, 'Passif');
    ['Description', 'Catégorie', 'Niveau', 'Action'].forEach((text) => cell(head, 'th', {}, text));
    passives.tBodies[0].append(title, head);
    for (const row of data.passives) {
        const tr = element('tr');
        if (!row.usable) {
            Object.assign(tr, { className: 'spell-row-muted', title: 'Pré-requis manquant : ce passif est sans effet' });
        }
        cell(tr, 'td', { width: '50' }, image(row.image));
        cell(tr, 'td', { align: 'left' }, element('b', '', row.label));
        cell(tr, 'td', { align: 'center' }, drawTree(row.text));
        const category = element('strong');
        category.append(drawTree(row.category));
        cell(tr, 'td', { align: 'center' }, category);
        cell(tr, 'td', { align: 'center', style: 'font-size: 0.9em; max-width: 300px;' }, row.level);
        cell(tr, 'td', { className: 'item-actions' }, forgetButton('passive', row, false, forget));
        passives.tBodies[0].append(tr);
    }
    return passives;
}

/* The trees, folded: each one's HTML (read-only, no script) comes the
 * first time it is unfolded, not with the panel */
function trees(data) {
    const box = element('div', 'ws-content');
    box.append(Object.assign(element('h2', '', 'Arbres de compétences'), { style: 'text-align:center' }));
    for (const tree of data.trees) {
        const details = element('details', 'ws-legend ws-overview');
        const summary = element('summary');
        summary.append(element('h3', '', tree.title));
        details.append(summary);
        details.addEventListener('toggle', async () => {
            if (!details.open || details.dataset.loaded) {
                return;
            }
            details.dataset.loaded = '1';
            const holder = element('div');
            details.append(holder);
            const response = await fetch(`load_upgrades.php?tree=${encodeURIComponent(tree.key)}`);
            injectLegacyFragment(holder, response.ok ? await response.text() : '');
            holder.replaceWith(...holder.childNodes);
        });
        box.append(details);
    }
    return box;
}

/**
 * Draws the spells in `content`. `panel`: reload (the panel) and refresh
 * (the board: forgetting changes the actions one may do).
 */
export async function showSpells(content, panel) {
    const response = await fetch('api/board/spells.php');
    if (!response.ok) {
        throw new Error(String(response.status));
    }
    const data = await response.json();
    // One forgetting at a time: every button waits for the answer
    const forget = async (kind, row) => {
        const buttons = [...content.querySelectorAll('.forget')];
        buttons.forEach((button) => { button.disabled = true; });
        if (!(await confirm(`Oublier ${row.label}?`))) {
            buttons.forEach((button) => { button.disabled = false; });
            return;
        }
        await fetch('api/board/spells.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ kind, name: row.name }),
        });
        panel.reload();
        panel.refresh();
    };
    const stylesheet = Object.assign(element('link'), { rel: 'stylesheet', href: data.stylesheet });
    content.replaceChildren(
        stylesheet, ...count(data), spellsTable(data, forget), spacer(),
        ...(data.passives.length ? [passivesTable(data, forget)] : []),
        spacer(), trees(data),
    );
}
