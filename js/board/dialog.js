/* The board's questions: a step's (dig, jump, a choice) and an action's text. */

import { element } from './dom.js';

let opened = 0;

/**
 * A modal dialog with a text (or its nodes), its buttons [value, label] and, when
 * `initial` is given, a text field. The button of value `focused` answers
 * Enter, the first one otherwise. Resolves to the button pressed and the
 * text, or null when dismissed.
 */
function openDialog(text, buttons, initial = undefined, focused = undefined) {
    const dialog = element('dialog', 'board-dialog');
    const form = element('form');
    form.method = 'dialog';
    const field = initial === undefined ? null : element('input');
    if (field) {
        field.value = initial;
        form.append(field);
    }
    const row = element('div', 'board-dialog-buttons');
    for (const [value, label] of buttons) {
        const button = element('button', '', label);
        button.value = value;
        button.autofocus = value === focused;
        row.append(button);
    }
    form.append(row);
    const said = element('p');
    // Its text names it, and its field, to a screen reader
    said.id = `board-dialog-text-${++opened}`;
    [dialog, field].forEach((named) => named?.setAttribute('aria-labelledby', said.id));
    said.append(...[text].flat());
    dialog.append(said, form);
    document.body.append(dialog);
    dialog.showModal();

    return new Promise((resolve) => {
        dialog.addEventListener('close', () => {
            dialog.remove();
            resolve(dialog.returnValue === '' ? null : { button: dialog.returnValue, text: field?.value ?? '' });
        });
    });
}

/** A step's question: its own choices, or Oui / Non. The chosen value, or null when dismissed or answered no. */
export async function ask(question) {
    const choices = question.choices.length ? question.choices : [{ value: 1, label: 'Oui' }, { value: 0, label: 'Non' }];
    const answer = await openDialog(question.text, choices.map((choice) => [String(choice.value), choice.label]));
    const value = choices.find((choice) => String(choice.value) === answer?.button)?.value ?? null;
    return question.choices.length || value === 1 ? value : null;
}

/** Oui / Non: true when confirmed. `lasting`, for what cannot be undone: Enter answers no. */
export async function confirm(text, { lasting = false } = {}) {
    return (await openDialog(text, [['ok', 'Oui'], ['', 'Non']], undefined, lasting ? '' : 'ok'))?.button === 'ok';
}

/** A message to read (a text, or its nodes), closed by OK. */
export async function tell(text) {
    await openDialog(text, [['ok', 'OK']]);
}

/** A whole number from 1 to `max`, `max` offered; null when cancelled, after saying so when not one. */
export async function askCount(label, max) {
    const text = await askText(label, String(max));
    if (text === null) {
        return null;
    }
    const n = Number.parseInt(text, 10);
    if (Number.isNaN(n) || n < 1 || n > max) {
        await tell('Nombre invalide!');
        return null;
    }
    return n;
}

/** A text to give (an inscription…), pre-filled; null when cancelled. */
export async function askText(label, initial) {
    const answer = await openDialog(label, [['ok', 'Valider'], ['', 'Annuler']], initial);
    return answer && answer.button === 'ok' ? answer.text : null;
}
