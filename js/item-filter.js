/*
 * Shared item filter: a search field that hides non-matching rows (list mode)
 * or narrows a <select> (select mode), with a themed suggestions dropdown.
 *
 *   List mode:   <input type="search" class="item-filter" id="x" data-item-filter="tr.item">
 *   Select mode: <input type="search" class="item-filter" id="x" data-item-filter-select="#my-select">
 *
 * Item type chips: when the rows carry data-item-type="equipement" (list mode) or the
 * <option>s carry data-type="equipement" (select mode) and at least two distinct types
 * exist, a "Tous / type..." chip bar is inserted after the input's .item-filter-bar.
 * The active chip narrows the rows/options, together with the text query.
 *
 * The script can run several times (HUD fragments re-execute their scripts):
 * the global object is reused and the document handlers are replaced, not stacked.
 */
(function () {
    'use strict';

    var AooItemFilter = window.AooItemFilter = window.AooItemFilter || { values: {} };
    AooItemFilter.values = AooItemFilter.values || {};
    /* input id -> active item type ('' = all); survives panel reloads like values */
    AooItemFilter.types = AooItemFilter.types || {};
    /* select element -> its original <option> nodes (first one is the placeholder) */
    AooItemFilter.originalOptions = AooItemFilter.originalOptions || new WeakMap();

    var INPUT_SELECTOR = 'input.item-filter[data-item-filter], input.item-filter[data-item-filter-select]';
    var EMPTY_CLASS = 'item-filter-empty';
    var HIDDEN_MARK = 'data-item-filter-hidden';
    var EMPTY_MESSAGE = 'Aucun résultat';
    var TYPES_BAR_CLASS = 'item-filter-types';
    var TYPES_FOR_ATTR = 'data-item-filter-types-for';
    /* Mirrors admin/items.php::item_type_badge */
    var TYPE_LABELS = {
        equipement: 'Équipement',
        instrument: 'Instrument',
        consommable: 'Consommable',
        matiere: 'Matière',
        constructible: 'Constructible',
        graine: 'Graine',
        quete: 'Objet de quête',
        structure: 'Structure (ancien)'
    };
    var TYPE_ORDER = ['equipement', 'instrument', 'consommable', 'matiere'];
    var anonymousCounter = 0;

    /* Lowercase, strip accents, collapse spaces. */
    function normalize(text) {
        return String(text)
            .normalize('NFD')
            .replace(/[̀-ͯ]/g, '')
            .toLowerCase()
            .replace(/\s+/g, ' ')
            .trim();
    }

    /* Every word of the query must appear in the text. */
    function matchesWords(normalizedText, words) {
        for (var i = 0; i < words.length; i++) {
            if (normalizedText.indexOf(words[i]) === -1) {
                return false;
            }
        }
        return true;
    }

    function queryWords(input) {
        var query = normalize(input.value);
        return query === '' ? [] : query.split(' ');
    }

    function isFilterInput(element) {
        return !!element && element.nodeType === 1 && element.matches && element.matches(INPUT_SELECTOR);
    }

    /* Stable id used to remember the value and tag the empty message. */
    function filterId(input) {
        if (!input.id) {
            anonymousCounter += 1;
            input.id = 'item-filter-' + anonymousCounter;
        }
        return input.id;
    }

    function rowText(row) {
        var text = row.getAttribute('data-filter-text');
        return text !== null ? text : row.textContent;
    }

    function typeLabel(type) {
        return TYPE_LABELS[type] || (type.charAt(0).toUpperCase() + type.slice(1));
    }

    function rowType(row) {
        return row.getAttribute('data-item-type') || '';
    }

    function optionType(option) {
        return option.getAttribute('data-type') || '';
    }

    function activeType(input) {
        return AooItemFilter.types[filterId(input)] || '';
    }

    function matchesType(type, wanted) {
        return wanted === '' || type === wanted;
    }

    function filterableRows(selector) {
        var rows;
        try {
            rows = document.querySelectorAll(selector);
        } catch (error) {
            return [];
        }
        return Array.prototype.filter.call(rows, function (row) {
            return !row.classList.contains(EMPTY_CLASS);
        });
    }

    /* ---------- Suggestions dropdown ---------- */

    var MAX_SUGGESTIONS = 8;
    var SUGGESTIONS_CLASS = 'item-filter-suggestions';

    /* Unique labels the input can complete: row texts, or the select's option labels. */
    function suggestionLabels(input) {
        var labels;
        var wanted = activeType(input);
        if (input.hasAttribute('data-item-filter-select')) {
            var select = resolveSelect(input);
            labels = select ? originalOptionsOf(select, input, true).slice(1).filter(function (option) {
                return matchesType(optionType(option), wanted);
            }).map(optionLabel) : [];
        } else {
            labels = filterableRows(input.getAttribute('data-item-filter')).filter(function (row) {
                return matchesType(rowType(row), wanted);
            }).map(rowText);
        }
        var seen = {};
        return labels.map(function (label) {
            return label.replace(/\s+/g, ' ').trim();
        }).filter(function (label) {
            if (label === '' || seen[label]) {
                return false;
            }
            seen[label] = true;
            return true;
        });
    }

    function suggestionsBox(input) {
        var box = input.parentNode.querySelector('.' + SUGGESTIONS_CLASS);
        if (!box) {
            box = document.createElement('ul');
            box.className = SUGGESTIONS_CLASS;
            box.setAttribute('role', 'listbox');
            box.hidden = true;
            input.parentNode.appendChild(box);
        }
        return box;
    }

    function hideSuggestions(input) {
        var box = input.parentNode && input.parentNode.querySelector('.' + SUGGESTIONS_CLASS);
        if (box) {
            box.hidden = true;
        }
    }

    /* Only shown while typing; positioned by CSS right under the input (same offset parent). */
    function showSuggestions(input) {
        var words = queryWords(input);
        var box = suggestionsBox(input);
        box.textContent = '';
        if (words.length === 0) {
            box.hidden = true;
            return;
        }
        var matches = suggestionLabels(input).filter(function (label) {
            return matchesWords(normalize(label), words);
        }).slice(0, MAX_SUGGESTIONS);
        matches.forEach(function (label) {
            var item = document.createElement('li');
            item.setAttribute('role', 'option');
            item.textContent = label;
            box.appendChild(item);
        });
        box.hidden = matches.length === 0;
    }

    function moveActiveSuggestion(input, step) {
        var box = suggestionsBox(input);
        var items = Array.prototype.slice.call(box.children);
        if (box.hidden || items.length === 0) {
            return;
        }
        var current = items.findIndex(function (item) {
            return item.classList.contains('is-active');
        });
        items.forEach(function (item) {
            item.classList.remove('is-active');
        });
        var next = (current + step + items.length) % items.length;
        items[next].classList.add('is-active');
    }

    function chooseSuggestion(input, label) {
        input.value = label;
        hideSuggestions(input);
        input.dispatchEvent(new Event('input', { bubbles: true }));
    }

    /* ---------- List mode ---------- */

    /* The "no result" row/div is created lazily and placed next to the rows' parent. */
    function emptyMessageFor(input, firstRow) {
        var id = filterId(input);
        var message = document.querySelector('.' + EMPTY_CLASS + '[data-item-filter-for="' + id + '"]');
        if (message) {
            return message;
        }
        var parent = firstRow.parentNode;
        var tableSection = /^(TBODY|THEAD|TFOOT|TABLE)$/.test(parent.tagName);
        if (tableSection) {
            message = document.createElement('tr');
            var cell = document.createElement('td');
            cell.colSpan = 99;
            cell.textContent = EMPTY_MESSAGE;
            message.appendChild(cell);
            parent.appendChild(message);
        } else {
            message = document.createElement('div');
            message.textContent = EMPTY_MESSAGE;
            parent.parentNode.insertBefore(message, parent.nextSibling);
        }
        message.className = EMPTY_CLASS;
        message.setAttribute('data-item-filter-for', id);
        return message;
    }

    function setRowVisible(row, visible) {
        row.hidden = !visible;
        if (visible) {
            row.removeAttribute(HIDDEN_MARK);
        } else {
            row.setAttribute(HIDDEN_MARK, '');
        }
    }

    function applyToRows(input) {
        var rows = filterableRows(input.getAttribute('data-item-filter'));
        var words = queryWords(input);
        var wanted = activeType(input);
        var visibleCount = 0;

        rows.forEach(function (row) {
            var visible = matchesType(rowType(row), wanted) && matchesWords(normalize(rowText(row)), words);
            setRowVisible(row, visible);
            if (visible) {
                visibleCount += 1;
            }
        });

        var existing = document.querySelector('.' + EMPTY_CLASS + '[data-item-filter-for="' + filterId(input) + '"]');
        if (rows.length > 0 && visibleCount === 0) {
            setRowVisible(emptyMessageFor(input, rows[0]), true);
        } else if (existing) {
            setRowVisible(existing, false);
        }
    }

    /* ---------- Select mode ---------- */

    function resolveSelect(input) {
        var selector = input.getAttribute('data-item-filter-select');
        try {
            return selector ? document.querySelector(selector) : null;
        } catch (error) {
            return null;
        }
    }

    function fireChange(select) {
        /* A native event also reaches handlers bound with jQuery. */
        select.dispatchEvent(new Event('change', { bubbles: true }));
    }

    /* Original options are captured once; refreshing re-captures them only while nothing narrows the select. */
    function originalOptionsOf(select, input, allowRefresh) {
        var stored = AooItemFilter.originalOptions.get(select);
        if (!stored || (allowRefresh && input.value === '' && activeType(input) === '')) {
            stored = Array.prototype.slice.call(select.options);
            AooItemFilter.originalOptions.set(select, stored);
        }
        return stored;
    }

    function optionLabel(option) {
        return option.textContent.replace(/\s+/g, ' ').trim();
    }

    function applyToSelect(input) {
        var select = resolveSelect(input);
        if (!select) {
            return;
        }
        var originals = originalOptionsOf(select, input);
        if (originals.length === 0) {
            return;
        }
        var words = queryWords(input);
        var wanted = activeType(input);
        var normalizedQuery = words.join(' ');
        var previousValue = select.value;

        /* Placeholder (first option) is always kept. */
        var kept = originals.filter(function (option, index) {
            return index === 0 || (matchesType(optionType(option), wanted)
                && matchesWords(normalize(optionLabel(option)), words));
        });
        var exact = null;
        if (normalizedQuery !== '') {
            exact = kept.slice(1).filter(function (option) {
                return normalize(optionLabel(option)) === normalizedQuery;
            })[0] || null;
        }

        select.textContent = '';
        kept.forEach(function (option) {
            select.appendChild(option);
        });

        var target = exact;
        if (!target) {
            /* Keep the current choice when it survived the filter, otherwise fall back to the placeholder. */
            target = kept.filter(function (option) {
                return option.value === previousValue;
            })[0] || kept[0];
        }
        select.value = target.value;
        if (!target.selected) {
            target.selected = true;
        }
        /* Never fire change for the placeholder: its handlers would load a bogus item. */
        if (select.value !== previousValue && target !== kept[0]) {
            fireChange(select);
        }
    }

    /* ---------- Item type chips ---------- */

    /* Distinct non-empty types of the rows (list mode) or original options (select mode), in display order. */
    function collectTypes(input) {
        var found = {};
        if (input.hasAttribute('data-item-filter-select')) {
            var select = resolveSelect(input);
            if (select) {
                originalOptionsOf(select, input, true).slice(1).forEach(function (option) {
                    found[optionType(option)] = true;
                });
            }
        } else {
            filterableRows(input.getAttribute('data-item-filter')).forEach(function (row) {
                found[rowType(row)] = true;
            });
        }
        delete found[''];
        var types = Object.keys(found);
        var rank = function (type) {
            var index = TYPE_ORDER.indexOf(type);
            return index === -1 ? TYPE_ORDER.length : index;
        };
        types.sort(function (a, b) {
            return rank(a) - rank(b) || (a < b ? -1 : (a > b ? 1 : 0));
        });
        return types;
    }

    function existingTypeBar(id) {
        var bars = document.querySelectorAll('.' + TYPES_BAR_CLASS);
        for (var i = 0; i < bars.length; i++) {
            if (bars[i].getAttribute(TYPES_FOR_ATTR) === id) {
                return bars[i];
            }
        }
        return null;
    }

    function typeButton(type, label, pressed) {
        var button = document.createElement('button');
        button.type = 'button';
        button.setAttribute('data-type', type);
        button.setAttribute('aria-pressed', pressed ? 'true' : 'false');
        button.textContent = label;
        return button;
    }

    /* Idempotent: replaces the bar of this input, or removes it when fewer than two types remain. */
    function buildTypeBar(input) {
        var id = filterId(input);
        var previous = existingTypeBar(id);
        if (previous && previous.parentNode) {
            previous.parentNode.removeChild(previous);
        }
        var types = collectTypes(input);
        if (types.length < 2) {
            AooItemFilter.types[id] = '';
            return;
        }
        if (types.indexOf(AooItemFilter.types[id]) === -1) {
            AooItemFilter.types[id] = '';
        }
        var current = AooItemFilter.types[id];
        var bar = document.createElement('div');
        bar.className = TYPES_BAR_CLASS;
        bar.setAttribute(TYPES_FOR_ATTR, id);
        bar.appendChild(typeButton('', 'Tous', current === ''));
        types.forEach(function (type) {
            bar.appendChild(typeButton(type, typeLabel(type), current === type));
        });
        var anchor = input.parentNode;
        if (anchor && anchor.parentNode) {
            anchor.parentNode.insertBefore(bar, anchor.nextSibling);
        }
    }

    /* ---------- Public API ---------- */

    function apply(input) {
        if (!isFilterInput(input)) {
            return;
        }
        if (input.hasAttribute('data-item-filter-select')) {
            applyToSelect(input);
        } else {
            applyToRows(input);
        }
    }

    /* Restores the remembered value (panel re-rendered) and applies the filter. */
    function init(root) {
        var scope = root && root.querySelectorAll ? root : document;
        Array.prototype.forEach.call(scope.querySelectorAll(INPUT_SELECTOR), function (input) {
            var id = filterId(input);
            if (Object.prototype.hasOwnProperty.call(AooItemFilter.values, id)) {
                input.value = AooItemFilter.values[id];
            }
            /* Also resets a remembered type that no longer exists */
            buildTypeBar(input);
            apply(input);
        });
    }

    AooItemFilter.init = init;
    AooItemFilter.apply = apply;

    /* ---------- Delegated handlers (replaced on re-execution) ---------- */

    var HANDLERS = { input: 'onInput', focusout: 'onFocusOut', keydown: 'onKeyDown', mousedown: 'onMouseDown', click: 'onClick' };

    Object.keys(HANDLERS).forEach(function (type) {
        if (AooItemFilter[HANDLERS[type]]) {
            document.removeEventListener(type, AooItemFilter[HANDLERS[type]]);
        }
    });
    if (AooItemFilter.onFocusIn) {
        document.removeEventListener('focusin', AooItemFilter.onFocusIn);
    }
    if (AooItemFilter.onReady) {
        document.removeEventListener('DOMContentLoaded', AooItemFilter.onReady);
    }

    AooItemFilter.onInput = function (event) {
        if (!isFilterInput(event.target)) {
            return;
        }
        AooItemFilter.values[filterId(event.target)] = event.target.value;
        apply(event.target);
        /* A synthetic input event comes from picking a suggestion: keep the box closed. */
        if (event.isTrusted) {
            showSuggestions(event.target);
        }
    };

    AooItemFilter.onFocusOut = function (event) {
        if (isFilterInput(event.target)) {
            hideSuggestions(event.target);
        }
    };

    AooItemFilter.onKeyDown = function (event) {
        if (!isFilterInput(event.target)) {
            return;
        }
        var box = suggestionsBox(event.target);
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            moveActiveSuggestion(event.target, event.key === 'ArrowDown' ? 1 : -1);
            event.preventDefault();
        } else if (event.key === 'Enter') {
            var active = box.querySelector('.is-active');
            if (!box.hidden && active) {
                chooseSuggestion(event.target, active.textContent);
            }
            event.preventDefault();
        } else if (event.key === 'Escape') {
            hideSuggestions(event.target);
        }
    };

    /* mousedown (not click) fires before the input loses focus and closes the box. */
    AooItemFilter.onMouseDown = function (event) {
        var item = event.target.closest ? event.target.closest('.' + SUGGESTIONS_CLASS + ' li') : null;
        if (!item) {
            return;
        }
        var input = item.parentNode.parentNode.querySelector(INPUT_SELECTOR);
        event.preventDefault();
        if (input) {
            chooseSuggestion(input, item.textContent);
        }
    };

    AooItemFilter.onClick = function (event) {
        var button = event.target.closest ? event.target.closest('.' + TYPES_BAR_CLASS + ' button') : null;
        if (!button) {
            return;
        }
        var bar = button.parentNode;
        var input = document.getElementById(bar.getAttribute(TYPES_FOR_ATTR));
        if (!isFilterInput(input)) {
            return;
        }
        AooItemFilter.types[input.id] = button.getAttribute('data-type') || '';
        Array.prototype.forEach.call(bar.children, function (sibling) {
            sibling.setAttribute('aria-pressed', sibling === button ? 'true' : 'false');
        });
        apply(input);
        /* Refresh the open suggestions for the new type, or keep them closed when not typing */
        showSuggestions(input);
    };

    AooItemFilter.onReady = function () {
        init(document);
    };

    Object.keys(HANDLERS).forEach(function (type) {
        document.addEventListener(type, AooItemFilter[HANDLERS[type]]);
    });

    init(document);
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', AooItemFilter.onReady);
    }
})();
