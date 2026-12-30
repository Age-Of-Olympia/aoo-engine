/*
 * The HUD's selection strip and actions grid, drawn from what
 * api/board/observe.php says about a cell, in the markup js/hud.js ends
 * with on the game's page (composeSelection, relocateCardActions), so
 * css/hud.css styles both alike. No HTML is parsed.
 */

import { disarmActions } from './action-hint.js';
import { actionIcon, entityCard, glyph, pickHint } from './card.js';
import { element } from './dom.js';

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

/** An action-like button: its icon and its name. */
function actionButton(className, icon, name) {
    const button = element('button', className);
    button.append(icon, ' ', element('span', 'action-name', name));
    return button;
}

/** What lies on the cell (GroundLootView): each line, and the whole, picked up from one's own cell. */
function lootInfos(loot, pick) {
    const text = element('div', 'text');
    text.append(element('b', '', 'Au sol :'), element('br'));
    const takeButton = (fields) => {
        const button = element('button', 'ground-take');
        button.title = 'Ramasser cette ligne';
        button.append(glyph('ra-hand'));
        button.addEventListener('click', () => pick(fields));
        return button;
    };
    const line = (image, label, state, fields) => {
        const row = element('div', 'ground-line');
        row.append(picture(image, { small: true }), ` ${label}`, ...state);
        if (loot.onOwnCell) {
            row.append(' ', takeButton(fields));
        }
        return row;
    };
    for (const stack of loot.stacks) {
        text.append(line(stack.image, `${stack.label} x${stack.n}`, [], { itemId: stack.itemId }));
    }
    for (const exemplar of loot.exemplars) {
        const broken = element('font');
        broken.color = 'red';
        broken.append(element('b', '', 'brisé'));
        const state = exemplar.broken ? [' — ', broken] : [` — durabilité ${exemplar.durability}/${exemplar.durabilityMax}`];
        text.append(line(exemplar.image, exemplar.label, state, { instanceId: exemplar.instanceId }));
    }
    if (loot.onOwnCell) {
        const all = actionButton('action action--direct', glyph('ra-hand'), 'Tout ramasser');
        all.id = 'pickup-own-tile';
        all.addEventListener('click', () => pick({}));
        text.append(all);
    } else {
        text.append(element('sup', '', 'Allez sur la case pour pouvoir ramasser.'));
    }
    return caseInfos(text, picture('img/tiles/loot.png', { title: 'Bourse' }));
}

/** The cell's contents, in observe.php's order. */
function elementLine(found) {
    const text = element('div', 'text', found.label);
    text.append(element('br'), ...(found.effectIcon ? ['Effet: ', glyph(found.effectIcon)] : ['Aucun effet.']));
    return caseInfos(text, picture(found.image, { rotation: found.rotation }));
}

// Another one on the cell: a click looks at them instead
function otherLine(other, look) {
    const text = element('div', 'text', ' aussi ici : ');
    const link = element('a', 'case-other', other.name);
    link.href = '#';
    link.addEventListener('click', (event) => {
        event.preventDefault();
        look(other.id);
    });
    text.append(link, ` [${other.matricule}]`);
    return caseInfos(text);
}

function passageLine(passage, takePassage) {
    const button = actionButton('action action--direct', glyph('ra-hole-ladder'), passage);
    button.id = 'take-passage';
    button.addEventListener('click', takePassage);
    const text = element('div', 'text');
    text.append(button);
    return caseInfos(text);
}

function containerLine(container) {
    const text = element('div', 'text');
    text.append(element('b', '', `Dans ${container.name} :`), element('br'));
    for (const entry of container.entries) {
        text.append(picture(entry.image, { small: true }), ` ${entry.label}`, element('br'));
    }
    return caseInfos(text);
}

/* A carcass beside the character: what is left on it */
function carcassLine(carcass) {
    const text = element('div', 'text');
    if (!carcass.withinReach) {
        text.append(element('sup', '', 'Approchez-vous pour dépecer la carcasse.'));
        return caseInfos(text);
    }
    text.append(element('b', '', 'Sur la carcasse :'), element('br'));
    for (const entry of carcass.entries) {
        const row = element('div', 'ground-line');
        row.append(picture(entry.image, { small: true }), ` ${entry.label}`);
        text.append(row);
    }
    return caseInfos(text);
}

// What the ground says: blocked, its biomes and the way up, the line of fire
function groundLines(cell) {
    const biomes = cell.biomes.length ? `🗺️ ${cell.biomes.length > 1 ? 'Biomes' : 'Biome'} : ${cell.biomes.join(' / ')}` : null;
    return [
        cell.forbidden && '⛔ Case non praticable.',
        biomes,
        biomes && cell.wayUp && `🧭 ${cell.wayUp}`,
        cell.lineOfFireBlockedBy && `🏹 Ligne de tir bloquée par ${cell.lineOfFireBlockedBy}.`,
    ].filter(Boolean).map((line) => caseInfos(line));
}

function tileLines(cell, { look, pick, takePassage }) {
    return [
        ...cell.elements.map(elementLine),
        ...cell.entities.filter((entity) => entity.id !== cell.card?.id).map((other) => otherLine(other, look)),
        ...(cell.loot ? [lootInfos(cell.loot, pick)] : []),
        ...(cell.passage ? [passageLine(cell.passage, takePassage)] : []),
        ...cell.containers.map(containerLine),
        ...(cell.carcass ? [carcassLine(cell.carcass)] : []),
        ...groundLines(cell),
    ];
}

/**
 * Fills the selection strip with what the cell holds: the card of the
 * entity looked at, the cell's contents, its coordinates. On phones the
 * contents and coordinates open in the sheet (`handlers.showNodes`); an
 * empty floor gets a line.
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
    const openTile = () => {
        if (!tile.isConnected) {
            tile.append(element('p', 'hud-sel-tile-empty', 'Il n\'y a rien ici.'));
            selection.insertBefore(tile, coords);
        }
        handlers.showNodes([tile, coords], selection);
    };
    if (cell.card) {
        // Any state badge, a building's or a family's, gives the card its building layout (js/hud.js)
        selection.classList.toggle('hud-sel--building', cell.card.status !== null || cell.card.familyStatus !== null);
        selection.append(entityCard(cell.card, { openTile }));
    } else {
        selection.classList.add('hud-sel--nocard');
    }
    if (lines.length) {
        selection.append(tile);
    }
    selection.append(coords);
    strip.replaceChildren(selection, ...[cell.card && pickHint(cell.card)].filter(Boolean));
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
    const button = actionButton('action', glyph(link.icon), link.label);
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

/* What the cell itself offers, done in one click: a carcass beside the character, a plant under its feet */
function cellGestures(cell, { pick, butcher }) {
    const gesture = (icon, name, run) => {
        const button = actionButton('action action--direct', glyph(icon), name);
        button.setAttribute('aria-label', name);
        button.addEventListener('click', () => {
            button.disabled = true;
            run();
        });
        return button;
    };
    return [
        ...(cell?.carcass?.entries.length ? [gesture('ra-bone-knife', 'Dépecer', () => butcher(cell.x, cell.y))] : []),
        ...(cell?.pickable ? [gesture('ra-hand', 'Cueillir', () => pick({ plants: 1 }))] : []),
    ];
}

/** The actions grid (#hud-actions): Missive, the viewer's actions on the card, its links, then what the cell offers. */
export function renderActions(cell, panel, handlers) {
    disarmActions();
    const card = cell?.card;
    if (!card) {
        panel.replaceChildren();
        return;
    }
    const grid = element('div', 'card-actions');
    if (card.missive) {
        grid.append(linkButton(card.missive));
    }
    for (const action of card.actions) {
        const icon = actionIcon(action.icon, action.incoming);
        // The cost shows in the button's hint (action-hint.js)
        const costed = action.costs.length ? element('span') : icon;
        if (action.costs.length) {
            costed.setAttribute('flow', 'up');
            costed.setAttribute('tooltip', `Coût : ${action.costs.join(', ')}`);
            costed.append(icon);
        }
        const button = actionButton(`action${action.incoming ? ' player-exchange-incoming' : ''}${action.usable ? '' : ' action--unusable'}`, costed, action.label);
        button.setAttribute('aria-label', action.label);
        button.dataset.action = action.name;
        button.dataset.targetId = card.id;
        button.dataset.group = action.group;
        if (action.refusal !== null) {
            button.dataset.refusal = action.refusal;
        } else if (action.lacking !== null) {
            button.dataset.lacking = action.lacking;
        }
        if (!action.usable) {
            button.disabled = true;
            button.title = 'Action indisponible, les pré-requis ne sont pas remplis';
            button.style.cssText = 'opacity:.45;filter:grayscale(1);cursor:not-allowed';
        }
        if (action.url) {
            const anchor = element('a');
            anchor.href = action.url;
            anchor.append(button);
            grid.append(anchor);
            continue;
        }
        button.addEventListener('click', () => handlers.act(card, action));
        grid.append(button);
    }
    card.links.forEach((link) => grid.append(linkButton(link)));
    grid.append(...cellGestures(cell, handlers));
    // Drawn again under the keyboard's focus: the same action keeps it
    const focused = panel.contains(document.activeElement) ? document.activeElement.dataset.action : null;
    panel.replaceChildren(grid);
    window.frameActions(grid);
    if (focused) {
        grid.querySelector(`[data-action="${focused}"]`)?.focus({ preventScroll: true });
    }
}
