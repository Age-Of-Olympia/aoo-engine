/*
 * What lies over the board: its grid, the weather, the ⛔ on the cells a
 * step to would be refused, the graduated border, the step arrow. The
 * player switches some of them in the display options (`options`, the
 * names of the options on).
 */

import { weatherLayer } from './motion.js';
import { TILE, cellLeft, cellPath, cellTop, imageSize, node, pattern, ringBox, sightBox } from './svg.js';

export const GRID_IMAGE = 'img/ui/view/grid.webp';
const ARROW_IMAGE = 'img/ui/view/arrow.webp';
/* The step arrow floats above its cell, as on the current board (js/view.js) */
export const ARROW_LIFT = 20;
/* The border's band, in units (js/hud.js RULER_BAND) */
export const RULER_BAND = 16;

const rulerBand = (options) => (options.has('hideBoardCoords') ? 0 : RULER_BAND);

/** What the view shows: the sight and the border's band around it. */
export function viewBoxOf(sight, options) {
    const [left, top, width, height] = sightBox(sight);
    const band = rulerBand(options);
    return [left - band, top - band, width + 2 * band, height + 2 * band];
}

/** The board's grid, over the ring a step slides in too; with levels below, only on the viewer's floor (#board-floor). */
export function drawGrid(board, defs) {
    const [x, y, width, height] = ringBox(board.sight);
    return node('rect', {
        x, y, width, height, fill: pattern(defs, 'board-grid', GRID_IMAGE), 'pointer-events': 'none',
        ...(board.lowerView && board.below.length ? { mask: 'url(#board-floor)' } : {}),
    });
}

/** The cells darkened by hand (Classes\View .cell-shade), one shape per opacity, over what stands there. */
export function drawShade({ color, cells }) {
    const paths = new Map();
    for (const [x, y, opacity] of cells) {
        paths.set(opacity, (paths.get(opacity) ?? '') + cellPath(x, y));
    }
    const shade = node('g', { class: 'board-shade', 'pointer-events': 'none' });
    for (const [opacity, d] of paths) {
        shade.append(node('path', { d, fill: color, 'fill-opacity': opacity }));
    }
    return shade;
}

/** The weather over the whole view, as the current board's mask (motion.js). */
export const drawWeather = async (weather, area) => weatherLayer(weather, await imageSize(weather.image), area);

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
    const middles = (from, to, middle) => Array.from({ length: to - from + 1 }, (_, i) => [from + i, middle(from + i) + TILE / 2]);
    rulers.append(...rulerParts(sightBox(sight), band, middles(sight.minX, sight.maxX, cellLeft), middles(sight.minY, sight.maxY, cellTop)));
    return rulers;
}

/** The bands around a box and their numbers: `columns` and `rows` are [label, middle]. Shared with the maps' border. */
export function rulerParts([left, top, width, height], band, columns, rows) {
    const rulers = [];
    for (const [x, y, w, h] of [[left - band, top - band, width + 2 * band, band], [left - band, top + height, width + 2 * band, band], [left - band, top, band, height], [left + width, top, band, height]]) {
        rulers.push(node('rect', { x, y, width: w, height: h, class: 'hud-svg-coord-band' }));
    }
    const label = (x, y, text) => {
        const coordinate = node('text', { x, y, 'text-anchor': 'middle', class: 'hud-svg-coord' });
        coordinate.textContent = text;
        rulers.push(coordinate);
    };
    for (const [x, middle] of columns) {
        label(middle, top - band / 2 + 4.5, x);
        label(middle, top + height + band / 2 + 4.5, x);
    }
    for (const [y, middle] of rows) {
        label(left - band / 2, middle + 4.5, y);
        label(left + width + band / 2, middle + 4.5, y);
    }
    return rulers;
}

/** The step's mark, hidden until a cell is aimed at: a green square on the cell, the arrow above it (Classes\View #go-rect, #go-img). */
export const drawArrow = () => [
    node('rect', { id: 'board-step-square', width: TILE, height: TILE, fill: 'green', opacity: 0.3, visibility: 'hidden', 'pointer-events': 'none' }),
    node('image', { id: 'board-step-arrow', href: ARROW_IMAGE, width: TILE, height: TILE, visibility: 'hidden', 'pointer-events': 'none' }),
];
