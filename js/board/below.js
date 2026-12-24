/*
 * Above the surface, the levels below show through the cells of the
 * viewer's level that have no ground, as LowerLevelView draws them: each a
 * little smaller about the character and mistier the deeper it is, what
 * glows (lava, fire) passing the mist by with its halo, every level with
 * its own grid. A level that is itself above the surface has ground only
 * where a floor or a material is: an opaque base and the sky its
 * see-through tiles show, a torn edge, and the shadow it casts on the
 * levels under it. The viewer's holes are torn the same way and the floor
 * around them casts its shadow into them, also from the cells just outside
 * the view. The projection view draws the same levels flat, one plane each.
 */

import { drawEntities, drawPlaced } from './layers.js';
import { GRID_IMAGE } from './overlays.js';
import { TILE, cellLeft, cellPath, cellTop, filterNode, node, pattern, sightBox, worldMask } from './svg.js';

export const LEVEL_SCALE = 0.9;
/* Per level down: kept contrast and blur; deeper levels take the last */
const FOG = [[0.65, 0.6], [0.35, 1.6], [0.18, 2.6]];
const MIST = [0.66, 0.70, 0.76];
const GLOW_BLUR = 4;
const GRID_OPACITY = 0.8;
/* The torn edge: noise frequency, bite; the shadow: blur, offset toward the bottom right, opacity */
const TEAR = [0.14, 2];
const SHADOW = [3, 7, 0.6];
/* Under a level's ground, so nothing further down shows through it; and what its see-through tiles show */
const GROUND_BASE = '#6f7f90';
const SKY_IMAGE = 'img/tiles/sky.webp';

/** The ragged edge of the holes: noise displaces their outline by a few units. */
const tearSteps = () => [
    node('feTurbulence', { type: 'fractalNoise', baseFrequency: TEAR[0], numOctaves: 2, seed: 7, result: 'noise' }),
    node('feDisplacementMap', { in: 'SourceGraphic', in2: 'noise', scale: TEAR[1], xChannelSelector: 'R', yChannelSelector: 'G', result: 'torn' }),
];

/** The filters the levels share, in `defs`, their ids under `prefix`. */
export function levelFilters(defs, prefix) {
    const merge = node('feMerge');
    merge.append(node('feMergeNode', { in: 'halo' }), node('feMergeNode', { in: 'SourceGraphic' }));
    return {
        prefix,
        defs,
        tear: filterNode(defs, `${prefix}-tear`, tearSteps()),
        shadow: filterNode(defs, `${prefix}-shadow`, [
            ...tearSteps(),
            node('feGaussianBlur', { in: 'torn', stdDeviation: SHADOW[0] }),
            node('feOffset', { dx: SHADOW[1], dy: SHADOW[1] }),
        ]),
        glow: filterNode(defs, `${prefix}-glow`, [node('feGaussianBlur', { stdDeviation: GLOW_BLUR, result: 'halo' }), merge]),
        gridFog: filterNode(defs, `${prefix}-grid-fog`, [node('feGaussianBlur', { stdDeviation: FOG[0][1] })]),
        // The mist of a level `depth` levels down: less contrast, toward the mist colour, and a blur
        fog(depth) {
            const id = `${prefix}-fog-${depth}`;
            if (defs.querySelector(`#${id}`)) {
                return `url(#${id})`;
            }
            const [contrast, blur] = FOG[Math.min(depth, FOG.length) - 1];
            const transfer = node('feComponentTransfer');
            ['feFuncR', 'feFuncG', 'feFuncB'].forEach((channel, i) => {
                transfer.append(node(channel, { type: 'linear', slope: contrast, intercept: ((1 - contrast) * MIST[i]).toFixed(3) }));
            });
            return filterNode(defs, id, [transfer, node('feGaussianBlur', { stdDeviation: blur })], { 'color-interpolation-filters': 'sRGB' });
        },
    };
}

/** Cells' outline as one path: squares drawn one by one leave hairline seams that read as a grid. */
const shapeOf = (cells) => cells.map(([x, y]) => cellPath(x, y)).join('');

/**
 * One level `depth` levels below the viewer. `transform` shrinks it about
 * the viewer on the flat board, none in a projection plane. Returns its
 * groups, bottom to top.
 */
export function drawLevel(level, depth, filters, transform = '') {
    const { defs, prefix } = filters;
    const id = `${prefix}-${depth}`;
    const [left, top, width, height] = sightBox(level.sight);
    // Above the surface, a level's ground is where a floor or a material is; at the surface, its whole box
    const ground = level.sight.z > 0
        ? shapeOf(level.placed.filter((cell) => cell.layer === 'ground' || cell.layer === 'material').map((cell) => [cell.x, cell.y]))
        : null;
    const shape = (fill) => (ground === null ? node('rect', { x: left, y: top, width, height, fill }) : node('path', { d: ground, fill }));
    const at = transform ? { transform } : {};

    const groups = [];
    const content = node('g', at);
    if (ground !== null) {
        const shade = node('g', { ...at, filter: filters.shadow, opacity: SHADOW[2] });
        shade.append(shape('#000'));
        groups.push(shade);
        const torn = node('g', { filter: filters.tear });
        torn.append(shape('#fff'));
        content.setAttribute('mask', worldMask(defs, `${id}-ground`, torn));
    }
    const misty = node('g', { filter: filters.fog(depth) });
    if (ground !== null) {
        misty.append(shape(GROUND_BASE), shape(pattern(defs, `${id}-sky`, SKY_IMAGE)));
    } else if (level.background) {
        misty.append(shape(pattern(defs, `${id}-background`, level.background)));
    }
    misty.append(drawPlaced(level.placed.filter((cell) => !cell.glows), defs, id), drawEntities(level.entities));
    content.append(misty);
    const glowing = level.placed.filter((cell) => cell.glows);
    if (glowing.length) {
        const glow = node('g', { filter: filters.glow });
        glow.append(drawPlaced(glowing, defs, `${id}-glow`));
        content.append(glow);
    }
    const grid = node('g', { filter: filters.gridFog, opacity: GRID_OPACITY });
    grid.append(shape(pattern(defs, `${id}-grid`, GRID_IMAGE)));
    content.append(grid);
    groups.push(content);
    return groups;
}

/**
 * The levels below, deepest first, seen only through the viewer's holes.
 * Adds to `defs` the mask #board-floor, the viewer's floor, which keeps the
 * board's own grid off the holes.
 */
export function drawLevelsBelow(board, defs) {
    const { sight } = board;
    const filters = levelFilters(defs, 'board-below');
    const covered = new Set(board.placed.filter((cell) => cell.layer === 'ground' || cell.layer === 'material').map((cell) => `${cell.x},${cell.y}`));
    const holes = [];
    // One cell past the sight too, for a step to slide in
    for (let x = sight.minX - 1; x <= sight.maxX + 1; x++) {
        for (let y = sight.minY - 1; y <= sight.maxY + 1; y++) {
            if (!covered.has(`${x},${y}`)) {
                holes.push([x, y]);
            }
        }
    }
    // lower-level: the projection hides it (css/hud.css), its planes show those levels instead
    const levels = node('g', {
        class: 'board-below lower-level', 'pointer-events': 'none',
        mask: worldMask(defs, 'board-void', node('path', { d: shapeOf(holes), fill: '#fff', filter: filters.tear })),
    });
    const [cx, cy] = [cellLeft(sight.x) + TILE / 2, cellTop(sight.y) + TILE / 2];
    for (const level of board.below) {
        const depth = sight.z - level.sight.z;
        levels.append(...drawLevel(level, depth, filters, `translate(${cx} ${cy}) scale(${LEVEL_SCALE ** depth}) translate(${-cx} ${-cy})`));
    }

    const floor = shapeOf([...covered].map((key) => key.split(',').map(Number)));
    const shade = node('g', { filter: filters.shadow, opacity: SHADOW[2] });
    shade.append(node('path', { d: floor, fill: '#000' }));
    levels.append(shade);
    worldMask(defs, 'board-floor', node('path', { d: floor, fill: '#fff' }));
    return levels;
}
