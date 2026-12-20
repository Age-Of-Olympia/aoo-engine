/*
 * What lies over the board: its grid, the weather, the ⛔ on the cells a
 * step to would be refused, the graduated border, the step arrow. The
 * player switches some of them in the display options (`options`, the
 * names of the options on).
 */

import { TILE, cellLeft, cellTop, imageSize, node, pattern, sightBox } from './svg.js';

export const GRID_IMAGE = 'img/ui/view/grid.webp';
const ARROW_IMAGE = 'img/ui/view/arrow.webp';
/* The step arrow floats above its cell, as on the current board (js/view.js) */
export const ARROW_LIFT = 20;
/* The border's band, in units (js/hud.js RULER_BAND) */
const RULER_BAND = 16;

const rulerBand = (options) => (options.has('hideBoardCoords') ? 0 : RULER_BAND);

/** What the view shows: the sight and the border's band around it. */
export function viewBoxOf(sight, options) {
    const [left, top, width, height] = sightBox(sight);
    const band = rulerBand(options);
    return [left - band, top - band, width + 2 * band, height + 2 * band];
}

/** The board's grid over the sight; with levels below, only on the viewer's floor (#board-floor). */
export function drawGrid(board, defs) {
    const [x, y, width, height] = sightBox(board.sight);
    return node('rect', {
        x, y, width, height, fill: pattern(defs, 'board-grid', GRID_IMAGE), 'pointer-events': 'none',
        ...(board.lowerView && board.below.length ? { mask: 'url(#board-floor)' } : {}),
    });
}

/**
 * The weather over the whole view, as the current board's mask: its image
 * repeated from the view's top-left corner, at its own size.
 */
export async function drawWeather(weather, defs, [left, top, width, height]) {
    const [w, h] = await imageSize(weather.image);
    const tile = node('pattern', { id: 'board-weather', patternUnits: 'userSpaceOnUse', x: left, y: top, width: w, height: h });
    tile.append(node('image', { href: weather.image, width: w, height: h }));
    defs.append(tile);
    return node('rect', { x: left, y: top, width, height, fill: 'url(#board-weather)', 'pointer-events': 'none' });
}

/** The ⛔ in the middle of every cell a step to would be refused (js/blocked-tiles.js). */
export function drawBlocked(blocked) {
    const signs = node('g', { class: 'board-blocked', 'pointer-events': 'none' });
    for (const [x, y] of blocked) {
        const sign = node('text', {
            x: cellLeft(x) + TILE / 2, y: cellTop(y) + TILE / 2, 'text-anchor': 'middle', 'dominant-baseline': 'central',
            'font-size': 14, style: 'filter: drop-shadow(0 0 3px rgba(0,0,0,.7)) drop-shadow(0 0 1px #000)',
        });
        sign.textContent = '⛔';
        signs.append(sign);
    }
    return signs;
}

/**
 * The graduated border on the four sides, as js/hud.js drawRulers: dark
 * bands, the column's x above and below, the row's y left and right.
 */
export function drawRulers(sight, options) {
    const band = rulerBand(options);
    const rulers = node('g', { id: 'hud-svg-coords', 'pointer-events': 'none' });
    if (!band) {
        return rulers;
    }
    const [left, top, width, height] = sightBox(sight);
    for (const [x, y, w, h] of [[left - band, top - band, width + 2 * band, band], [left - band, top + height, width + 2 * band, band], [left - band, top, band, height], [left + width, top, band, height]]) {
        rulers.append(node('rect', { x, y, width: w, height: h, class: 'hud-svg-coord-band' }));
    }
    const label = (x, y, text) => {
        const coordinate = node('text', { x, y, 'text-anchor': 'middle', class: 'hud-svg-coord' });
        coordinate.textContent = text;
        rulers.append(coordinate);
    };
    for (let x = sight.minX; x <= sight.maxX; x++) {
        label(cellLeft(x) + TILE / 2, top - band / 2 + 4.5, x);
        label(cellLeft(x) + TILE / 2, top + height + band / 2 + 4.5, x);
    }
    for (let y = sight.minY; y <= sight.maxY; y++) {
        label(left - band / 2, cellTop(y) + TILE / 2 + 4.5, y);
        label(left + width + band / 2, cellTop(y) + TILE / 2 + 4.5, y);
    }
    return rulers;
}

/** The step arrow, hidden until a cell is aimed at. */
export const drawArrow = () => node('image', { id: 'board-step-arrow', href: ARROW_IMAGE, width: TILE, height: TILE, visibility: 'hidden', 'pointer-events': 'none' });
