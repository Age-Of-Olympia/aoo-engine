/*
 * The card of the entity looked at, built from api/board/observe.php's
 * data in the markup the HUD styles (Ui::get_card as js/hud.js reshapes
 * it): portrait under its wound veil, name with its effects, type and
 * faction crests, equipment, state badges, what it says. No HTML is parsed:
 * a player's text arrives as a tree (Str::richTextTree).
 */

import { element } from './dom.js';
import { showSheet } from './sheet.js';
import { drawTree } from './tree.js';

/** A game icon (rpg-awesome), with its own classes. */
export const glyph = (name, ...classes) => element('span', ['ra', name, ...classes].join(' '));

/** A link with its content. */
function link(href, ...content) {
    const anchor = element('a');
    anchor.href = href;
    anchor.append(...content);
    return anchor;
}

/** An action's icon: its glyph, and for a spell or a technique the plate of the action bar (ActionIconView). */
export function actionIcon(icon, incoming = false) {
    if (incoming) {
        return glyph(icon.glyph, 'player-exchange-incoming-icon');
    }
    const plain = glyph(icon.glyph);
    if (icon.color) {
        plain.style.color = icon.color;
    }
    if (!icon.plate) {
        return plain;
    }
    const { tree, tone, level, label } = icon.plate;
    const badge = element('span', `action-bar-icon action-bar-icon--tree-${tree}${tone ? ` action-bar-icon--type-${tone}` : ''}`);
    badge.setAttribute('role', 'img');
    badge.setAttribute('aria-label', label);
    plain.classList.add('action-bar-icon__glyph');
    const plate = element('span', 'action-bar-icon__plate');
    plate.append(plain);
    badge.append(plate);
    if (level > 0) {
        const levelMark = element('span', 'action-bar-icon__level', String(level));
        levelMark.setAttribute('aria-hidden', 'true');
        badge.append(levelMark);
    }
    return badge;
}

/** A multi-cell decor shows whole: its composed picture, or its pieces laid out (App\ReadModel\SceneryPortrait). */
function figurePortrait(figure) {
    const box = element('span', 'card-portrait card-portrait--figure');
    box.style.cssText = `position:relative;display:block;width:100%;height:auto;aspect-ratio:${figure.w} / ${figure.h};`;
    const picture = (src, style) => {
        const img = element('img');
        img.src = src;
        img.alt = '';
        img.loading = 'lazy';
        img.style.cssText = style;
        return img;
    };
    if (figure.image) {
        box.append(picture(`/${figure.image}`, 'width:100%;height:100%;'));
    } else {
        for (const piece of figure.pieces) {
            box.append(picture(piece.url, `position:absolute;left:${piece.col * 100 / figure.w}%;top:${piece.row * 100 / figure.h}%;width:${100 / figure.w}%;height:${100 / figure.h}%;`));
        }
    }
    return box;
}

/** The portrait, veiled from the bottom by the health lost, in the race's wound colour. */
function cardImage(card) {
    const image = element('div', 'card-image');
    const box = element('span', 'card-portrait-box');
    box.style.cssText = 'position:relative;display:block;';
    if (card.figure) {
        box.append(figurePortrait(card.figure));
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

/** What a glance at a monster tells (App\ReadModel\MonsterSigns), before its name, whose end is cut on a narrow screen. */
function monsterSigns(signs) {
    if (!signs.length) {
        return [];
    }
    const box = element('span', 'monster-signs');
    for (const { icon, glyph: text, color, label } of signs) {
        const sign = element('span', icon, text);
        sign.title = label;
        sign.setAttribute('role', 'img');
        sign.setAttribute('aria-label', label);
        if (color) {
            sign.style.cssText = `color:${color};font-weight:bold`;
        }
        box.append(sign);
    }
    return [box, ' '];
}

/** The name, linked to the sheet, with the effects and, for an altar, its god. */
function cardName(card) {
    const sheet = `infos.php?targetId=${card.id}`;
    const name = element('div', 'card-name');
    const effects = element('div', 'effects');
    for (const effect of card.effects) {
        const icon = link(sheet, glyph(effect.icon));
        icon.title = effect.title;
        effects.append(' ', icon);
    }
    name.append(...monsterSigns(card.signs), link(sheet, card.name), effects);
    if (card.god) {
        name.append(' ', link(`infos.php?targetId=${card.god.id}`, `(${card.god.name})`));
    }
    return name;
}

/**
 * An item's sheet (Item::sheet), as js/hud.js shows it: its picture, name,
 * description and characteristics, and `meta` under them (a worn item's
 * hand and durability).
 */
export function itemSheet(sheet, meta = '') {
    const picture = element('img', 'hud-item-sheet-img');
    picture.alt = '';
    picture.src = sheet.img;
    const caracs = element('p', 'hud-item-sheet-caracs');
    sheet.caracs.forEach((carac, i) => {
        // A magic item says so in green, as Item::get_item_carac
        const value = element('span', carac.tone === 'magic' ? '' : `tx-${carac.tone}`);
        if (carac.tone === 'magic') {
            value.style.color = 'green';
        }
        value.append(carac.struck ? element('del', '', carac.text) : carac.text);
        caracs.append(...(i ? [', ', value] : [value]));
    });
    const text = element('p', 'hud-item-sheet-text');
    text.append(drawTree(sheet.text));
    const main = element('div', 'hud-item-sheet-main');
    main.append(element('h1', '', sheet.name), text, caracs, element('p', 'hud-item-sheet-meta', meta));
    const box = element('div', 'hud-item-sheet');
    box.append(picture, main);
    return box;
}

/** What it wears (EquipmentSlotsView): picture, wear gauge, the viewer's mark on its exemplars; a click opens its sheet. */
function equipment(slots) {
    const strip = element('div', 'equip-strip');
    const row = element('div', 'equip-slots');
    for (const slot of slots) {
        const cell = element('span', `equip-slot${slot.wear?.level === 'broken' ? ' equip-slot--broken' : ''}`);
        const img = element('img', 'infos-item');
        img.dataset.id = slot.itemId;
        img.title = slot.title;
        img.alt = slot.alt;
        img.src = slot.image;
        img.addEventListener('click', () => showSheet(itemSheet(slot.sheet, slot.title)));
        cell.append(img);
        if (slot.wear) {
            const gauge = element('span', `equip-wear equip-wear--${slot.wear.level}`);
            const fill = element('span', 'equip-wear-fill');
            fill.style.width = `${slot.wear.pct}%`;
            gauge.append(fill);
            cell.append(gauge);
        }
        if (slot.kept) {
            const kept = glyph('ra-ankh', 'equip-kept');
            kept.setAttribute('aria-hidden', 'true');
            cell.append(kept);
        }
        row.append(cell);
    }
    strip.append(element('div', 'equip-strip-title', 'Équipement'), row);
    return strip;
}

/** The state badges under the type: a building's or a lockable's (door, build state, PV), a family's (harvest). */
function badges(card) {
    const found = [];
    if (card.status) {
        const { door, closure, state } = card.status;
        const badge = element('div', `building-status${door === 'closed' ? ' building-status--closed' : ''}`);
        if (door) {
            badge.append(element('span', `building-status-door building-status-door--${door}`, door === 'open' ? 'Ouvert' : `Fermé${closure ? ` (${closure})` : ''}`));
        }
        badge.append(element('span', 'building-status-state', state));
        found.push(badge);
    }
    if (card.familyStatus) {
        const { label, spent, harvestTypeUrl } = card.familyStatus;
        const badge = element('div', `building-status${spent ? ' building-status--closed' : ''}`);
        const text = element('span', 'building-status-state', label);
        if (harvestTypeUrl) {
            const hint = element('small', '', `(type « ${card.race} » sans rendement — `);
            hint.append(link(harvestTypeUrl, 'régler'), ')');
            text.append(' ', hint);
        }
        badge.append(text);
        found.push(badge);
    }
    return found;
}

/**
 * A plant is picked from its own cell: the button there, a hint
 * elsewhere. It follows the selection rather than sitting in the card, as
 * on the game's page. Null for anything else.
 */
export function pickHint(card, pick) {
    const where = card.familyStatus?.pick;
    if (where === 'here') {
        const button = element('button', 'action action--direct ground-take');
        button.append(glyph('ra-hand'), ' ', element('span', 'action-name', 'Cueillir'));
        button.addEventListener('click', () => pick({ plants: 1 }));
        return button;
    }
    return where === 'elsewhere' ? element('sup', '', 'Allez sur la case pour cueillir.') : null;
}

/** What it says: its rich text, or why the viewer cannot read it. */
function cardText(text) {
    const box = element('div', 'card-text hud-plaque');
    box.append(text.rich ? drawTree(text.rich) : element('em', '', text.notice));
    return box;
}

/**
 * The card: portrait on the left; name, type and crests, equipment,
 * badges and text on the right; on phones a button opens the cell's
 * contents (`openTile`).
 */
export function entityCard(card, { openTile }) {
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
    if (card.factions.length) {
        const crests = element('div', 'card-faction');
        card.factions.forEach((crest) => crests.append(link(`faction.php?faction=${encodeURIComponent(crest.code)}`, glyph(crest.icon))));
        type.append(' · ', crests);
    }
    const head = element('div', 'hud-sel-head');
    head.append(cardName(card), type);
    if (card.equipment.length) {
        head.append(equipment(card.equipment));
    }
    const main = element('div', 'hud-sel-main');
    main.append(head, ...badges(card));
    if (card.text) {
        main.append(cardText(card.text));
    }
    const tileButton = element('button', 'hud-sel-tile-btn');
    tileButton.type = 'button';
    tileButton.title = 'Ce qu\'il y a sur la case';
    tileButton.append(glyph('ra-aware'), ' Voir le sol');
    tileButton.addEventListener('click', openTile);
    main.append(tileButton);

    shell.append(left, main);
    return shell;
}
