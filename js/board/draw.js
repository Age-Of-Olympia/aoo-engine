/*
 * The whole board, in the current board's depths, bottom to top
 * (Classes\View): the ground image, the levels below, the ground, plants
 * and roads walked on, the grid, what lies there and the marks, the
 * characters, the structures they stand behind, foreground pieces, then the
 * weather, the ⛔, the border and the step arrow.
 */

import { drawLevelsBelow } from './below.js';
import { drawEntities, drawPlaced, sunkMask } from './layers.js';
import { drawArrow, drawBlocked, drawGrid, drawRulers, drawWeather } from './overlays.js';
import { imageSize, node, pattern, sightBox } from './svg.js';

const GROUND_LAYERS = ['ground', 'material', 'element'];
const LYING_LAYERS = ['item', 'mark'];
const WALKED_ON = ['plant', 'route'];
export const CHARACTERS = ['real', 'tutorial', 'npc', ''];
const SLIDE_MS = 200;

/** The board's content into `svg`; `options`: the display options on. */
export async function drawBoard(svg, board, options) {
    const area = sightBox(board.sight);
    const defs = node('defs');
    const content = [defs];
    if (board.background) {
        // The ground image keeps its own size: some are ten cells wide
        const [w, h] = await imageSize(board.background);
        const [x, y, width, height] = area;
        content.push(node('rect', { x, y, width, height, fill: pattern(defs, 'ground-pattern', board.background, w, h) }));
    }
    if (board.lowerView && board.below.length) {
        content.push(drawLevelsBelow(board, defs));
    }
    const placedIn = (layers) => board.placed.filter((cell) => layers.includes(cell.layer));
    const entities = (test) => board.entities.filter((entity) => test(entity.type));
    sunkMask(defs);
    const look = { sunkAt: new Set(placedIn(['element']).map((cell) => `${cell.x},${cell.y}`)), options };
    content.push(
        drawPlaced(placedIn(GROUND_LAYERS), defs, 'board', { shores: true }),
        ...(options.has('hideGrid') ? [] : [drawGrid(board, defs)]),
        drawEntities(entities((type) => WALKED_ON.includes(type)), look),
        drawPlaced(placedIn(LYING_LAYERS), defs, 'board-lying', look),
        drawEntities(entities((type) => CHARACTERS.includes(type)), look),
        drawEntities(entities((type) => !WALKED_ON.includes(type) && !CHARACTERS.includes(type)), look),
        drawPlaced(placedIn(['foreground']), defs, 'board-front', look),
        ...(board.weather && !options.has('noMask') ? [await drawWeather(board.weather, area)] : []),
        ...(options.has('showBlockedTiles') ? [drawBlocked(board.blocked)] : []),
        drawRulers(board.sight, options),
        drawArrow(),
    );
    svg.replaceChildren(...content);
}

/** Moves the view to `to`, sliding from where it is. */
export function slideView(svg, to) {
    const from = svg.viewBox.baseVal;
    if (!from.width || matchMedia('(prefers-reduced-motion: reduce)').matches) {
        svg.setAttribute('viewBox', to.join(' '));
        return;
    }
    const start = [from.x, from.y, from.width, from.height];
    const began = performance.now();
    const frame = (now) => {
        const progress = Math.min(1, (now - began) / SLIDE_MS);
        svg.setAttribute('viewBox', start.map((value, i) => value + (to[i] - value) * progress).join(' '));
        if (progress < 1) {
            requestAnimationFrame(frame);
        }
    };
    requestAnimationFrame(frame);
}
