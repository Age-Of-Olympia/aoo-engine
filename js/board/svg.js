/*
 * The board's geometry and SVG helpers. The board draws in world
 * coordinates: one cell is TILE units, x grows to the right, y to the
 * north, so a cell's top edge on screen is at -y * TILE.
 */

export const TILE = 50;
const SVG_NS = 'http://www.w3.org/2000/svg';

/** An SVG element with its attributes. */
export function node(name, attributes = {}) {
    const element = document.createElementNS(SVG_NS, name);
    for (const [key, value] of Object.entries(attributes)) {
        element.setAttribute(key, value);
    }
    return element;
}

export const cellLeft = (x) => x * TILE;
export const cellTop = (y) => -y * TILE;
export const cellPath = (x, y) => `M${cellLeft(x)} ${cellTop(y)}h${TILE}v${TILE}h-${TILE}z`;

/** Where a pointer event falls on the board, in its units. */
export const pointAt = (svg, event) => new DOMPoint(event.clientX, event.clientY).matrixTransform(svg.getScreenCTM().inverse());

/** The cell under a pointer event: x, y. */
export function cellAt(svg, event) {
    const point = pointAt(svg, event);
    return [Math.floor(point.x / TILE), -Math.floor(point.y / TILE)];
}

/** The part of the world in sight: left, top, width, height. */
export function sightBox(sight) {
    return [cellLeft(sight.minX), cellTop(sight.maxY), (sight.maxX - sight.minX + 1) * TILE, (sight.maxY - sight.minY + 1) * TILE];
}

/** The same one cell wider on every side: what a step slides in. */
export function ringBox(sight) {
    const [left, top, width, height] = sightBox(sight);
    return [left - TILE, top - TILE, width + 2 * TILE, height + 2 * TILE];
}

/** A pattern repeating `image` every width x height units, aligned on the grid, or shifted by [x, y]. */
export function pattern(defs, id, image, width = TILE, height = TILE, [x, y] = [0, 0]) {
    const tile = node('pattern', { id, patternUnits: 'userSpaceOnUse', width, height, x, y });
    tile.append(node('image', { href: image, width, height }));
    defs.append(tile);
    return `url(#${id})`;
}

/** A filter by id, its region a little wider than what it draws (blurs and shadows spill). */
export function filterNode(defs, id, steps, attributes = {}) {
    const filter = node('filter', { id, x: '-10%', y: '-10%', width: '120%', height: '120%', ...attributes });
    filter.append(...steps);
    defs.append(filter);
    return `url(#${id})`;
}

/** A mask over the whole world, by id. */
export function worldMask(defs, id, ...content) {
    const mask = node('mask', { id, maskUnits: 'userSpaceOnUse', x: -1e5, y: -1e5, width: 2e5, height: 2e5 });
    mask.append(...content);
    defs.append(mask);
    return `url(#${id})`;
}

/** An image's natural size, for images that are not one cell (a ground ten cells wide, a weather). */
export async function imageSize(src) {
    const image = new Image();
    image.src = src;
    try {
        await image.decode();
        return [image.naturalWidth || TILE, image.naturalHeight || TILE];
    } catch {
        return [TILE, TILE];
    }
}
