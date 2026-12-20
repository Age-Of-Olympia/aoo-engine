/*
 * The HUD's selection strip and actions grid, drawn from what
 * api/board/observe.php says about a cell. The markup is the one js/hud.js
 * ends with on the game's page (composeSelection, relocateCardActions,
 * adaptPvFilter) after reshaping observe.php's HTML, so css/hud.css styles
 * both alike. The small widgets (name with effects, faction, text, status
 * badges, equipment, action icons) come as the server's own HTML.
 */

function element(name, className = '', text = '') {
    const node = document.createElement(name);
    if (className) {
        node.className = className;
    }
    if (text) {
        node.textContent = text;
    }
    return node;
}

function html(name, className, markup) {
    const node = element(name, className);
    node.innerHTML = markup;
    return node;
}

/** A line of the cell's contents, as observe.php's .case-infos: a picture, then a text. */
function caseInfos(text, image = null) {
    const line = element('div', 'case-infos');
    if (image) {
        line.append(image);
    }
    line.append(typeof text === 'string' ? element('div', 'text', text) : text);
    return line;
}

function picture(src, { title = '', rotation = 0, small = false } = {}) {
    const img = element('img');
    img.src = src;
    img.alt = '';
    if (title) {
        img.title = title;
    }
    if (rotation) {
        img.style.transform = `rotate(${rotation}deg)`;
    }
    if (small) {
        img.style.cssText += 'max-height:22px;vertical-align:middle;';
    }
    return img;
}

/** What lies on the cell (GroundLootView): each line, and the whole, picked up from one's own cell. */
function lootInfos(loot, pick) {
    const text = element('div', 'text');
    text.append(element('b', '', 'Au sol :'), element('br'));
    const takeButton = (fields) => {
        const button = element('button', 'ground-take');
        button.title = 'Ramasser cette ligne';
        button.append(element('span', 'ra ra-hand'));
        button.addEventListener('click', () => pick(fields));
        return button;
    };
    const line = (image, label, state, fields) => {
        const row = element('div', 'ground-line');
        row.append(picture(image, { small: true }), ` ${label}`, state);
        if (loot.onOwnCell) {
            row.append(' ', takeButton(fields));
        }
        return row;
    };
    for (const stack of loot.stacks) {
        text.append(line(stack.image, `${stack.label} x${stack.n}`, '', { itemId: stack.itemId }));
    }
    for (const exemplar of loot.exemplars) {
        const state = exemplar.broken
            ? html('span', '', ' — <font color="red"><b>brisé</b></font>')
            : ` — durabilité ${exemplar.durability}/${exemplar.durabilityMax}`;
        text.append(line(exemplar.image, exemplar.label, state, { instanceId: exemplar.instanceId }));
    }
    if (loot.onOwnCell) {
        const all = html('button', 'action action--direct', '<span class="ra ra-hand"></span> <span class="action-name">Tout ramasser</span>');
        all.id = 'pickup-own-tile';
        all.addEventListener('click', () => pick({}));
        text.append(all);
    } else {
        text.append(element('sup', '', 'Allez sur la case pour pouvoir ramasser.'));
    }
    return caseInfos(text, picture('img/tiles/loot.png', { title: 'Bourse' }));
}

/** The cell's contents, in observe.php's order. */
function tileLines(cell, { look, pick, takePassage }) {
    const lines = [];
    for (const found of cell.elements) {
        const text = element('div', 'text', found.label);
        text.append(element('br'));
        if (found.effectIcon) {
            text.append('Effet: ', element('span', `ra ${found.effectIcon}`));
        } else {
            text.append('Aucun effet.');
        }
        lines.push(caseInfos(text, picture(found.image, { rotation: found.rotation })));
    }
    // The others on the cell: a click looks at them instead
    for (const other of cell.entities.filter((entity) => entity.id !== cell.card?.id)) {
        const text = element('div', 'text', ' aussi ici : ');
        const link = element('a', 'case-other', other.name);
        link.href = '#';
        link.addEventListener('click', (event) => {
            event.preventDefault();
            look(other.id);
        });
        text.append(link, ` [${other.matricule}]`);
        lines.push(caseInfos(text));
    }
    if (cell.loot) {
        lines.push(lootInfos(cell.loot, pick));
    }
    if (cell.passage) {
        const button = html('button', 'action action--direct', `<span class="ra ra-hole-ladder"></span> <span class="action-name"></span>`);
        button.id = 'take-passage';
        button.querySelector('.action-name').textContent = cell.passage;
        button.addEventListener('click', takePassage);
        const text = element('div', 'text');
        text.append(button);
        lines.push(caseInfos(text));
    }
    for (const container of cell.containers) {
        const text = element('div', 'text');
        text.append(element('b', '', `Dans ${container.name} :`), element('br'));
        for (const entry of container.entries) {
            text.append(picture(entry.image, { small: true }), ` ${entry.label}`, element('br'));
        }
        lines.push(caseInfos(text));
    }
    if (cell.forbidden) {
        lines.push(caseInfos('⛔ Case non praticable.'));
    }
    if (cell.biomes.length) {
        lines.push(caseInfos(`🗺️ ${cell.biomes.length > 1 ? 'Biomes' : 'Biome'} : ${cell.biomes.join(' / ')}`));
        if (cell.wayUp) {
            lines.push(caseInfos(`🧭 ${cell.wayUp}`));
        }
    }
    if (cell.lineOfFireBlockedBy) {
        lines.push(caseInfos(`🏹 Ligne de tir bloquée par ${cell.lineOfFireBlockedBy}.`));
    }
    return lines;
}

/** The portrait, veiled from the bottom by the health lost, in the race's wound colour. */
function cardImage(card) {
    const image = element('div', 'card-image');
    const box = element('span', 'card-portrait-box');
    box.style.cssText = 'position:relative;display:block;';
    if (card.portraitHtml) {
        box.innerHTML = card.portraitHtml;
    } else {
        const portrait = element('img', 'card-portrait');
        portrait.src = card.portrait;
        box.append(portrait);
    }
    if (card.pvPct !== null) {
        const lost = Math.min(100, Math.max(0, 100 - card.pvPct));
        const veil = element('div', 'hud-pv-lost');
        veil.id = 'red-filter';
        veil.dataset.lost = lost;
        veil.style.height = `${lost}%`;
        veil.style.background = card.woundColor;
        box.append(veil);
    }
    const actionData = element('div');
    actionData.id = 'action-data';
    image.append(box, actionData);
    return image;
}

function entityCard(card, openTile) {
    const shell = element('div');
    shell.id = 'ui-card';
    if (card.raceColors) {
        shell.classList.add('race-colored');
        shell.style.setProperty('--race-bg', card.raceColors.bg);
        shell.style.setProperty('--race-fg', card.raceColors.fg);
    }
    const left = element('div', 'hud-sel-left');
    left.append(cardImage(card));

    const type = element('div', 'card-type', card.typeLabel);
    if (card.factionHtml) {
        type.append(' · ', html('div', 'card-faction', card.factionHtml));
    }
    const head = element('div', 'hud-sel-head');
    head.append(html('div', 'card-name', card.nameHtml), type);
    if (card.equipHtml) {
        head.insertAdjacentHTML('beforeend', card.equipHtml);
    }
    const main = element('div', 'hud-sel-main');
    main.append(head);
    if (card.statusHtml) {
        main.insertAdjacentHTML('beforeend', card.statusHtml);
    }
    if (card.textHtml.trim() !== '') {
        main.append(html('div', 'card-text hud-plaque', card.textHtml));
    }
    // Phones: the cell's contents open in a sheet from here (hidden elsewhere by css/hud.css)
    const tileButton = html('button', 'hud-sel-tile-btn', '<span class="ra ra-aware"></span> Voir le sol');
    tileButton.type = 'button';
    tileButton.title = 'Ce qu\'il y a sur la case';
    tileButton.addEventListener('click', openTile);
    main.append(tileButton);

    shell.append(left, main);
    return shell;
}

/**
 * Fills the selection strip with what the cell holds: the card of the
 * entity looked at, the cell's contents, its coordinates.
 */
export function renderSelection(cell, strip, handlers) {
    const selection = element('div', 'hud-sel');
    const lines = tileLines(cell, handlers);
    const tile = element('div', 'hud-sel-tile');
    tile.append(element('div', 'hud-sel-tile-title', 'Sur la case'), ...lines);
    const coords = element('div');
    coords.id = 'case-coords';
    const copy = element('button', '', `x${cell.x},y${cell.y},z${cell.z}`);
    copy.addEventListener('click', () => navigator.clipboard?.writeText(copy.textContent));
    coords.append(copy);
    // Phones: the cell's contents and coordinates open in the sheet; an empty floor gets a line
    const showTile = () => {
        if (!tile.isConnected) {
            tile.append(element('p', 'hud-sel-tile-empty', 'Il n\'y a rien ici.'));
            selection.insertBefore(tile, coords);
        }
        handlers.showNodes([tile, coords], selection);
    };
    if (cell.card) {
        selection.classList.toggle('hud-sel--building', cell.card.statusHtml.includes('building-status'));
        selection.append(entityCard(cell.card, showTile));
    } else {
        selection.classList.add('hud-sel--nocard');
    }
    if (lines.length) {
        selection.append(tile);
    }
    selection.append(coords);
    strip.replaceChildren(selection);
}

/** At rest, the strip names the place and its weather (js/hud.js renderIdleSelection). */
export function renderIdleSelection(strip, place, weather) {
    if (!place) {
        strip.replaceChildren();
        return;
    }
    const idle = element('div', 'hud-sel-idle');
    idle.append(element('div', 'hud-sel-idle-name', place));
    if (weather) {
        idle.append(element('div', 'hud-sel-idle-weather', `Météo : ${weather}`));
    }
    idle.append(element('div', 'hud-sel-idle-hint', 'Cliquez sur une case pour l\'observer.'));
    strip.replaceChildren(idle);
}

/** A link button of the card (Missive, Marchander…), disabled with its reason when out of reach. */
function linkButton(link) {
    const inner = `<span class="ra ${link.icon}"></span> <span class="action-name"></span>`;
    const button = html('button', 'action', inner);
    button.querySelector('.action-name').textContent = link.label;
    button.setAttribute('aria-label', link.label);
    if (link.url === null) {
        button.disabled = true;
        button.title = link.title ?? '';
        return button;
    }
    const anchor = element('a');
    anchor.href = link.url;
    anchor.append(button);
    return anchor;
}

/** The actions grid (#hud-actions): Missive, the viewer's actions on the card, then its links. */
export function renderActions(card, panel, act) {
    if (!card) {
        panel.replaceChildren();
        return;
    }
    /* The current card's markup to the letter (Ui::get_card, EntityCardView):
     * the « Fermer » button the HUD hides, and a line break after the
     * missive and each action. css/hud.css counts the grid's children
     * (:nth-child) to lay out the phone strip, so the same children give
     * the same strip. */
    const grid = element('div', 'card-actions');
    const close = html('button', 'action close-card', '<span class="ra ra-x-mark"></span> <span class="action-name">Fermer</span>');
    close.dataset.action = 'close-card';
    grid.append(close, element('br'));
    if (card.missive) {
        grid.append(linkButton(card.missive), element('br'));
    }
    for (const action of card.actions) {
        const costs = action.costs.join(', ').replaceAll('&', '&amp;').replaceAll('"', '&quot;').replaceAll('<', '&lt;');
        const icon = costs ? `<span flow="up" tooltip="Coût : ${costs}">${action.iconHtml}</span>` : action.iconHtml;
        const button = html('button', `action${action.usable ? '' : ' action--unusable'}`, `${icon} <span class="action-name"></span>`);
        button.querySelector('.action-name').textContent = action.label;
        button.setAttribute('aria-label', action.label);
        button.dataset.action = action.name;
        if (!action.usable) {
            button.disabled = true;
            button.title = 'Action indisponible, les pré-requis ne sont pas remplis';
            button.style.cssText = 'opacity:.45;filter:grayscale(1);cursor:not-allowed';
        }
        if (action.url) {
            const anchor = element('a');
            anchor.href = action.url;
            anchor.append(button);
            grid.append(anchor, element('br'));
            continue;
        }
        button.addEventListener('click', () => act(card, action));
        grid.append(button, element('br'));
    }
    for (const link of card.links) {
        grid.append(linkButton(link));
    }
    panel.replaceChildren(grid);
}
