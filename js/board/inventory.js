/*
 * The inventory in the HUD's panel, drawn from api/board/inventory.php
 * with the game's panel markup (Ui::print_inventory, as the browser builds
 * it): the preview of the line clicked, the equipment and consumable
 * counters, the filter, then what is worn and the bag, each line with its
 * buttons. The chests, doors and buildings one owns follow, still the
 * game's HTML (load_inventory.php?assets, through legacy-bridge.js).
 */

import { ask, askCount, confirm, tell } from './dialog.js';
import { element } from './dom.js';
import { mountItemFilter } from './item-filter.js';
import { injectLegacyFragment } from './legacy-bridge.js';

const cellOf = (row, ...children) => {
    const td = element('td');
    td.append(...children);
    row.append(td);
    return td;
};
const label = (row) => (row.customName !== null ? `« ${row.customName} » (${row.name})` : row.name);

/**
 * The table the game's panel lays out (Ui::print_inventory): preview,
 * counters and filter, then the list. Crafting's first screen
 * (craft.js) gives `intro`, its text in place of the preview, and no
 * counters.
 */
export function inventoryFrame(data, intro = null) {
    const table = Object.assign(element('table', 'marbre'), { border: '1', align: 'center' });
    const [top, middle, bottom] = [table.insertRow(), table.insertRow(), table.insertRow()];
    const container = element('div', 'inventory-container');
    const preview = element('div', 'inventory-preview');
    let shown = null;
    if (intro) {
        // As the game's script left it: its text in place of the preview, shown as a block
        preview.append(...intro);
        preview.style.display = 'block';
    } else {
        const left = element('div', 'preview-left');
        const image = Object.assign(element('img'), { src: `img/items/${data.preview.name}.webp`, width: 150, height: 150 });
        const imageBox = element('div', 'preview-img');
        imageBox.append(image);
        left.append(element('div', 'preview-n', `x${data.preview.n}`), imageBox);
        const text = element('div', 'preview-text', data.preview.text);
        text.append(element('div', 'preview-state'));
        preview.append(left, text);
        shown = { image, n: left.firstChild, text };
    }
    container.append(preview);
    cellOf(top, container);

    const counters = cellOf(middle);
    counters.align = 'right';
    for (const pool of data.pools ?? []) {
        const span = element('span', `inventory-${pool.key}`, `${pool.label} : ${pool.left}/${pool.max}`);
        span.style.cssText = 'float: left; line-height: 28px; margin-right: 12px;';
        span.setAttribute('flow', 'right');
        span.setAttribute('tooltip', pool.tip);
        counters.append(span);
    }
    const filterBar = element('div', 'item-filter-bar');
    counters.append(filterBar);

    const list = element('div', 'item-list');
    const listTable = Object.assign(element('table'), { border: '1' });
    const rows = element('tbody');
    listTable.append(rows);
    list.append(listTable);
    cellOf(bottom, list);
    return { table, rows, filterBar, preview: shown };
}

// What a line says under its name: characteristics, state, keeping, the slots it fills
function describe(cell, row) {
    cell.append(label(row), element('br'));
    row.caracs.forEach((carac, index) => {
        if (index) {
            cell.append(', ');
        }
        const shown = carac.tone === 'magic' ? Object.assign(element('font', '', carac.text), { color: 'green' }) : element('span', `tx-${carac.tone}`);
        if (carac.tone !== 'magic') {
            shown.append(carac.struck ? element('del', '', carac.text) : carac.text);
        }
        cell.append(shown);
    });
    if (row.state) {
        const state = Object.assign(element('font'), { color: row.state.tone });
        state.append(row.state.broken ? element('b', '', row.state.text) : row.state.text);
        cell.append(element('br'), state);
    }
    if (row.kept) {
        const kept = element('div', 'item-kept');
        kept.append(element('span', 'ra ra-ankh'), ` ${row.kept}`);
        cell.append(kept);
    }
    if (row.slots.length) {
        const slots = element('div', 'emplacement');
        slots.append(...row.slots.map((slot) => Object.assign(element('img'), { src: `img/ui/inventory/${slot}.jpeg` })));
        cell.append(slots);
    }
}

function rowButton(action, title, icon, extra = '') {
    const button = Object.assign(element('button', `row-action${extra}`), { title });
    button.dataset.action = action;
    button.append(element('span', `ra ${icon}`));
    return button;
}

/** An inventory line; `withActions`: its buttons (use, drop, craft), the inventory's own. */
export function inventoryLine(row, withActions = true) {
    const tr = element('tr', 'item-case');
    tr.id = row.instanceId !== null ? `i${row.instanceId}` : String(row.id);
    tr.dataset.filterText = row.filterText;
    tr.dataset.itemType = row.type;
    const mini = element('div');
    mini.append(Object.assign(element('img'), { src: row.mini, height: 50, loading: 'lazy' }));
    cellOf(tr, mini).width = '50';
    const name = cellOf(tr);
    Object.assign(name, { align: 'left', className: 'item-name' });
    describe(name, row);
    cellOf(tr, `x${row.n}`).width = '50';
    if (!withActions) {
        return tr;
    }
    const actions = cellOf(tr);
    actions.className = 'item-actions';
    const use = rowButton('use', row.use.title, row.use.icon, row.equipped ? ' row-action--worn' : '');
    use.disabled = !row.use.usable;
    // A space sets « use » apart from dropping and crafting, as on the game's page
    actions.append(use, ' ');
    if (row.drop) {
        actions.append(rowButton('drop', 'Jeter', 'ra-underhand'));
    }
    if (row.craft) {
        actions.append(rowButton('craft', 'Artisanat', 'ra-forging'));
    }
    return tr;
}

function sectionTitle(title) {
    const tr = element('tr', 'inventory-section');
    const td = cellOf(tr, title);
    td.colSpan = 9;
    td.style.cssText = 'text-align:center; font-weight:bold; padding: 6px 4px;';
    return tr;
}

/* « Use »: what the line's button says the gesture is, as the game's
 * preview button did — its verb and cost make the confirmation */
function useLabel(row, freeSlot) {
    if (row.equipped) {
        return 'Déséquiper';
    }
    if (row.useKind === 'equip' && row.type === 'equipement' && !freeSlot && !['munition', 'doigt'].includes(row.emplacement)) {
        return 'Équiper (Max.)';
    }
    if (row.useKind === 'equip') {
        return `${row.type === 'equipement' ? 'Équiper' : 'Utiliser'} (1 Ae)`;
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

/** The inventory's gestures, on the line `row`. */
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
        const response = await fetch('api/board/drop.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ itemId: row.id, instanceId: row.instanceId, n }),
        });
        const { refusal } = await response.json();
        if (refusal) {
            tell(refusal);
        }
        // The purse on the ground changed the board too
        this.panel.refresh();
        this.panel.reload();
    }

    craft(row) {
        this.panel.open(`load_inventory.php?craft&itemId=${row.id}`, 'Artisanat');
    }
}

// A click shows the line in the preview; its buttons do their gesture
function clicked(event, row, preview, gestures) {
    preview.n.textContent = `x${row.n}`;
    preview.image.src = row.sprite;
    preview.text.replaceChildren(row.text, element('div', 'preview-state', row.stateTitle));
    if (row.kept) {
        const kept = element('div', 'item-kept');
        kept.append(element('span', 'ra ra-ankh'), ` ${row.kept}`);
        preview.text.append(kept);
    }
    const button = event.target.closest('.row-action');
    if (button && !button.disabled) {
        gestures[button.dataset.action](row);
    }
}

/**
 * Draws the inventory in `content`. `panel` is what the panel and the
 * board offer: open, close, reload, refresh (the board), act (an action
 * on oneself, its result in the sheet) and build (a cell picked first).
 */
export async function showInventory(content, panel) {
    const response = await fetch('api/board/inventory.php');
    if (!response.ok) {
        throw new Error(String(response.status));
    }
    const data = await response.json();
    const { table, rows, filterBar, preview } = inventoryFrame(data);
    const gestures = new InventoryGestures(data, panel);
    const lines = [];
    for (const section of data.sections.filter((part) => part.rows.length)) {
        rows.append(sectionTitle(section.title));
        for (const row of section.rows) {
            const tr = inventoryLine(row);
            tr.addEventListener('click', (event) => clicked(event, row, preview, gestures));
            rows.append(tr);
            lines.push(tr);
        }
    }
    content.replaceChildren(table);
    mountItemFilter('inventory-filter', filterBar, lines);
    if (data.hasAssets) {
        const assets = element('div');
        content.append(assets);
        const fragment = await fetch('load_inventory.php?assets');
        injectLegacyFragment(assets, await fragment.text(), 'load_inventory.php?assets');
        // In the panel itself, as on the game's page
        assets.replaceWith(...assets.childNodes);
    }
}
