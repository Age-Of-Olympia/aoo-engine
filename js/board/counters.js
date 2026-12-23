/*
 * The character's counters and place in the HUD's top bar (TopBarView),
 * and its marker on the minimap, refreshed after a step or an action.
 */

import { fetchCharacter } from './api.js';
import { element } from './dom.js';
import { showMinimap } from './minimap.js';

/** Each pill as TopBarView::pill draws it: a pool shows the part already spent as a gauge. */
export function showCharacter({ counters, place, minimap }) {
    showPlace(place);
    showMinimap(minimap);
    for (const counter of counters) {
        const pill = document.getElementById(`hud-pill-${counter.key}`);
        if (!pill) {
            continue;
        }
        pill.className = `hud-pill${counter.tone ? ` hud-pill--${counter.tone}` : ''}${counter.missingPct !== null ? ' hud-pill--gauge' : ''}`;
        pill.title = counter.title;
        pill.style.removeProperty('--hud-missing');
        if (counter.missingPct !== null) {
            pill.style.setProperty('--hud-missing', `${counter.missingPct}%`);
        }
        pill.querySelector('.hud-pill-value').textContent = counter.value;
    }
}

/** The same, asked for: someone else changed them. */
export async function refreshCounters() {
    try {
        showCharacter(await fetchCharacter());
    } catch {
        // The pills keep what they show; the next step or poll asks again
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
