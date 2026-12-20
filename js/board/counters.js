/* The character's counters in the HUD's top bar (TopBarView), refreshed after a step or an action. */

import { fetchCharacter } from './api.js';

/** Each pill as TopBarView::pill draws it: a pool shows the part already spent as a gauge. */
export async function showCounters() {
    const { counters } = await fetchCharacter();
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
