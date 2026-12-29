/*
 * The item filter over a list (js/item-filter.js's list mode, same markup
 * and classes): a search field hiding the rows that do not match every
 * word, a « Tous / type… » chip per item type when there are two or more,
 * and suggestions while typing. What was typed and the chosen type survive
 * the list being drawn again.
 */

import { element } from './dom.js';

const remembered = new Map(); // field id -> { query, type }
const MAX_SUGGESTIONS = 8;
// As admin/items.php::item_type_badge
const TYPE_LABELS = {
    equipement: 'Équipement', consommable: 'Consommable', matiere: 'Matière', constructible: 'Constructible',
    graine: 'Graine', quete: 'Objet de quête', structure: 'Structure (ancien)',
};
const TYPE_ORDER = ['equipement', 'consommable', 'matiere'];

// Lowercase, without accents, single spaces
const normalize = (text) => String(text).normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().replace(/\s+/g, ' ').trim();
const wordsOf = (query) => (normalize(query) === '' ? [] : normalize(query).split(' '));
const matches = (text, words) => words.every((word) => normalize(text).includes(word));
const typeLabel = (type) => TYPE_LABELS[type] ?? type.charAt(0).toUpperCase() + type.slice(1);
const rank = (type) => (TYPE_ORDER.includes(type) ? TYPE_ORDER.indexOf(type) : TYPE_ORDER.length);

/** One list's filter: its field, its suggestions, its chips. */
class ItemFilter {
    constructor(id, bar, rows) {
        this.rows = rows;
        this.state = remembered.get(id) ?? { query: '', type: '' };
        remembered.set(id, this.state);
        this.field = Object.assign(element('input', 'item-filter'), { type: 'search', id, placeholder: 'Filtrer…', autocomplete: 'off', value: this.state.query });
        this.suggestions = Object.assign(element('ul', 'item-filter-suggestions'), { hidden: true });
        this.suggestions.setAttribute('role', 'listbox');
        bar.append(this.field, this.suggestions);
        // « No result » after the last row, only while nothing matches: even hidden, a row counts in the table's borders
        const inTable = rows[0]?.nodeName === 'TR';
        this.empty = element(inTable ? 'tr' : 'div', 'item-filter-empty');
        this.empty.append(inTable ? Object.assign(element('td', '', 'Aucun résultat'), { colSpan: 99 }) : 'Aucun résultat');
        this.types = [...new Set(rows.map((row) => row.dataset.itemType).filter(Boolean))].sort((a, b) => rank(a) - rank(b) || a.localeCompare(b));
        if (!this.types.includes(this.state.type)) {
            this.state.type = '';
        }
    }

    kept(row) {
        return !this.state.type || row.dataset.itemType === this.state.type;
    }

    apply() {
        const words = wordsOf(this.state.query);
        let shown = 0;
        for (const row of this.rows) {
            row.hidden = !(this.kept(row) && matches(row.dataset.filterText, words));
            shown += row.hidden ? 0 : 1;
        }
        this.rows.length && !shown ? this.rows.at(-1).after(this.empty) : this.empty.remove();
    }

    // The rows' names the query could complete, while typing
    suggest() {
        const words = wordsOf(this.state.query);
        const labels = [...new Set(this.rows.filter((row) => this.kept(row)).map((row) => row.dataset.filterText.replace(/\s+/g, ' ').trim()))]
            .filter((label) => label && matches(label, words)).slice(0, MAX_SUGGESTIONS);
        this.suggestions.replaceChildren(...(words.length ? labels : []).map((label) => {
            const item = element('li', '', label);
            item.setAttribute('role', 'option');
            return item;
        }));
        this.suggestions.hidden = this.suggestions.children.length === 0;
    }

    choose(label) {
        this.field.value = this.state.query = label;
        this.suggestions.hidden = true;
        this.apply();
    }

    // « Tous » and one chip per type, after `bar`, when there are two types or more
    chips(bar) {
        if (this.types.length < 2) {
            return;
        }
        const chips = element('div', 'item-filter-types');
        chips.setAttribute('data-item-filter-types-for', this.field.id);
        for (const [type, label] of [['', 'Tous'], ...this.types.map((type) => [type, typeLabel(type)])]) {
            const chip = Object.assign(element('button', '', label), { type: 'button' });
            chip.dataset.type = type;
            chip.setAttribute('aria-pressed', String(type === this.state.type));
            chip.addEventListener('click', () => {
                this.state.type = type;
                chips.querySelectorAll('button').forEach((other) => other.setAttribute('aria-pressed', String(other === chip)));
                this.apply();
                this.suggest();
            });
            chips.append(chip);
        }
        bar.after(chips);
    }

    // Up and down go through the suggestions, Enter takes one, Escape closes them
    key(event) {
        const items = [...this.suggestions.children];
        const active = items.findIndex((item) => item.classList.contains('is-active'));
        if ((event.key === 'ArrowDown' || event.key === 'ArrowUp') && !this.suggestions.hidden && items.length) {
            items.forEach((item) => item.classList.remove('is-active'));
            items[(active + (event.key === 'ArrowDown' ? 1 : -1) + items.length) % items.length].classList.add('is-active');
            event.preventDefault();
        } else if (event.key === 'Enter') {
            if (!this.suggestions.hidden && active >= 0) {
                this.choose(items[active].textContent);
            }
            event.preventDefault();
        } else if (event.key === 'Escape' && !this.suggestions.hidden) {
            event.preventDefault();
            this.suggestions.hidden = true;
        }
    }

    listen() {
        this.field.addEventListener('input', () => {
            this.state.query = this.field.value;
            this.apply();
            this.suggest();
        });
        this.field.addEventListener('focusout', () => { this.suggestions.hidden = true; });
        this.field.addEventListener('keydown', (event) => this.key(event));
        // mousedown: before the field loses its focus and closes the list
        this.suggestions.addEventListener('mousedown', (event) => {
            const item = event.target.closest('li');
            if (item) {
                event.preventDefault();
                this.choose(item.textContent);
            }
        });
    }
}

/**
 * Filters `rows` (elements with data-filter-text and data-item-type) from
 * the field `id`, put in `bar` (.item-filter-bar); the type chips go after
 * the bar, the « no result » line after the last row.
 */
export function mountItemFilter(id, bar, rows) {
    const filter = new ItemFilter(id, bar, rows);
    filter.chips(bar);
    filter.listen();
    filter.apply();
}
