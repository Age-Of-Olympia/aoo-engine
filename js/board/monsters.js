/*
 * The monsters on the board: the mark over each one says what it is doing
 * (App\ReadModel\MonsterSigns), and whoever moved while the board was read
 * again covers the way on it, as js/hud.js walkSprites on the current board.
 */

import { motionOff } from './motion.js';
import { TILE, cellLeft, cellTop, node } from './svg.js';

const STEP_MS = 350;
/* The share of a step spent still on the cell reached */
const STEP_HOLD = 0.4;

/** The marks, inside each monster's cell, at its top right. */
export function drawMarks(entities) {
    const marks = node('g', { class: 'board-monster-marks', 'pointer-events': 'none' });
    for (const { id, x, y, mark } of entities.filter((entity) => entity.mark)) {
        const sign = node('text', {
            x: cellLeft(x) + TILE - 3, y: cellTop(y) + (mark.isIcon ? 20 : 17), 'text-anchor': 'end', 'data-of': id,
            ...(mark.isIcon ? { 'font-size': 19, 'font-family': 'RPGAwesome' } : { 'font-size': 20, 'font-weight': 'bold' }),
            fill: mark.color, stroke: '#fff', 'stroke-width': 3, 'paint-order': 'stroke',
        });
        sign.textContent = mark.glyph;
        marks.append(sign);
    }
    return marks;
}

const spritesOf = (root, id) => [...root.querySelectorAll(`.board-entities image[data-id="${id}"], [data-of="${id}"]`)];

/* Each cell twice: reached, then held a moment before the next step */
function framesOf(path) {
    const [endX, endY] = path.at(-1);
    return path.flatMap(([x, y], i) => {
        const transform = `translate(${(x - endX) * TILE}px, ${(endY - y) * TILE}px)`;
        return [
            ...(i > 0 ? [{ transform, offset: (i - STEP_HOLD) / (path.length - 1) }] : []),
            ...(i < path.length - 1 ? [{ transform, offset: i / (path.length - 1) }] : []),
        ];
    });
}

/**
 * Who will have moved once `next` is drawn, and their sprites before it is:
 * one that walks out of sight is no longer on the new board. `walked` gives
 * the cells the monsters went through; the two boards alone tell both ends.
 *
 * @returns {() => void} plays the walks, on the board just drawn in `svg`
 */
export function prepareWalks(svg, before, next, walked, viewerId) {
    if (!before || motionOff() || before.sight.plan !== next.sight.plan || before.sight.z !== next.sight.z) {
        return () => {};
    }
    const was = new Map(before.entities.map((entity) => [entity.id, entity]));
    const paths = new Map(Object.entries(walked).map(([id, path]) => [Number(id), path]));
    for (const { id, x, y } of next.entities) {
        const from = was.get(id);
        if (from && !paths.has(id) && (from.x !== x || from.y !== y)) {
            paths.set(id, [[from.x, from.y], [x, y]]);
        }
    }
    paths.delete(viewerId);
    const present = new Set(next.entities.map((entity) => entity.id));
    const leaving = new Map([...paths.keys()].filter((id) => !present.has(id)).map((id) => [id, spritesOf(svg, id)]));

    return () => {
        for (const [id, path] of paths) {
            const [endX, endY] = path.at(-1);
            const gone = leaving.get(id) ?? [];
            for (const sprite of gone) {
                // Drawn on the cell it left: put where its walk ends
                const { x, y } = was.get(id) ?? { x: endX, y: endY };
                sprite.setAttribute('x', Number(sprite.getAttribute('x')) + (endX - x) * TILE);
                sprite.setAttribute('y', Number(sprite.getAttribute('y')) - (endY - y) * TILE);
                sprite.removeAttribute('mask');
                svg.querySelector('.board-monster-marks')?.before(sprite);
            }
            // A path of two cells may be a straight line over several
            const cells = Math.max(path.length - 1, Math.abs(endX - path[0][0]), Math.abs(endY - path[0][1]));
            const walks = (gone.length ? gone : spritesOf(svg, id)).map((sprite) => sprite.animate(framesOf(path), { duration: STEP_MS * cells }));
            Promise.allSettled(walks.map((walk) => walk.finished)).then(() => gone.forEach((sprite) => sprite.remove()));
        }
    };
}
