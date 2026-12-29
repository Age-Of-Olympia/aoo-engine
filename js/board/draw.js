/*
 * The whole board, in the current board's depths, bottom to top
 * (Classes\View): the ground image, the levels below, the ground, plants
 * and roads walked on, what lies there and the marks, the characters, the
 * structures they stand behind, foreground pieces, the cells darkened by
 * hand, the editor's triggers and dialogs, the grid, then the weather, the
 * ⛔, the border and the step arrow.
 */

import { drawLevelsBelow } from './below.js';
import { drawEntities, drawPlaced, sinkingCells } from './layers.js';
import { drawMarks } from './monsters.js';
import { drawArrow, drawBlocked, drawGrid, drawRulers, drawShade, drawWeather } from './overlays.js';
import { endLoops, motionOff } from './motion.js';
import { TILE, imageSize, node, pattern, ringBox, sightBox } from './svg.js';

const GROUND_LAYERS = ['ground', 'material', 'element'];
const LYING_LAYERS = ['item', 'mark'];
const WALKED_ON = ['plant', 'route'];
export const CHARACTERS = ['real', 'tutorial', 'npc', ''];
const SLIDE_MS = 200;

/** The board's content into `svg`; `options`: the display options on. */
export async function drawBoard(svg, board, options) {
    const area = sightBox(board.sight);
    // First, as it waits for its image: the moving layers look for the page one frame after they are made
    const sky = board.weather && !options.has('noMask') ? [await drawWeather(board.weather, area)] : [];
    const defs = node('defs');
    const content = [defs];
    if (board.background) {
        // The ground image keeps its own size: some are ten cells wide
        const [w, h] = await imageSize(board.background);
        const [x, y, width, height] = ringBox(board.sight);
        content.push(node('rect', { x, y, width, height, fill: pattern(defs, 'ground-pattern', board.background, w, h) }));
    }
    if (board.lowerView && board.below.length) {
        content.push(drawLevelsBelow(board, defs));
    }
    const placedIn = (layers) => board.placed.filter((cell) => layers.includes(cell.layer));
    const entities = (test) => board.entities.filter((entity) => test(entity.type));
    const look = { sunkAt: sinkingCells(placedIn(['element']), defs), options };
    content.push(
        drawPlaced(placedIn(GROUND_LAYERS), defs, 'board', { shores: true }),
        drawEntities(entities((type) => WALKED_ON.includes(type)), look),
        drawPlaced(placedIn(LYING_LAYERS), defs, 'board-lying', look),
        drawEntities(entities((type) => CHARACTERS.includes(type)), look),
        drawEntities(entities((type) => !WALKED_ON.includes(type) && !CHARACTERS.includes(type)), look),
        drawMarks(board.entities),
        drawPlaced(placedIn(['foreground']), defs, 'board-front', look),
        ...(board.shade ? [drawShade(board.shade)] : []),
        // The map editor's triggers and dialogs, never drawn in play: nothing may hide them
        ...(board.editor ? [drawPlaced(placedIn(['trigger', 'dialog']), defs, 'board-editor')] : []),
        ...(options.has('hideGrid') ? [] : [drawGrid(board, defs)]),
        ...sky,
        ...(options.has('showBlockedTiles') ? [drawBlocked(board.blocked)] : []),
        drawRulers(board.sight, options),
        ...drawArrow(),
    );
    endLoops(svg);
    svg.replaceChildren(...content);
}

// What stays put while the board slides: the weather, the border, the step's mark, a build's choice of cell
const FIXED = '.board-weather, #hud-svg-coords, #board-step-square, #board-step-arrow, #board-build-picker';
const sliding = (svg) => [...svg.children].filter((child) => child.nodeName !== 'defs' && !child.matches(FIXED));

/**
 * The board slides by `step` ([dx, dy], one cell) as soon as the step is
 * asked, without waiting for the server, as the current board does
 * (js/hud.js hudSlideBoard): the ground moves, the character's own
 * sprites (`viewerId`) stay in the middle, and the strip uncovered shows
 * the ground sent one cell past the sight; who and what stands there comes
 * with the new board. With the animations off, it moves at once.
 *
 * `finished` is when the slide has ended; back() undoes it, the step
 * having been refused.
 */
export function slideBoard(svg, step, viewerId) {
    const [x, y] = [-step[0] * TILE, step[1] * TILE];
    const content = sliding(svg);
    const moving = node('g');
    content[0].before(moving);
    moving.append(...content);
    // The avatar, its shadow and its race hint
    const stay = [...moving.querySelectorAll(`image[data-id="${viewerId}"], [data-of="${viewerId}"]`)];
    const slides = [[moving, x, y], ...stay.map((sprite) => [sprite, -x, -y])].map(([element, dx, dy]) => element.animate(
        [{ transform: 'translate(0px,0px)' }, { transform: `translate(${dx}px,${dy}px)` }],
        { duration: motionOff() ? 0 : SLIDE_MS, easing: 'ease-out', fill: 'forwards' },
    ));
    const ended = () => Promise.all(slides.map((slide) => slide.finished));
    const finished = ended();
    return {
        finished,
        async back() {
            // Reversed before its first frame, it would play from its end
            await finished;
            slides.forEach((slide) => slide.reverse());
            await ended();
            slides.forEach((slide) => slide.cancel());
            moving.replaceWith(...moving.childNodes);
        },
    };
}
