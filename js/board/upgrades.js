/*
 * The characteristics in the HUD's panel, drawn from api/board/upgrades.php
 * with the game's panel markup (load_upgrades.php, UpgradesView in its HUD
 * form): the XP progress, then one row per carac, its value bare and with
 * the equipment, the effects that move it, and the button that buys its
 * next rank with Pi.
 */

import { confirm, tell } from './dialog.js';
import { element } from './dom.js';

const cell = (row, tag, ...children) => {
    const node = element(tag);
    node.append(...children);
    row.append(node);
    return node;
};

function progress(data) {
    const box = element('div', 'hud-xp-progress');
    const bar = element('div', 'progress-bar');
    const filled = element('div', 'bar', '\u00a0');
    filled.style.width = `${data.progress ?? ''}%`;
    bar.append(filled, element('div', 'text', `Xp : ${data.xp} / ${data.nextXp}`));
    box.append(bar, element('div', 'hud-xp-pi', `Rang ${data.rank} · Pi : ${data.pi}`));
    return box;
}

// Its value with the equipment when it differs, then the effects moving it, red for a malus, blue for a bonus
function equipped(row) {
    const nodes = row.tone ? [element('span', `tx-${row.tone}`, String(row.value))] : [];
    for (const effect of row.effects) {
        const icon = element('span', `ra ${effect.icon} tx-${effect.kind}`);
        icon.title = effect.name;
        nodes.push(' ', icon);
    }
    return nodes;
}

function line(row, buy) {
    const tr = element('tr');
    cell(tr, 'th', row.label).setAttribute('tooltip', row.tip);
    cell(tr, 'td', String(row.nude));
    cell(tr, 'td', ...equipped(row));
    const button = element('button', 'upgrade');
    button.dataset.carac = row.key;
    button.disabled = !row.usable;
    const price = element('font', '', `${row.cost} Pi`);
    price.color = row.usable ? 'green' : 'red';
    button.append('Améliorer (', price, ')');
    button.addEventListener('click', () => buy(row));
    cell(tr, 'td', button);
    return tr;
}

/**
 * Draws the characteristics in `content`. `panel`: reload (the panel) and
 * refresh (the board, its counters).
 */
export async function showUpgrades(content, panel) {
    const response = await fetch('api/board/upgrades.php');
    if (!response.ok) {
        throw new Error(String(response.status));
    }
    const data = await response.json();
    const table = Object.assign(element('table', 'box-shadow marbre'), { border: '1', align: 'center' });
    table.style.cssText = 'position:relative; margin-top: 60px;';
    const body = element('tbody');
    const head = element('tr');
    ['Carac.', 'Valeur', 'Équipé'].forEach((title) => cell(head, 'th', title));
    cell(head, 'th', element('span', 'ra ra-archery-target'));
    body.append(head);
    // One purchase at a time: every button waits for the answer
    const buy = async (row) => {
        const buttons = [...body.querySelectorAll('.upgrade')];
        buttons.forEach((button) => { button.disabled = true; });
        if (!(await confirm(`Augmenter ${row.label}?`))) {
            buttons.forEach((button, i) => { button.disabled = !data.rows[i].usable; });
            return;
        }
        const answer = await fetch('api/board/upgrades.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ carac: row.key }),
        });
        const { refusal } = answer.ok ? await answer.json() : { refusal: 'Erreur lors de l\'amélioration.' };
        if (refusal) {
            await tell(refusal);
        }
        panel.reload();
        panel.refresh();
    };
    body.append(...data.rows.map((row) => line(row, buy)));
    table.append(body);
    const wiki = Object.assign(element('a', '', 'wiki'), { href: 'https://age-of-olympia.net/wiki/doku.php?id=regles:combat', target: '_blank' });
    content.replaceChildren(
        progress(data), table, element('br'),
        `${data.pi} Points d'investissement (Pi)`, element('br'),
        'Familiarisez-vous avec les règles du jeu dans le ', wiki, '.', element('br'),
    );
}
