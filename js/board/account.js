/*
 * The profile in the HUD's panel, drawn from api/board/account.php with
 * the game's panel markup (load_account.php, AccountView): the name and
 * password, the theme, then one row per option, the board's animation
 * rates and, for an admin, the console. Switching posts to account.php as
 * the game's page does; a board option is drawn again at once
 * (map-controls.js). The sub-pages (mail, password, pictures, story) are
 * the game's screens.
 */

import { askText, tell } from './dialog.js';
import { element } from './dom.js';
import { openLegacyConsole } from './legacy-bridge.js';
import { applyBoardOption } from './map-controls.js';
import { markAnimationQuality } from './motion.js';
import { drawTree } from './tree.js';

const THEMES = [['oldschool', 'Old-school'], ['light', 'Nouvelle interface (clair)'], ['dark', 'Nouvelle interface (sombre)'], ['grey', 'Nouvelle interface (gris)']];

const node = (tag, attributes = {}, ...children) => {
    const made = Object.assign(element(tag), attributes);
    made.append(...children);
    return made;
};
const linkButton = (href, ...label) => node('a', { href }, node('button', {}, ...label));
const post = (url, fields) => fetch(url, { method: 'POST', body: new URLSearchParams(fields) });
// What account.php answers in its #data block, as text
async function answerText(response) {
    const page = document.createElement('template');
    page.innerHTML = await response.text();
    return page.content.querySelector('#data')?.textContent.trim() ?? '';
}

async function rename(data) {
    if (data.renamed) {
        await tell('Vous avez déjà changé de nom une fois.\nDemandez à un Admin si vous souhaitez le modifier une fois de plus.');
        return;
    }
    const name = await askText('Nouveau nom:', '');
    if (name === null || name.trim() === '') {
        return;
    }
    if (name === data.name) {
        await tell('Le nouveau nom est identique à l\'ancien nom.');
        return;
    }
    await tell(await answerText(await post('account.php', { changeName: name })));
}

// The theme: light, dark and grey switch at once, anything with the old school lays the page out again
function themeRow(current) {
    const choices = node('td', { className: 'theme-choice' });
    for (const [value, label] of THEMES) {
        const radio = node('input', { type: 'radio', name: 'theme', className: 'theme-radio', value, checked: value === current });
        radio.addEventListener('change', async () => {
            const answer = await (await post('account.php', { theme: value })).text();
            if (answer.includes('error theme')) {
                await tell('Erreur lors du changement de thème.');
            } else if (value === 'oldschool' || document.body.classList.contains('theme-oldschool')) {
                location.reload();
            } else {
                document.body.classList.toggle('theme-dark', value === 'dark' || value === 'grey');
                document.body.classList.toggle('theme-grey', value === 'grey');
            }
        });
        const line = node('label', {}, radio, ` ${label}`);
        line.style.display = 'block';
        choices.append(line);
    }
    return node('tr', {}, node('td', {}, 'Thème', element('br'), node('sup', {}, 'Apparence et disposition du jeu')), choices);
}

/* An option switched: the view redrawn for « Rafraichir la Vue », the
 * board drawn again for its own options, else a word that it is done */
async function toggle(box, option) {
    if (option === 'reloadView') {
        await tell(await (await post('refresh_view.php', {})).text());
        box.checked = true;
        return;
    }
    if (!(await post('account.php', { option })).ok) {
        return;
    }
    box.checked = !box.checked;
    if (!applyBoardOption(option, box.checked)) {
        await tell('Changement effectué.');
    }
}

async function moveNextTurn(input) {
    if (!input.value) {
        await tell('Choisissez une date et une heure.');
        return;
    }
    const response = await post('api/player/set_next_turn.php', { nextTurn: input.value });
    const answer = await response.json().catch(() => ({}));
    if (!response.ok) {
        await tell(answer.error || 'Erreur lors du changement de tour.');
        return;
    }
    await tell(`Prochain tour déplacé au ${answer.formatted}.`);
    // The window to move it in starts again from the new turn
    location.reload();
}

function nextTurnCell(window) {
    if (window.moved) {
        return [node('sup', {}, 'À nouveau disponible après votre prochain tour')];
    }
    const input = node('input', { type: 'datetime-local', id: 'next-turn-input', min: window.min, max: window.max, value: window.min });
    const apply = node('button', { id: 'next-turn-apply' }, 'Appliquer');
    apply.addEventListener('click', (event) => {
        event.preventDefault();
        moveNextTurn(input);
    });
    return [' ', input, ' ', apply, ' '];
}

// What a row's second cell holds, by its kind
function control(row) {
    const wide = (button) => {
        button.style.width = '100%';
        return button;
    };
    switch (row.kind) {
    case 'portrait':
        return [node('a', { href: 'account.php?portraits' }, node('img', { src: row.image }))];
    case 'avatar':
        return [node('a', { href: 'account.php?avatars' }, node('img', { src: row.image, width: 50 }))];
    case 'nextTurn':
        return nextTurnCell(row.nextTurn);
    case 'tutorial':
        return [node('a', { href: 'index.php?replay_tutorial=1' }, wide(node('button', {}, 'Tutoriel')))];
    case 'mail':
        if (row.npc) {
            const off = wide(node('button', { disabled: true }, 'PNJ - Non disponible'));
            off.style.cssText += 'opacity: 0.5; cursor: not-allowed;';
            return [off];
        }
        return [node('a', { href: 'account.php?changeMail' }, wide(node('button', {}, 'Changer')))];
    default: {
        const box = node('input', { type: 'checkbox', className: 'option', checked: row.checked });
        box.dataset.option = row.key;
        box.addEventListener('click', (event) => {
            event.preventDefault();
            toggle(box, row.key);
        });
        return [' ', box, ' '];
    }
    }
}

// The board's animation rates, for this browser (AnimationQualityView)
function animationRow(row, animation) {
    const rates = node('div', { className: 'anim-quality-rates' });
    rates.setAttribute('role', 'radiogroup');
    rates.setAttribute('aria-label', 'Images par seconde des animations du plateau');
    for (const rate of animation.rates) {
        const button = node('button', { type: 'button' }, ...(rate.quality === 'off' ? [node('span', { className: 'anim-quality-pause' })] : [rate.label]));
        Object.assign(button.dataset, { quality: rate.quality, hint: rate.hint });
        button.setAttribute('role', 'radio');
        button.setAttribute('aria-label', rate.quality === 'off' ? 'Pause' : `${rate.label} images par seconde`);
        if (rate.quality === 'smooth') {
            button.append(node('span', { className: 'anim-quality-hd' }, 'HD'));
        }
        rates.append(button);
    }
    const preview = node('span', { className: 'anim-quality-preview' }, node('span', { className: 'anim-quality-preview-move' }));
    preview.firstChild.dataset.segments = '1';
    const menu = node('div', { className: 'anim-quality' }, node('div', { className: 'anim-quality-row' }, preview, rates), node('p', { className: 'anim-quality-hint' }));
    menu.dataset.default = animation.default;
    return node('tr', {}, node('td', { colSpan: 2 }, drawTree(row.label), menu));
}

/**
 * Draws the profile in `content`. Its rows' links open the game's
 * sub-pages in the panel (panels.js).
 */
export async function showAccount(content) {
    const response = await fetch('api/board/account.php');
    if (!response.ok) {
        throw new Error(String(response.status));
    }
    const data = await response.json();
    const renameButton = node('button', {}, 'Changer Nom');
    renameButton.dataset.change = 'name';
    renameButton.addEventListener('click', () => rename(data));
    const rows = node('tbody', {}, node('tr', {}, node('th', { colSpan: 2, align: 'center' }, 'Options du Profil')), themeRow(data.theme));
    for (const row of data.rows) {
        rows.append(row.kind === 'animation'
            ? animationRow(row, data.animation)
            : node('tr', {}, node('td', {}, ' ', drawTree(row.label), ' '), node('td', {}, ...control(row))));
    }
    if (data.console) {
        const open = node('input', { type: 'button', value: 'Ouvrir' });
        open.style.width = '100%';
        open.addEventListener('click', openLegacyConsole);
        rows.append(node('tr', {}, node('td', {}, 'Ouvrir la console (admin)'), node('td', {}, open)));
    }
    content.replaceChildren(
        linkButton('index.php', node('span', { className: 'ra ra-sideswipe' }), ' Retour'), renameButton,
        linkButton('account.php?changePsw', 'Changer Mot de Passe'),
        node('table', { border: '1', align: 'center', className: 'marbre' }, rows),
    );
    markAnimationQuality();
}
