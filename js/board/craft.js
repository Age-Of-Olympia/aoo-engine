/*
 * Crafting in the HUD's panel, drawn from api/board/craft.php with the
 * game's panel markup (load_inventory.php?craft, CraftView): first the
 * items one carries that a recipe uses, as inventory lines; then, for one
 * of them, its own recipe and the recipes it goes into, each ingredient
 * coloured by what one carries, with « Créer » when all is there. A click
 * on an item's picture shows its sheet.
 */

import { getJson } from './api.js';
import { itemSheet } from './card.js';
import { element, make as node } from './dom.js';
import { caracs, keptLine } from './inventory.js';
import { mountItemFilter } from './item-filter.js';
import { showSheet } from './sheet.js';


// The text a picture's tooltip shows: name, characteristics, description (Item::sheetAttributes)
const plain = (tree) => tree.map((piece) => (typeof piece === 'string' ? piece : plain(piece.children ?? []))).join('');
const hover = (sheet) => [sheet.name, sheet.caracs.map((carac) => carac.text).join(', '), plain(sheet.text)].join('\n').trim();

/* An item's picture, in a link to its page as on the game's page; a click
 * shows its sheet in place of leaving the board */
function picture(item, src, linked = true) {
    const image = node('img', { src, className: 'item-sheet-link', title: hover(item.sheet) });
    const holder = linked ? node('a', { href: `item.php?itemId=${item.id}` }, image) : image;
    image.addEventListener('click', (event) => {
        event.preventDefault();
        event.stopPropagation();
        showSheet(itemSheet(item.sheet));
    });
    return holder;
}

const notes = ({ batch, workshop }) => [
    ...(batch !== null ? [node('small', {}, `Lot de ${batch}`), element('br')] : []),
    ...(workshop !== null ? [node('small', {}, `À fabriquer près de : ${workshop}`), element('br')] : []),
];

/* The table the game's panel lays out (Ui::print_inventory): the intro, the filter, then the list */
function ingredientsFrame(intro) {
    const table = node('table', { className: 'marbre', border: '1', align: 'center' });
    const [top, middle, bottom] = [table.insertRow(), table.insertRow(), table.insertRow()];
    const text = node('div', { className: 'inventory-preview' }, ...intro);
    text.style.display = 'block';
    top.append(node('td', {}, node('div', { className: 'inventory-container' }, text)));
    const filterBar = element('div', 'item-filter-bar');
    middle.append(node('td', { align: 'right' }, filterBar));
    const rows = element('tbody');
    bottom.append(node('td', {}, node('div', { className: 'item-list' }, node('table', { border: '1' }, rows))));
    return { table, rows, filterBar };
}

function ingredientLine(row) {
    const tr = node('tr', { className: 'item-case', id: row.instanceId !== null ? `i${row.instanceId}` : String(row.id) });
    Object.assign(tr.dataset, { name: row.name, filterText: row.filterText, itemType: row.type });
    const state = row.state ? [element('br'), node('font', { color: row.state.tone }, row.state.broken ? element('b', '', row.state.text) : row.state.text)] : [];
    tr.append(
        node('td', { width: '50' }, node('div', {}, node('img', { src: row.mini, height: 50, loading: 'lazy' }))),
        node('td', { align: 'left', className: 'item-name' }, row.customName !== null ? `« ${row.customName} » (${row.name})` : row.name, element('br'),
            ...caracs(row), ...state, ...keptLine(row)),
        node('td', { width: '50' }, `x${row.n}`),
    );
    return tr;
}

// The items one carries that a recipe uses; a click opens what one makes with it
async function showIngredients(content, panel) {
    const data = await getJson('api/board/craft.php');
    const intro = ['Voici les objets dans votre inventaire susceptibles d\'être utilisés dans l\'Artisanat.', element('br'),
        'Cliquez sur l\'un d\'eux pour voir les recettes associées.', element('br'), data.notice];
    const { table, rows, filterBar } = ingredientsFrame(intro);
    const lines = data.rows.map((row) => {
        const tr = ingredientLine(row);
        tr.addEventListener('click', () => panel.open(`load_inventory.php?craft&itemId=${row.id}`, 'Artisanat'));
        return tr;
    });
    rows.append(...lines);
    content.replaceChildren(table);
    mountItemFilter('inventory-filter', filterBar, lines);
}

// The item's own recipe: its ingredients, what its materials cost, what it sells and buys for
function ownRecipe(own) {
    const box = node('div', { id: 'item-recipe' }, ' ');
    for (const ingredient of own.ingredients) {
        box.append(' ', picture(ingredient, ingredient.mini, false), ` x${ingredient.count} `);
    }
    box.append(element('br'), ...notes(own.notes), `Coût des matériaux ~${own.cost}Po`, element('br'),
        `Revendu ~${own.resale}Po`, element('br'), `Acheté ~${own.price}Po `);
    return box;
}

function recipeRow(recipe, make) {
    const tr = node('tr', { className: 'recipe-row' });
    tr.dataset.filterText = recipe.filterText;
    tr.dataset.itemType = recipe.result.type;
    tr.append(
        node('td', { width: '50' }, ' ', picture(recipe.result, recipe.result.mini), ' '),
        node('td', {}, ` ${recipe.result.name}`, element('br'), ' ', ...notes(recipe.notes), ' '),
        node('td', { align: 'left' }, ...recipe.ingredients.flatMap((ingredient) => [
            ' ', picture(ingredient, ingredient.mini), ' ', node('font', { color: ingredient.tone }, `x${ingredient.count}`), ' ',
        ])),
    );
    if (recipe.state === 'ready') {
        const button = node('input', { type: 'button', value: 'Créer' });
        button.style.cssText = 'width: 100%; height: 50px;';
        button.addEventListener('click', () => {
            button.disabled = true;
            make(recipe);
        });
        tr.append(node('td', { vAlign: 'top' }, ' ', button, ' '));
    } else {
        tr.append(node('td', recipe.state === 'workshop' ? { vAlign: 'top' } : {}, ...(recipe.state === 'workshop' ? [node('small', {}, recipe.workshop)] : [])));
    }
    return tr;
}

// What an item makes: its picture, its own recipe, then the recipes it goes into, filtered by name and type
async function showRecipes(content, itemId, panel) {
    const data = await getJson(`api/board/craft.php?item=${encodeURIComponent(itemId)}`);
    const wrapper = node('div', { id: 'craft-wrapper' });
    const source = node('a', { href: `item.php?itemId=${data.item.id}`, className: 'source-link' }, ' ', picture(data.item, data.item.img, false), ' ');
    wrapper.append(node('h1', {}, `Artisanat: ${data.item.name}`), element('br'), ' ', source, ' ');
    if (data.own) {
        wrapper.append(ownRecipe(data.own));
    }
    wrapper.append(node('p', {}, 'Voici la liste des objets que vous pouvez créer avec cet objet.', element('br'), data.notice));
    const filterBar = node('div', { className: 'item-filter-bar' });
    const table = node('table', { border: '1', className: 'marbre' });
    const head = node('tr', {}, node('th'), node('th', {}, 'Objet'), node('th', {}, 'Ingrédients'), node('th'));
    const make = (recipe) => panel.make(recipe.id);
    const rows = data.recipes.map((recipe) => recipeRow(recipe, make));
    const empty = rows.length ? [] : [node('tr', {}, node('td', { colSpan: 4, align: 'center' }, 'Vous ne connaissez aucun artisanat en lien avec cet objet.'))];
    table.append(node('tbody', {}, head, ...rows, ...empty));
    wrapper.append(filterBar, table);
    content.replaceChildren(wrapper);
    mountItemFilter('craft-recipe-filter', filterBar, rows);
}

/**
 * Draws the crafting screen `url` asks for in `content`: the ingredients
 * one carries (load_inventory.php?craft) or one item's recipes (&itemId=).
 * `panel`: open, and make (the `fabriquer` action on a recipe).
 */
export function showCraft(content, url, panel) {
    const itemId = new URLSearchParams(url.split('?')[1] ?? '').get('itemId');
    return itemId ? showRecipes(content, itemId, panel) : showIngredients(content, panel);
}
