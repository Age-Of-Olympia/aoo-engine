/*
 * What lies on the cells, as the current board draws it (Classes\View).
 *
 * Scenery repeats one image per cell: each image becomes a pattern and
 * every cell showing it one shape filled with it, so the browser lays out a
 * few dozen shapes instead of one node per cell. A turned cell cannot share
 * a pattern and stays an image of its own. Entities are one image each.
 */

import { movingLayer } from './motion.js';
import { TILE, cellLeft, cellPath, cellTop, node, pattern, worldMask } from './svg.js';

/* A fluid element fades over this fraction of a cell on its sides open to
 * another family; every entity but plants, roads and scenery casts a
 * narrower grey copy of itself (main.css .avatar-shadow) */
const EDGE_FADE = 0.3;
const SHADOW_WIDTH = 35;
const NO_SHADOW = ['plant', 'route', 'scenery'];
const SIDES = [[0, 1, 'n'], [1, 0, 'e'], [0, -1, 's'], [-1, 0, 'w']];
const CORNERS = [[1, 1, 'ne'], [1, -1, 'se'], [-1, -1, 'sw'], [-1, 1, 'nw']];

/** An element's family: its name up to the first underscore (eau, eau_cascade join). */
const familyOf = (name) => name.split('_')[0];

/**
 * One cell's fade toward a side or a corner, as a pattern repeating on the
 * grid: a whole family's cells fading that way are then one path filled
 * with it. Linear on a side, round on the inside of a bend.
 */
function fadeTile(defs, side) {
    const id = `board-fade-${side}`;
    if (defs.querySelector(`#${id}`)) {
        return `url(#${id})`;
    }
    const [x1, y1, x2, y2] = { n: [0, 0, 0, 1], e: [1, 0, 0, 0], s: [0, 1, 0, 0], w: [0, 0, 1, 0] }[side] ?? [0, 0, 0, 0];
    const gradient = side.length === 1
        ? node('linearGradient', { id: `${id}-g`, x1, y1, x2, y2 })
        : node('radialGradient', { id: `${id}-g`, cx: side.includes('e') ? 1 : 0, cy: side.includes('n') ? 0 : 1, r: EDGE_FADE, fx: side.includes('e') ? 1 : 0, fy: side.includes('n') ? 0 : 1 });
    gradient.append(node('stop', { offset: 0, 'stop-color': '#000' }), node('stop', { offset: side.length === 1 ? EDGE_FADE : 1, 'stop-color': '#000', 'stop-opacity': 0 }));
    const tile = node('pattern', { id, patternUnits: 'userSpaceOnUse', width: TILE, height: TILE });
    tile.append(node('rect', { width: TILE, height: TILE, fill: `url(#${id}-g)` }));
    defs.append(gradient, tile);
    return `url(#${id})`;
}

/**
 * The soft shore of one family of fluid elements: on each side whose
 * neighbour is not of the family the element fades out, and on the inside
 * of a bend a round fade lets the margins of the two branches meet.
 */
function shoreMask(defs, id, cells) {
    const taken = new Set(cells.map((cell) => `${cell.x},${cell.y}`));
    const fading = new Map();
    for (const cell of cells) {
        const has = (dx, dy) => taken.has(`${cell.x + dx},${cell.y + dy}`);
        const add = (side) => fading.set(side, `${fading.get(side) ?? ''}${cellPath(cell.x, cell.y)}`);
        SIDES.filter(([dx, dy]) => !has(dx, dy)).forEach(([, , side]) => add(side));
        CORNERS.filter(([dx, dy]) => !has(dx, dy) && has(dx, 0) && has(0, dy)).forEach(([, , corner]) => add(corner));
    }
    const shapes = [...fading].map(([side, d]) => node('path', { d, fill: fadeTile(defs, side) }));
    return worldMask(defs, id, node('rect', { x: -1e5, y: -1e5, width: 2e5, height: 2e5, fill: '#fff' }), ...shapes);
}

/* A bend's second half fades out across this band around the mitre (Classes\View::ELBOW_BLEND) */
const ELBOW_BLEND = 0.3;
const CORNERS_AT = { NW: [0, 0], NE: [1, 0], SE: [1, 1], SW: [0, 1] };
const OPPOSITE = { NW: 'SE', NE: 'SW', SE: 'NW', SW: 'NE' };
const EDGE = { N: ['NW', 'NE'], E: ['NE', 'SE'], S: ['SW', 'SE'], W: ['NW', 'SW'] };

/**
 * The mask of a bend's second half (Classes\View::elementHalfDefs), in
 * the masked shape's own units: opaque on its side, fading out across the
 * mitre. Its id names the side and the bend's outer corner: elem-half-ESW.
 */
function halfMask(defs, id) {
    if (!defs.querySelector(`#${id}`)) {
        const [side, outer] = [id.slice(10, 11), id.slice(11)];
        const inner = OPPOSITE[outer];
        const own = EDGE[side][0] === inner ? EDGE[side][1] : EDGE[side][0];
        const [[x1, y1], [x2, y2]] = [CORNERS_AT[own], CORNERS_AT[OPPOSITE[own]]];
        const ramp = node('linearGradient', { id: `${id}-g`, x1, y1, x2, y2 });
        ramp.append(node('stop', { offset: 0.5 - ELBOW_BLEND / 2, 'stop-color': '#fff' }), node('stop', { offset: 0.5 + ELBOW_BLEND / 2, 'stop-color': '#000' }));
        const mask = node('mask', { id, maskContentUnits: 'objectBoundingBox' });
        mask.append(node('rect', { width: 1, height: 1, fill: `url(#${id}-g)` }));
        defs.append(ramp, mask);
    }
    return `url(#${id})`;
}

/**
 * What stands in an element sinks into it: opaque at the top, fading to the
 * bottom by as much as the element's type says, all the way unless told
 * (main.css .transparent-gradient). One mask per depth; of two elements on a
 * cell, the deeper wins.
 *
 * @returns {Map<string, string>} "x,y" of each cell where one sinks => its mask
 */
export function sinkingCells(elements, defs) {
    const depths = new Map();
    for (const { x, y, sinks = 100 } of elements) {
        depths.set(`${x},${y}`, Math.max(sinks, depths.get(`${x},${y}`) ?? 0));
    }
    const sinking = [...depths].filter(([, depth]) => depth > 0);
    new Set(sinking.map(([, depth]) => depth)).forEach((depth) => defs.append(...sunkMask(depth)));
    return new Map(sinking.map(([cell, depth]) => [cell, `url(#board-sunk-${depth})`]));
}

function sunkMask(depth) {
    const id = `board-sunk-${depth}`;
    const fade = node('linearGradient', { id: `${id}-fade`, x1: 0, y1: 0, x2: 0, y2: 1 });
    fade.append(node('stop', { offset: 0, 'stop-color': '#fff' }), node('stop', { offset: 1, 'stop-color': '#fff', 'stop-opacity': 1 - depth / 100 }));
    const mask = node('mask', { id, maskContentUnits: 'objectBoundingBox' });
    mask.append(node('rect', { width: 1, height: 1, fill: `url(#${id}-fade)` }));
    return [fade, mask];
}

/* A group's cells in connected patches (touching by a side or a corner):
 * a layer covers the box of its cells and the page composites that box
 * at every step, so scattered cells make small layers, not one spanning
 * the board */
function patches(cells) {
    const left = new Map(cells.map((cell) => [`${cell.x},${cell.y}`, cell]));
    const found = [];
    for (const start of cells) {
        if (!left.delete(`${start.x},${start.y}`)) {
            continue;
        }
        const patch = [start];
        for (let i = 0; i < patch.length; i++) {
            for (const [dx, dy] of [[-1, -1], [0, -1], [1, -1], [-1, 0], [1, 0], [-1, 1], [0, 1], [1, 1]]) {
                const key = `${patch[i].x + dx},${patch[i].y + dy}`;
                if (left.has(key)) {
                    patch.push(left.get(key));
                    left.delete(key);
                }
            }
        }
        found.push(patch);
    }
    return found;
}

/* What moves, over what stays still as the current board stacks it: one
 * layer per image, turn and shift, in the order the images first come.
 * A bend's faded half joins the layer of its turn, its fade in that
 * layer's mask; the layers of an image holding such halves come after its
 * other layers, over the whole halves they fade onto (a faded half is
 * always the horizontal one, never in a layer of the vertical turns) */
function movingLayers(cells, defs, idPrefix) {
    const groups = new Map();
    const taken = new Set();
    for (const cell of cells) {
        let key = `${cell.image}|${cell.rotation}|${cell.shift}`;
        // A layer draws a cell once: a bend's second half with the same turn goes over it, in a layer of its own
        if (taken.has(`${key}|${cell.x},${cell.y}`)) {
            key += '|again';
        }
        taken.add(`${key}|${cell.x},${cell.y}`);
        groups.set(key, [...(groups.get(key) ?? []), cell]);
    }
    // Images keep their stacking order; within an image, the layers with faded halves last
    const images = [...new Set(cells.map((cell) => cell.image))];
    const rank = (group) => images.indexOf(group[0].image) * 2 + (group.some((cell) => cell.clip) ? 1 : 0);
    const ordered = [...groups.values()].sort((a, b) => rank(a) - rank(b)).flatMap(patches);
    return ordered.map((group, n) => movingLayer(defs, `${idPrefix}-move-${n}`, {
        cells: group.map((cell) => [cell.x, cell.y, cell.clip ? halfMask(defs, cell.clip) : null]),
        motion: group[0].motion, still: group[0].image, opacity: group[0].opacity, turn: group[0].rotation, shift: group[0].shift,
    }));
}

/**
 * Placed things, one shape per layer and image, turned cells apart, bottom
 * to top, what moves over them. On the viewer's level (`shores`) fluid
 * elements fade at their shores, one mask per family (fire on lava fades
 * on its own), and half the cells shift their texture (BoardReader); the
 * levels below do neither. What lies on a cell of `sunkAt` sinks into
 * the element there, an image of its own; marks (footprints, blood) stay
 * on its surface.
 */
export function drawPlaced(placed, defs, idPrefix, { shores = false, sunkAt = new Map() } = {}) {
    const layer = node('g', { class: 'board-placed' });
    const fluid = new Set(shores ? placed.filter((cell) => cell.fluid) : []);
    const moving = placed.filter((cell) => cell.motion && !fluid.has(cell));
    const movingSet = new Set(moving);
    layer.append(...stillCells(placed.filter((cell) => !fluid.has(cell) && !movingSet.has(cell)), defs, idPrefix, sunkAt));
    layer.append(...movingLayers(moving, defs, idPrefix));
    layer.append(...fluidShores([...fluid], defs, idPrefix));
    return layer;
}

/* What does not move: a cell sharing its image with others is a piece of
 * one path filled with the image as a pattern; a turned, sinking or
 * half cell is an image of its own */
function stillCells(cells, defs, idPrefix, sunkAt) {
    const drawn = [];
    const paths = new Map();
    for (const cell of cells) {
        const sunk = cell.layer === 'mark' ? undefined : sunkAt.get(`${cell.x},${cell.y}`);
        if (cell.rotation || sunk || cell.clip) {
            drawn.push(cellImage(cell, defs, sunk));
            continue;
        }
        const shift = cell.shift ?? [0, 0];
        const key = `${cell.layer}|${cell.image}|${cell.opacity}|${shift}`;
        if (!paths.has(key)) {
            const shape = node('path', { fill: pattern(defs, `${idPrefix}-img-${paths.size}`, cell.image, TILE, TILE, shift), opacity: cell.opacity });
            paths.set(key, { shape, d: [] });
            drawn.push(shape);
        }
        paths.get(key).d.push(cellPath(cell.x, cell.y));
    }
    for (const { shape, d } of paths.values()) {
        shape.setAttribute('d', d.join(''));
    }
    return drawn;
}

/* One cell's image, turned, sinking into its element, or a bend's faded
 * half: the half's mask goes around the turned image, on it it would turn too */
function cellImage(cell, defs, sunk) {
    const [cx, cy] = [cellLeft(cell.x) + TILE / 2, cellTop(cell.y) + TILE / 2];
    const image = node('image', {
        href: cell.image, x: cellLeft(cell.x), y: cellTop(cell.y), width: TILE, height: TILE, opacity: cell.opacity,
        ...(cell.rotation ? { transform: `rotate(${cell.rotation} ${cx} ${cy})` } : {}),
        ...(sunk ? { mask: sunk } : {}),
    });
    if (!cell.clip) {
        return image;
    }
    const half = node('g', { mask: halfMask(defs, cell.clip) });
    half.append(image);
    return half;
}

// Each family of fluids, drawn inside the mask of its soft shore
function fluidShores(fluid, defs, idPrefix) {
    const families = new Map();
    for (const cell of fluid) {
        families.set(familyOf(cell.name), [...(families.get(familyOf(cell.name)) ?? []), cell]);
    }
    return [...families].map(([family, cells]) => {
        const shore = node('g', { mask: shoreMask(defs, `${idPrefix}-shore-${family}`, cells) });
        shore.append(drawPlaced(cells, defs, `${idPrefix}-fluid-${family}`));
        return shore;
    });
}

/**
 * The entities, each an image spanning its box (a figure, a wide type),
 * with its race hint under it when the player shows them (optional on
 * structures) and its grey shadow, both marked as its own (data-of);
 * what stands in an element sinks.
 */
export function drawEntities(entities, { sunkAt = new Map(), options = new Set() } = {}) {
    const layer = node('g', { class: 'board-entities' });
    for (const entity of entities) {
        if (!entity.avatar) {
            continue;
        }
        const box = { x: cellLeft(entity.x), y: cellTop(entity.y), width: entity.width * TILE, height: entity.height * TILE };
        const sunk = sunkAt.get(`${entity.x},${entity.y}`);
        const sinks = sunk ? { mask: sunk } : {};
        const spanned = entity.width !== 1 || entity.height !== 1 ? { preserveAspectRatio: 'none' } : {};
        if (entity.raceColor && options.has('raceHint') && !(entity.structure && options.has('hideStructureBorders'))) {
            layer.append(node('rect', {
                ...box, 'data-of': entity.id, 'pointer-events': 'none',
                style: options.has('raceHintMax') ? `fill: ${entity.raceColor}` : `fill: transparent; stroke-width: 5; stroke: ${entity.raceColor}`,
            }));
        }
        if (!NO_SHADOW.includes(entity.type)) {
            layer.append(node('image', {
                ...box, 'data-of': entity.id, width: SHADOW_WIDTH, href: entity.avatar, opacity: 0.5,
                style: 'filter: contrast(0) brightness(.5)', 'pointer-events': 'none', ...spanned, ...sinks,
            }));
        }
        const image = node('image', { ...box, href: entity.avatar, preserveAspectRatio: 'none', ...sinks });
        image.dataset.id = entity.id;
        image.dataset.type = entity.type;
        const title = node('title');
        title.textContent = entity.name;
        image.append(title);
        layer.append(image);
    }
    return layer;
}
