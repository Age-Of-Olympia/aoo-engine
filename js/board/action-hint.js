/*
 * The actions grid shows icons only: a first click arms the button and
 * says its name and cost, a second one does the action, so a slip of the
 * finger spends nothing. Hovering, or a long press on a phone, says the
 * same without arming.
 */

import { element } from './dom.js';

const narrow = () => matchMedia('(max-width: 1023px)').matches;
const LONG_PRESS_SHOWN = 1600;
const ARMED = 'hud-action--armed';

/** A first click waits for its confirmation. */
export const actionArmed = () => document.querySelector(`.${ARMED}`) !== null;

/** No button armed any more, no hint left. */
export function disarmActions() {
    document.querySelector(`.${ARMED}`)?.classList.remove(ARMED);
    document.querySelector('.hud-action-cancel')?.remove();
    document.getElementById('hud-action-hint')?.remove();
}

function showHint(panel, button, instruction = '') {
    document.getElementById('hud-action-hint')?.remove();
    const hint = element('div');
    hint.id = 'hud-action-hint';
    hint.setAttribute('role', 'status');
    const cost = button.querySelector('[tooltip]')?.getAttribute('tooltip');
    hint.append(
        element('span', 'hud-action-hint-name', button.getAttribute('aria-label') ?? ''),
        element('span', 'hud-action-hint-tip', [cost, instruction].filter(Boolean).join(' · ')),
    );
    // On a narrow screen, over the card just above the strip, which would clip it
    if (narrow()) {
        hint.style.bottom = `${panel.offsetHeight + 8}px`;
        document.getElementById('hud-sel-pane').append(hint);
    } else {
        panel.append(hint);
    }
}

function arm(panel, button) {
    disarmActions();
    button.classList.add(ARMED);
    const cancel = element('span', 'hud-action-cancel');
    cancel.title = 'Annuler';
    cancel.append(element('span', 'ra ra-cancel'));
    button.append(cancel);
    showHint(panel, button, 'cliquez à nouveau pour confirmer');
}

/** Hints and confirmation on the actions grid `panel` (#hud-actions), whatever buttons it holds. */
export function mountActionHints(panel) {
    // Before the button's own listener, which does the action
    panel.addEventListener('click', (event) => {
        const button = event.target.closest('.action');
        const confirmed = button?.classList.contains(ARMED) && !event.target.closest('.hud-action-cancel');
        // A link opens a screen: nothing to confirm
        if (!button || confirmed || button.closest('a[href]')) {
            disarmActions();
            return;
        }
        event.preventDefault();
        event.stopPropagation();
        button.classList.contains(ARMED) ? disarmActions() : arm(panel, button);
    }, true);

    const armed = () => panel.querySelector(`.${ARMED}`);
    panel.addEventListener('mouseover', (event) => {
        const button = event.target.closest('.action');
        if (button && !narrow() && !armed()) {
            showHint(panel, button);
        }
    });
    panel.addEventListener('mouseout', (event) => {
        const button = event.target.closest('.action');
        if (button && !button.contains(event.relatedTarget) && !narrow() && !armed()) {
            disarmActions();
        }
    });
    let fading = null;
    panel.addEventListener('contextmenu', (event) => {
        const button = event.target.closest('.action');
        if (!button) {
            return;
        }
        event.preventDefault();
        clearTimeout(fading);
        if (!armed()) {
            showHint(panel, button);
            fading = setTimeout(() => armed() || disarmActions(), LONG_PRESS_SHOWN);
        }
    });
}
