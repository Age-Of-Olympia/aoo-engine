/*
 * The character's counters and place in the HUD's top bar (TopBarView),
 * and its marker on the minimap, refreshed after a step or an action.
 */

import { fetchCharacter } from './api.js';
import { element, make } from './dom.js';
import { latest } from './latest.js';
import { showMinimap } from './minimap.js';

const asked = latest();

/** All that the top bar and the minimap say of the character. */
export function showCharacter({ counters, effects, nextTurn, place, minimap }) {
    // What was asked for before is older
    asked();
    showPlace(place);
    showMinimap(minimap);
    showNextTurn(nextTurn);
    showCounters(counters);
    document.getElementById('hud-effects')?.replaceChildren(...effects.map(effectPill), ...effectsCount(effects.length));
}

/** The same, asked for: someone else changed them. */
export async function refreshCounters() {
    const isLast = asked();
    try {
        const character = await fetchCharacter();
        if (isLast()) {
            showCharacter(character);
        }
    } catch {
        // The pills keep what they show; the next step or poll asks again
    }
}

/* The pills in the counters' order. One that stays is the same element: the
 * tutorial may be pointing at it */
function showCounters(counters) {
    const pills = document.querySelector('.hud-pills');
    if (!pills) {
        return;
    }
    const shown = counters.map((counter) => fill(document.getElementById(`hud-pill-${counter.key}`) ?? emptyPill(counter.key), counter));
    pills.querySelectorAll('[id^="hud-pill-"]').forEach((pill) => shown.includes(pill) || pill.remove());
    shown.forEach((pill, i) => pills.children[i] === pill || pills.insertBefore(pill, pills.children[i] ?? null));
}

const emptyPill = (key) => make('span', { id: `hud-pill-${key}` }, element('span', 'hud-pill-label'), element('span', 'hud-pill-value'));

/** A counter as TopBarView::pill draws it: a pool shows the part already spent as a gauge. */
function fill(pill, { label, value, title, tone, missingPct }) {
    pill.className = `hud-pill${tone ? ` hud-pill--${tone}` : ''}${missingPct !== null ? ' hud-pill--gauge' : ''}`;
    pill.title = title;
    pill.style.removeProperty('--hud-missing');
    if (missingPct !== null) {
        pill.style.setProperty('--hud-missing', `${missingPct}%`);
    }
    pill.querySelector('.hud-pill-label').textContent = label;
    pill.querySelector('.hud-pill-value').textContent = value;
    return pill;
}

const effectPill = ({ icon, title }) => make('span', { className: 'hud-pill hud-pill--effect', title }, element('span', `ra ${icon}`));

// On a phone, one counted pill stands for them all, and leads to the sheet that lists them
function effectsCount(n) {
    if (n === 0) {
        return [];
    }
    const s = n > 1 ? 's' : '';
    const href = `infos.php?targetId=${document.getElementById('player-avatar')?.dataset.id ?? ''}`;
    return [make('a', { className: 'hud-pill hud-pill--effects-count', href, title: `${n} effet${s} actif${s}` }, element('span', 'ra ra-aura'), element('span', 'hud-pill-value', String(n)))];
}

function showNextTurn({ at, in: left }) {
    const timer = document.getElementById('next-turn-timer');
    if (timer) {
        timer.textContent = at;
        timer.title = `dans ${left}`;
    }
}

/** Where the character stands, as TopBarView writes it: plan, coordinates, the cell's first biome. */
function showPlace({ plan, x, y, z, biome }) {
    const label = document.getElementById('hud-location');
    if (!label) {
        return;
    }
    label.replaceChildren(element('span', 'hud-plan', `${plan} — `), `(${x}, ${y}, ${z})`);
    if (biome !== null) {
        label.append(element('span', 'hud-biome', ` · ${biome}`));
    }
}
