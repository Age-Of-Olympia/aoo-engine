/*
 * The whole board, in the current board's depths, bottom to top
 * (Classes\View): the ground image, the levels below, the ground, plants
 * and roads walked on, what lies there and the marks, the characters, the
 * structures they stand behind, foreground pieces, the cells darkened by
 * hand, the editor's triggers and dialogs, the grid, then the weather, the
 * ⛔, the border and the step arrow.
 */

import { drawLevelsBelow } from './below.js';
import { drawEntities, drawPlaced, sunkMask } from './layers.js';
import { drawArrow, drawBlocked, drawGrid, drawRulers, drawShade, drawWeather } from './overlays.js';
import { motionOff } from './motion.js';
import { TILE, imageSize, node, pattern, sightBox } from './svg.js';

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
        drawEntities(entities((type) => WALKED_ON.includes(type)), look),
        drawPlaced(placedIn(LYING_LAYERS), defs, 'board-lying', look),
        drawEntities(entities((type) => CHARACTERS.includes(type)), look),
        drawEntities(entities((type) => !WALKED_ON.includes(type) && !CHARACTERS.includes(type)), look),
        drawPlaced(placedIn(['foreground']), defs, 'board-front', look),
        ...(board.shade ? [drawShade(board.shade)] : []),
        // The map editor's triggers and dialogs, never drawn in play: nothing may hide them
        ...(board.editor ? [drawPlaced(placedIn(['trigger', 'dialog']), defs, 'board-editor')] : []),
        ...(options.has('hideGrid') ? [] : [drawGrid(board, defs)]),
        ...(board.weather && !options.has('noMask') ? [await drawWeather(board.weather, area)] : []),

        ...(options.has('showBlockedTiles') ? [drawBlocked(board.blocked)] : []),
        drawRulers(board.sight, options),
        ...drawArrow(),
    );
    svg.replaceChildren(...content);
}

// What stays put while the board slides: the border, the step's mark, a build's choice of cell
const FIXED = ['hud-svg-coords', 'board-step-square', 'board-step-arrow', 'board-build-picker'];
const sliding = (svg) => [...svg.childNodes].filter((child) => child.nodeName !== 'defs' && !FIXED.includes(child.id));

/**
 * The content drawn now, kept before a step to slide out the strip the
 * step leaves; with its defs: placed after the new ones, they only lend
 * what the new board no longer draws (a pattern out of the new sight).
 */
export const keptContent = (svg) => [...svg.childNodes].filter((child) => !FIXED.includes(child.id));

/**
 * A step of `step` cells, as the current board shows it (js/hud.js
 * slideIn): the view is where it goes at once, and its content slides in
 * from where it was, under the border, which stays; the strip left behind
 * (`before`, cut to outside the new sight) slides out with it; the
 * character's own sprites (`viewerId`) stay in the middle.
 */
export function slideStep(svg, step, before, sight, viewerId) {
    if (motionOff() || !before.length || Math.max(Math.abs(step[0]), Math.abs(step[1])) !== 1) {
        return;
    }
    const [dx, dy] = [step[0] * TILE, -step[1] * TILE];
    const [left, top, width, height] = sightBox(sight);
    const clip = node('clipPath', { id: 'board-slide-out' });
    clip.append(node('path', {
        d: `M${left - 2 * width} ${top - 2 * height}h${5 * width}v${5 * height}h${-5 * width}zM${left} ${top}h${width}v${height}h${-width}z`,
        'clip-rule': 'evenodd',
    }));
    const leaving = node('g', { 'clip-path': 'url(#board-slide-out)' });
    leaving.append(clip, ...before);
    const moving = node('g');
    const content = sliding(svg);
    content[0].before(moving);
    moving.append(leaving, ...content);
    const avatar = svg.querySelector(`image[data-id="${viewerId}"]`);
    const stay = [avatar, avatar?.previousElementSibling].filter((sprite) => sprite?.tagName === 'image');
    // Where they start, set at once: the first frame painted must not show the board already in place
    const moves = [[moving, `translate(${dx}px,${dy}px)`], ...stay.map((sprite) => [sprite, `translate(${-dx}px,${-dy}px)`])];
    const slides = moves.map(([element, from]) => {
        element.style.transform = from;
        // Held at the end until the cleanup below, so the start set above never shows again
        return element.animate([{ transform: from }, { transform: 'none' }], { duration: SLIDE_MS, easing: 'ease-out', fill: 'forwards' });
    });
    Promise.all(slides.map((slide) => slide.finished)).then(() => {
        stay.forEach((sprite) => sprite.style.removeProperty('transform'));
        slides.forEach((slide) => slide.cancel());
        leaving.remove();
        moving.replaceWith(...moving.childNodes);
    }, () => {});
}
