/* What came with a step: the biome reached, the terrain walked on, the turn it started. */

import { tell } from './dialog.js';
import { element } from './dom.js';
import { ruleMessage } from './message.js';

// Lines take longer to read than a name
const NAME_SHOWN = 3000;
const LINES_SHOWN = 6000;

/** The biome the top bar names, '' for none. */
export const biomeShown = () => document.querySelector('#hud-location .hud-biome')?.textContent.replace(/^\s*·\s*/, '') ?? '';

/**
 * One message per step: what the terrain did (`notices`: lava, mud…)
 * opens a window the biome joins; without it, the biome's name, when just
 * reached, and what it changed show over the board and fade out.
 */
export function groundNews(biome, { biomeNotices = [], notices = [] }) {
    if (notices.length) {
        tellLines([...(biome ? [element('b', '', biome)] : []), ...[...biomeNotices, ...notices].map(ruleMessage)]);
    } else if (biome || biomeNotices.length) {
        showBanner(biome, biomeNotices);
    }
}

/** The turn the step started: a window to close, so that nobody misses it. */
export function turnNews({ next, lines }) {
    tellLines([element('b', '', 'Nouveau Tour'), ...lines, `Prochain Tour le ${next}.`]);
}

const tellLines = (lines) => tell(lines.flatMap((line, i) => (i ? [element('br'), line] : [line])));

// Fixed over the view's upper third: the character stays visible in the middle
function showBanner(biome, biomeNotices) {
    document.querySelector('.hud-biome-banner')?.remove();
    const { left, top, width, height } = document.getElementById('game-map').getBoundingClientRect();
    const shown = biomeNotices.length ? LINES_SHOWN : NAME_SHOWN;
    const banner = element('div', 'hud-biome-banner');
    banner.setAttribute('role', 'status');
    Object.assign(banner.style, { left: `${left + width / 2}px`, top: `${top + height / 3}px`, animationDuration: `${shown}ms` });
    if (biome) {
        banner.append(element('div', 'hud-biome-banner-name', biome));
    }
    for (const notice of biomeNotices) {
        const line = element('div', 'hud-biome-banner-line');
        line.append(ruleMessage(notice));
        banner.append(line);
    }
    document.body.append(banner);
    setTimeout(() => banner.remove(), shown);
}
