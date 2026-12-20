/*
 * Above the surface, the levels below show through the cells of the
 * viewer's level that have no ground, as LowerLevelView draws them: each a
 * little smaller about the character and mistier the deeper it is, what
 * glows (lava, fire) passing the mist by with its halo, every level with
 * its own grid. The holes' edges are torn and the floor around them casts
 * its shadow into them, also from the cells just outside the view.
 */

import { drawEntities, drawPlaced } from './layers.js';
import { GRID_IMAGE } from './overlays.js';
import { TILE, cellLeft, cellPath, cellTop, filterNode, node, pattern, sightBox, worldMask } from './svg.js';

const LEVEL_SCALE = 0.9;
/* Per level down: kept contrast and blur; deeper levels take the last */
const FOG = [[0.65, 0.6], [0.35, 1.6], [0.18, 2.6]];
const MIST = [0.66, 0.70, 0.76];
const GLOW_BLUR = 4;
const GRID_OPACITY = 0.8;
/* The torn edge: noise frequency, bite; the shadow: blur, offset toward the bottom right, opacity */
const TEAR = [0.14, 2];
const SHADOW = [3, 7, 0.6];

/** The mist of a level `depth` levels down: less contrast, toward the mist colour, and a blur. */
function fogFilter(defs, depth) {
    const [contrast, blur] = FOG[Math.min(depth, FOG.length) - 1];
    const transfer = node('feComponentTransfer');
    ['feFuncR', 'feFuncG', 'feFuncB'].forEach((channel, i) => {
        transfer.append(node(channel, { type: 'linear', slope: contrast, intercept: ((1 - contrast) * MIST[i]).toFixed(3) }));
    });
    return filterNode(defs, `board-fog-${depth}`, [transfer, node('feGaussianBlur', { stdDeviation: blur })], { 'color-interpolation-filters': 'sRGB' });
}

/** The ragged edge of the holes: noise displaces their outline by a few units. */
const tearSteps = () => [
    node('feTurbulence', { type: 'fractalNoise', baseFrequency: TEAR[0], numOctaves: 2, seed: 7, result: 'noise' }),
    node('feDisplacementMap', { in: 'SourceGraphic', in2: 'noise', scale: TEAR[1], xChannelSelector: 'R', yChannelSelector: 'G', result: 'torn' }),
];

/** One level below, shrunk about the viewer: its ground and things under the mist, what glows, its grid. */
function drawLevel(level, depth, center, defs, filters) {
    const transform = `translate(${center[0]} ${center[1]}) scale(${LEVEL_SCALE ** depth}) translate(${-center[0]} ${-center[1]})`;
    const prefix = `board-below-${depth}`;
    const [left, top, width, height] = sightBox(level.sight);
    const misty = node('g', { transform, filter: fogFilter(defs, depth) });
    if (level.background) {
        misty.append(node('rect', { x: left, y: top, width, height, fill: pattern(defs, `${prefix}-ground`, level.background) }));
    }
    misty.append(drawPlaced(level.placed.filter((cell) => !cell.glows), defs, prefix), drawEntities(level.entities));
    const groups = [misty];
    const glowing = level.placed.filter((cell) => cell.glows);
    if (glowing.length) {
        const glow = node('g', { transform, filter: filters.glow });
        glow.append(drawPlaced(glowing, defs, `${prefix}-glow`));
        groups.push(glow);
    }
    const grid = node('g', { transform, filter: filters.gridFog, opacity: GRID_OPACITY });
    grid.append(node('rect', { x: left, y: top, width, height, fill: pattern(defs, `${prefix}-grid`, GRID_IMAGE) }));
    groups.push(grid);
    return groups;
}

/**
 * The levels below, deepest first, seen only through the viewer's holes.
 * Adds to `defs` the mask #board-floor, the viewer's floor, which keeps the
 * board's own grid off the holes.
 */
export function drawLevelsBelow(board, defs) {
    const { sight } = board;
    const covered = new Set(board.placed.filter((cell) => cell.layer === 'ground' || cell.layer === 'material').map((cell) => `${cell.x},${cell.y}`));
    const holes = [];
    for (let x = sight.minX; x <= sight.maxX; x++) {
        for (let y = sight.minY; y <= sight.maxY; y++) {
            if (!covered.has(`${x},${y}`)) {
                holes.push(cellPath(x, y));
            }
        }
    }
    const tear = filterNode(defs, 'board-tear', tearSteps());
    const merge = node('feMerge');
    merge.append(node('feMergeNode', { in: 'halo' }), node('feMergeNode', { in: 'SourceGraphic' }));
    const filters = {
        glow: filterNode(defs, 'board-glow', [node('feGaussianBlur', { stdDeviation: GLOW_BLUR, result: 'halo' }), merge]),
        gridFog: filterNode(defs, 'board-grid-fog', [node('feGaussianBlur', { stdDeviation: FOG[0][1] })]),
    };

    // lower-level: the projection hides it (css/hud.css), its planes show those levels instead
    const levels = node('g', {
        class: 'board-below lower-level', 'pointer-events': 'none',
        mask: worldMask(defs, 'board-void', node('path', { d: holes.join(''), fill: '#fff', filter: tear })),
    });
    const center = [cellLeft(sight.x) + TILE / 2, cellTop(sight.y) + TILE / 2];
    for (const level of board.below) {
        levels.append(...drawLevel(level, sight.z - level.sight.z, center, defs, filters));
    }

    const floor = [...[...covered].map((key) => key.split(',').map(Number)), ...board.floorAround].map(([x, y]) => cellPath(x, y)).join('');
    const shadow = filterNode(defs, 'board-shadow', [
        ...tearSteps(),
        node('feGaussianBlur', { in: 'torn', stdDeviation: SHADOW[0] }),
        node('feOffset', { dx: SHADOW[1], dy: SHADOW[1] }),
    ]);
    const shade = node('g', { filter: shadow, opacity: SHADOW[2] });
    shade.append(node('path', { d: floor, fill: '#000' }));
    levels.append(shade);
    worldMask(defs, 'board-floor', node('path', { d: floor, fill: '#fff' }));
    return levels;
}
