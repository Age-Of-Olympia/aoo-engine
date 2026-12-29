/*
 * The inventory in the HUD's panel, drawn from api/board/inventory.php as
 * the current board's (InventoryView::gridHtml, css/inventory.css): what is
 * worn, then a block per bag, one square per item; the card shows the one
 * picked and the gestures it allows. The chests, doors and buildings one
 * owns follow, still the game's HTML (load_inventory.php?assets, through
 * legacy-bridge.js).
 */

import { getJson, postDrop } from './api.js';
import { ask, askCount, confirm, tell } from './dialog.js';
import { element, make } from './dom.js';
import { mountItemFilter } from './item-filter.js';
import { injectLegacyFragment } from './legacy-bridge.js';

/* A bag this small shows its free lines, one empty square each */
const SHOWS_FREE_LINES_UP_TO = 12;

const label = (row) => (row.customName !== null ? `« ${row.customName} » (${row.name})` : row.name);

/** An item's characteristics, separated by commas, each in its tone. */
export function caracs(row) {
    return row.caracs.flatMap((carac, index) => {
        const shown = carac.tone === 'magic' ? make('font', { color: 'green' }, carac.text)
            : make('span', { className: `tx-${carac.tone}` }, carac.struck ? element('del', '', carac.text) : carac.text);
        return index ? [', ', shown] : [shown];
    });
}

/** Under the name of an exemplar kept at a counter: which one. */
export const keptLine = (row) => (row.kept ? [make('div', { className: 'item-kept' }, element('span', 'ra ra-ankh'), ` ${row.kept}`)] : []);

/* « Use »: what the card's button says the gesture is; its verb and
 * cost make the confirmation */
function useLabel(row, freeSlot) {
    if (row.equipped) {
        return 'Déséquiper';
    }
    if (row.useKind === 'equip' && row.type === 'equipement' && !freeSlot && !row.offLimit && !['munition', 'doigt'].includes(row.emplacement)) {
        return 'Équiper (Max.)';
    }
    if (row.useKind === 'equip') {
        return `${row.type === 'equipement' ? 'Équiper' : 'Utiliser'} (1 Ae)`;
    }
    if (row.build) {
        return 'Construire (1 A)';
    }
    return 'Utiliser (1 Ac)';
}

function confirmation(row, freeSlot) {
    const text = useLabel(row, freeSlot);
    const verb = text.split(' ')[0];
    const cost = text.slice(verb.length).trim();
    const slot = verb === 'Équiper' && row.emplacement ? ` en ${row.emplacement === 'deuxmains' ? 'main1 et main2' : row.emplacement}` : '';
    return `${verb} ${label(row)}${slot}${cost ? ` ${cost}` : ''} ?`;
}

/** The inventory's gestures, on the item `row`. */
class InventoryGestures {
    constructor(data, panel) {
        this.data = data;
        this.panel = panel;
    }

    async use(row) {
        if (row.build && !row.equipped) {
            return this.build(row);
        }
        if (!['equip', 'consume'].includes(row.useKind) && !row.equipped) {
            return;
        }
        if (!(await confirm(confirmation(row, this.data.freeSlot)))) {
            return;
        }
        const consume = row.useKind === 'consume' && !row.equipped;
        const body = { action: consume ? 'consommer' : 'equiper', itemId: row.id, instanceId: row.instanceId ?? '', rowEquipped: row.equipped ? '1' : '0' };
        // « Refaire » consumes another one; equipping twice means nothing
        const run = async () => {
            await this.panel.act(body, consume ? run : null);
            this.panel.reload();
        };
        await run();
    }

    /* A constructible is built from the item: its cell is picked on the
     * board (build-picker.js), after asking a faction member whose a
     * chest will be */
    async build(row) {
        let buildFor = 'self';
        if (row.lockable && this.data.hasFaction) {
            buildFor = await ask({ text: 'À qui sera ce coffre ?', choices: [{ value: 'self', label: 'À moi' }, { value: 'faction', label: 'À ma faction' }] });
            if (buildFor === null) {
                return;
            }
        }
        // Picking a cell needs the board: the panel closes
        this.panel.close();
        this.panel.build({
            action: row.build.action, itemId: row.id, name: label(row),
            footprint: row.build.footprint, ghostImg: row.build.ghost, buildFor,
        });
    }

    async drop(row) {
        const n = await askCount('Combien?', row.n);
        if (n === null) {
            return;
        }
        const { refusal } = await postDrop({ itemId: row.id, instanceId: row.instanceId, n });
        if (refusal) {
            tell(refusal);
        }
        // The purse on the ground changed the board too
        this.panel.acted();
        this.panel.reload();
    }

    craft(row) {
        this.panel.open(`load_inventory.php?craft&itemId=${row.id}`, 'Artisanat');
    }
}

const slotIcon = ({ name, label: title }) => {
    const icon = make('span', { className: 'slot-icon', title });
    icon.setAttribute('role', 'img');
    icon.setAttribute('aria-label', title);
    icon.style.backgroundImage = `url(img/ui/inventory/${encodeURIComponent(name)}.jpeg)`;
    return icon;
};

const wornOn = (row, slots) => slots.find((slot) => slot.name === (row.slots.length > 1 ? 'deuxmains' : row.slots[0]))?.label ?? '';

/* An item's square: its picture, how many, its wear, its name, and for what is worn, where */
function square(row, slots) {
    const cell = make('button', { type: 'button', className: 'item-case item-cell' });
    cell.id = row.instanceId !== null ? `i${row.instanceId}` : String(row.id);
    // The tutorial points at an item by its name
    Object.assign(cell.dataset, { name: row.name, filterText: row.filterText, itemType: row.type });
    cell.setAttribute('aria-pressed', 'false');
    if (row.wear !== null) {
        const wear = element('span', 'item-cell-wear');
        wear.style.setProperty('--left', `${row.wear}%`);
        cell.append(wear);
    }
    if (row.slots.length) {
        cell.append(make('span', { className: 'item-cell-slot' },
            ...row.slots.map((name) => slotIcon(slots.find((slot) => slot.name === name) ?? { name, label: name })), element('b', '', wornOn(row, slots))));
    }
    const picture = make('span', { className: 'item-cell-img' }, make('img', { src: row.mini, alt: '', loading: 'lazy' }));
    if (row.n > 1) {
        picture.append(element('span', 'item-cell-n', row.n < 10000 ? String(row.n) : `${Math.floor(row.n / 1000)}k`));
    }
    cell.append(picture, element('span', 'item-cell-name', label(row).replaceAll('_', ' ')));
    return cell;
}

/* What is worn, or a bag: its title, its gauge, its squares, then its free lines or the free slots */
function block(section, cells, slots) {
    const title = make('h2', {}, ...(section.icon ? [make('img', { src: section.icon, alt: '' })] : []), section.title,
        ...(section.purpose ? [' ', element('small', '', section.purpose)] : []));
    if (section.lines !== null) {
        title.append(make('b', {
            className: section.used >= section.lines ? 'is-full' : '',
            title: section.worn ? 'Objets équipés. Les bagues, les munitions, les trophées et certains sacs ne comptent pas.' : 'Lignes occupées',
        }, `${section.used}/${section.lines}`));
    }
    const squares = make('div', { className: 'inventory-cells' }, ...cells);
    const box = make('section', { className: 'inventory-bag' }, title, squares);
    if (section.worn) {
        const taken = section.rows.flatMap((row) => row.slots);
        const free = slots.filter((slot) => slot.name !== 'deuxmains' && !taken.includes(slot.name));
        if (free.length) {
            box.append(make('div', { className: 'inventory-slots' }, element('span', '', 'Libres :'), ' ', ...free.map(slotIcon)));
        }
    } else if (section.lines !== null && section.lines <= SHOWS_FREE_LINES_UP_TO) {
        squares.append(...Array.from({ length: Math.max(0, section.lines - section.used) }, () => element('div', 'inventory-free')));
    }
    return box;
}

/* The picked item on the card, with only the buttons that would do something */
function showOnCard(card, row, data, gestures) {
    const button = (action, text, usable = true, title = '') => {
        const made = make('button', { className: 'action', disabled: !usable, title }, text);
        made.dataset.action = action;
        made.addEventListener('click', () => gestures[action](row));
        return made;
    };
    const hasUse = row.equipped || row.useKind !== '' || row.build !== null;
    card.replaceChildren(
        make('div', { className: 'preview-img' }, make('img', { src: row.sprite, alt: '' })),
        element('h3', 'inventory-card-name', label(row).replaceAll('_', ' ')),
        element('div', 'preview-n', row.equipped ? `Porté : ${wornOn(row, data.slots)}` : `x${row.n}`),
        make('div', { className: 'inventory-card-stats' }, ...caracs(row)),
        make('div', { className: 'preview-text' }, row.text, element('div', 'preview-state', row.stateTitle), ...keptLine(row)),
        make('div', { className: 'preview-action' },
            ...(hasUse ? [button('use', useLabel(row, data.freeSlot), row.use.usable, row.use.usable ? '' : row.use.title)] : []),
            // What is worn comes off first; crafting only takes from a pile
            ...(row.equipped ? [] : [button('drop', 'Jeter')]),
            ...(row.equipped || !row.craft ? [] : [button('craft', 'Artisanat')])),
    );
}

function pools(data) {
    return data.pools.map((pool) => {
        const span = element('span', `inventory-${pool.key}`, `${pool.label} : ${pool.left}/${pool.max}`);
        span.style.cssText = 'line-height: 28px; margin-right: 12px;';
        span.setAttribute('flow', 'right');
        span.setAttribute('tooltip', pool.tip);
        return span;
    });
}

/* After an action the panel is drawn again: it stays on the same item, even once it has changed bag */
let last = null;

/**
 * Draws the inventory in `content`. `panel` is what the panel and the
 * board offer: open, close, reload, acted (the board again), act (an action
 * on oneself, its result in the sheet) and build (a cell picked first).
 */
export async function showInventory(content, panel) {
    const data = await getJson('api/board/inventory.php');
    const gestures = new InventoryGestures(data, panel);
    const card = element('aside', 'inventory-card');
    card.setAttribute('aria-live', 'polite');
    const cells = new Map();
    const narrow = matchMedia('(max-width: 700px)').matches;
    const pick = (cell) => {
        // On a phone the card lies over the bags: a second tap puts it away
        const closes = narrow && cell.getAttribute('aria-pressed') === 'true';
        const row = cells.get(cell);
        cells.forEach((other, one) => one.setAttribute('aria-pressed', String(one === cell && !closes)));
        last = closes ? null : { cell: cell.id, item: row.id };
        if (closes) {
            card.replaceChildren();
            return;
        }
        showOnCard(card, row, data, gestures);
    };
    const bags = make('div', { className: 'inventory-bags' }, ...data.sections.map((section) => block(section, section.rows.map((row) => {
        const cell = square(row, data.slots);
        cells.set(cell, row);
        cell.addEventListener('click', () => pick(cell));
        return cell;
    }), data.slots)));
    const filterBar = element('div', 'item-filter-bar');
    content.replaceChildren(make('div', { className: 'inventory-grid' },
        make('div', { className: 'inventory-bar' }, ...pools(data), filterBar),
        make('div', { className: 'inventory-columns' }, bags, card)));
    const all = [...cells.keys()];
    mountItemFilter('inventory-filter', filterBar, all);
    const again = all.find((cell) => cell.id === last?.cell) ?? all.find((cell) => cells.get(cell).id === last?.item) ?? (narrow ? null : all[0]);
    if (again) {
        pick(again);
    }
    if (data.hasAssets) {
        const assets = element('div');
        content.append(assets);
        const fragment = await fetch('load_inventory.php?assets');
        const html = fragment.ok ? await fragment.text() : '';
        // The panel may have gone to another screen meanwhile
        if (!content.isConnected) {
            return;
        }
        injectLegacyFragment(assets, html);
        // In the panel itself, as on the game's page
        assets.replaceWith(...assets.childNodes);
    }
}
