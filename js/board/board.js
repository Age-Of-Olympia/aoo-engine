/*
 * The new board: draws what api/board/view.php sends, in world
 * coordinates. One cell is TILE units; x grows to the right, y to the
 * north, so a cell's top edge on screen is at -y * TILE. The view follows
 * the character through the viewBox, nothing else moves.
 *
 * Scenery repeats one image per cell: each image becomes a pattern and
 * every cell showing it one shape filled with it, so the browser lays out
 * a few dozen shapes instead of one node per cell. A turned cell cannot
 * share a pattern and stays an image of its own. Entities are one image
 * each, the nodes later steps will move and click.
 *
 * Above the surface, the levels below show through the empty cells:
 * each a little smaller about the character and mistier the deeper it
 * is, as the current board draws them (LowerLevelView).
 *
 * A step goes through api/board/move.php (the game's step rules). Moved,
 * the board reloads its data and the view slides one cell; a question
 * (dig bare-handed, jump, a choice) opens a dialog and the answer goes
 * with the same step again.
 */

import { renderActions, renderIdleSelection, renderSelection } from './selection.js';
import { showNodes, showResult, withDice } from './sheet.js';

const TILE = 50;
const SVG_NS = 'http://www.w3.org/2000/svg';
const GRID_IMAGE = 'img/ui/view/grid.webp';
const ARROW_IMAGE = 'img/ui/view/arrow.webp';
/* The step arrow floats above its cell, as on the current board (js/view.js) */
const ARROW_LIFT = 20;
const SLIDE_MS = 200;
const STEP_KEYS = { ArrowUp: [0, 1], ArrowDown: [0, -1], ArrowLeft: [-1, 0], ArrowRight: [1, 0] };
/* Per level down: kept contrast and blur, as LowerLevelView; deeper levels take the last */
const LEVEL_SCALE = 0.9;
/* The current board's depths, bottom to top (Classes\View): the ground,
 * plants and roads walked on, what lies there and the marks, then the
 * characters, the structures they stand behind, and foreground pieces. */
const GROUND_LAYERS = ['ground', 'material', 'element'];
const LYING_LAYERS = ['item', 'mark'];
const WALKED_ON = ['plant', 'route'];
const CHARACTERS = ['real', 'tutorial', 'npc', ''];
const FOG = [[0.65, 0.6], [0.35, 1.6], [0.18, 2.6]];
const MIST = [0.66, 0.70, 0.76];
/* As LowerLevelView: the halo of what glows below, the grid's opacity
 * there, the torn edge of the holes (noise frequency, bite) and the
 * shadow it casts (blur, offset toward the bottom right, opacity) */
const GLOW_BLUR = 4;
const BELOW_GRID_OPACITY = 0.8;
const TEAR = [0.14, 2];
const SHADOW = [3, 7, 0.6];
/* As Classes\View: a fluid element fades over this fraction of a cell on
 * its sides open to another family; every entity but plants, roads and
 * scenery casts a narrower grey copy of itself (main.css .avatar-shadow) */
const EDGE_FADE = 0.3;
const SHADOW_WIDTH = 35;
const NO_SHADOW = ['plant', 'route', 'scenery'];
/* What stands in an element sinks into it: opaque at the top, gone at the
 * bottom (main.css .transparent-gradient) */
const SUNK = 'url(#board-sunk)';

function node(name, attributes = {}) {
    const element = document.createElementNS(SVG_NS, name);
    for (const [key, value] of Object.entries(attributes)) {
        element.setAttribute(key, value);
    }
    return element;
}

const cellLeft = (x) => x * TILE;
const cellTop = (y) => -y * TILE;
const cellPath = (x, y) => `M${cellLeft(x)} ${cellTop(y)}h${TILE}v${TILE}h-${TILE}z`;

/** A pattern repeating `image` every width x height units, aligned on the grid, or shifted by [x, y]. */
function pattern(defs, id, image, width = TILE, height = TILE, [x, y] = [0, 0]) {
    const tile = node('pattern', { id, patternUnits: 'userSpaceOnUse', width, height, x, y });
    tile.append(node('image', { href: image, width, height }));
    defs.append(tile);
    return `url(#${id})`;
}

/** The ground image keeps its own size: some are ten cells wide. */
async function imageSize(src) {
    const image = new Image();
    image.src = src;
    try {
        await image.decode();
        return [image.naturalWidth || TILE, image.naturalHeight || TILE];
    } catch {
        return [TILE, TILE];
    }
}

/** An element's family: its name up to the first underscore (eau, eau_cascade join). */
const familyOf = (name) => name.split('_')[0];

/**
 * The soft shore of one family of fluid elements, as the current board:
 * on each side whose neighbour is not of the same family a gradient fades the element
 * out over EDGE_FADE of the cell, and on the inside of a bend a round one,
 * so the margins of the two branches meet.
 */
function edgeMask(defs, id, cells) {
    const cellsOf = new Set(cells.map((cell) => `${cell.x},${cell.y}`));
    if (!defs.querySelector('#board-fade-n')) {
        const linear = (name, x1, y1, x2, y2) => {
            const gradient = node('linearGradient', { id: `board-fade-${name}`, x1, y1, x2, y2 });
            gradient.append(node('stop', { offset: 0, 'stop-color': '#000' }), node('stop', { offset: EDGE_FADE, 'stop-color': '#000', 'stop-opacity': 0 }));
            defs.append(gradient);
        };
        const radial = (name, cx, cy) => {
            const gradient = node('radialGradient', { id: `board-fade-${name}`, cx, cy, r: EDGE_FADE, fx: cx, fy: cy });
            gradient.append(node('stop', { offset: 0, 'stop-color': '#000' }), node('stop', { offset: 1, 'stop-color': '#000', 'stop-opacity': 0 }));
            defs.append(gradient);
        };
        linear('n', 0, 0, 0, 1); linear('e', 1, 0, 0, 0); linear('s', 0, 1, 0, 0); linear('w', 0, 0, 1, 0);
        radial('ne', 1, 0); radial('se', 1, 1); radial('sw', 0, 1); radial('nw', 0, 0);
    }
    const mask = node('mask', { id, maskUnits: 'userSpaceOnUse', x: -1e5, y: -1e5, width: 2e5, height: 2e5 });
    mask.append(node('rect', { x: -1e5, y: -1e5, width: 2e5, height: 2e5, fill: '#fff' }));
    for (const cell of cells) {
        const has = (dx, dy) => cellsOf.has(`${cell.x + dx},${cell.y + dy}`);
        const fades = [[0, 1, 'n'], [1, 0, 'e'], [0, -1, 's'], [-1, 0, 'w']].filter(([dx, dy]) => !has(dx, dy)).map(([, , side]) => side);
        for (const [dx, dy, corner] of [[1, 1, 'ne'], [1, -1, 'se'], [-1, -1, 'sw'], [-1, 1, 'nw']]) {
            if (!has(dx, dy) && has(dx, 0) && has(0, dy)) {
                fades.push(corner);
            }
        }
        for (const side of fades) {
            mask.append(node('rect', { x: cellLeft(cell.x), y: cellTop(cell.y), width: TILE, height: TILE, fill: `url(#board-fade-${side})` }));
        }
    }
    defs.append(mask);
    return `url(#${id})`;
}

/** The mask that sinks what stands in an element (SUNK). */
function sunkMask(defs) {
    const fade = node('linearGradient', { id: 'board-sunk-fade', x1: 0, y1: 0, x2: 0, y2: 1 });
    fade.append(node('stop', { offset: 0, 'stop-color': '#fff' }), node('stop', { offset: 1, 'stop-color': '#000' }));
    const mask = node('mask', { id: 'board-sunk', maskContentUnits: 'objectBoundingBox' });
    mask.append(node('rect', { width: 1, height: 1, fill: 'url(#board-sunk-fade)' }));
    defs.append(fade, mask);
}

/** Placed things, one shape per layer and image, turned cells apart, bottom to top; on the viewer's level fluid elements fade at their shores. */
function drawPlaced(placed, defs, idPrefix, { edges = false } = {}) {
    const layer = node('g', { class: 'board-placed' });
    const paths = new Map();
    const fluid = edges ? placed.filter((cell) => cell.fluid) : [];
    for (const cell of placed) {
        if (fluid.includes(cell)) {
            continue;
        }
        if (cell.rotation) {
            const cx = cellLeft(cell.x) + TILE / 2;
            const cy = cellTop(cell.y) + TILE / 2;
            layer.append(node('image', {
                href: cell.image, x: cellLeft(cell.x), y: cellTop(cell.y), width: TILE, height: TILE,
                transform: `rotate(${cell.rotation} ${cx} ${cy})`, opacity: cell.opacity,
            }));
            continue;
        }
        // The levels below draw their textures unshifted (LowerLevelView)
        const shift = cell.fluid && !idPrefix.startsWith('board-below') ? cell.shift : [0, 0];
        const key = `${cell.layer}|${cell.image}|${cell.opacity}|${shift}`;
        if (!paths.has(key)) {
            const shape = node('path', { fill: pattern(defs, `${idPrefix}-img-${paths.size}`, cell.image, TILE, TILE, shift), opacity: cell.opacity });
            paths.set(key, { shape, d: [] });
            layer.append(shape);
        }
        paths.get(key).d.push(cellPath(cell.x, cell.y));
    }
    for (const { shape, d } of paths.values()) {
        shape.setAttribute('d', d.join(''));
    }
    // One mask per family: fire on lava fades on its own, the lava under it does not
    const families = new Map();
    for (const cell of fluid) {
        families.set(familyOf(cell.name), [...(families.get(familyOf(cell.name)) ?? []), cell]);
    }
    for (const [family, cells] of families) {
        const shore = node('g', { mask: edgeMask(defs, `${idPrefix}-edges-${family}`, cells) });
        shore.append(drawPlaced(cells, defs, `${idPrefix}-fluid-${family}`));
        layer.append(shore);
    }
    return layer;
}

function drawEntities(entities, sunkAt = new Set()) {
    const layer = node('g', { class: 'board-entities' });
    for (const entity of entities) {
        if (!entity.avatar) {
            continue;
        }
        const sinks = sunkAt.has(`${entity.x},${entity.y}`) ? { mask: SUNK } : {};
        const spanned = entity.width !== 1 || entity.height !== 1;
        /* The race hint (display options): who one deals with at a glance, a
         * border in the race's colour, or the whole cell filled; optional on
         * structures (Classes\View) */
        if (entity.raceColor && optionOn('raceHint') && !(entity.structure && optionOn('hideStructureBorders'))) {
            layer.append(node('rect', {
                x: cellLeft(entity.x), y: cellTop(entity.y), width: entity.width * TILE, height: entity.height * TILE, 'pointer-events': 'none',
                style: optionOn('raceHintMax') ? `fill: ${entity.raceColor}` : `fill: transparent; stroke-width: 5; stroke: ${entity.raceColor}`,
            }));
        }
        if (!NO_SHADOW.includes(entity.type ?? '')) {
            layer.append(node('image', {
                href: entity.avatar, x: cellLeft(entity.x), y: cellTop(entity.y), width: SHADOW_WIDTH, height: entity.height * TILE,
                opacity: 0.5, style: 'filter: contrast(0) brightness(.5)', 'pointer-events': 'none',
                ...(spanned ? { preserveAspectRatio: 'none' } : {}), ...sinks,
            }));
        }
        // A figure or a wide type spans its box, stretched like the current board's sprites
        const image = node('image', {
            href: entity.avatar, x: cellLeft(entity.x), y: cellTop(entity.y),
            width: entity.width * TILE, height: entity.height * TILE, preserveAspectRatio: 'none', ...sinks,
        });
        image.dataset.id = entity.id;
        image.dataset.type = entity.type;
        const title = node('title');
        title.textContent = entity.name;
        image.append(title);
        layer.append(image);
    }
    return layer;
}

/** The part of the world in sight: left, top, width, height. */
function sightBox(sight) {
    return [cellLeft(sight.minX), cellTop(sight.maxY), (sight.maxX - sight.minX + 1) * TILE, (sight.maxY - sight.minY + 1) * TILE];
}

/* The rulers' band around the board, in units (js/hud.js RULER_BAND); none
 * when the player hides the board's coordinates (the layers popover) */
const RULER_BAND = 16;
const optionOn = (option) => document.querySelector(`.hud-layer[data-option="${option}"].hud-layer--on`) !== null;
const rulerBand = () => (optionOn('hideBoardCoords') ? 0 : RULER_BAND);

/**
 * The ⛔ on every cell a step to would be refused (display option
 * showBlockedTiles, js/blocked-tiles.js): a small sign about a quarter of a
 * cell, in the middle, over everything but the rulers.
 */
function drawBlocked(board) {
    const signs = node('g', { class: 'board-blocked', 'pointer-events': 'none' });
    if (!optionOn('showBlockedTiles')) {
        return signs;
    }
    for (const [x, y] of board.blocked) {
        const sign = node('text', {
            x: cellLeft(x) + TILE / 2, y: cellTop(y) + TILE / 2, 'text-anchor': 'middle', 'dominant-baseline': 'central',
            'font-size': 14, style: 'filter: drop-shadow(0 0 3px rgba(0,0,0,.7)) drop-shadow(0 0 1px #000)',
        });
        sign.textContent = '⛔';
        signs.append(sign);
    }
    return signs;
}

/** What the view shows: the sight and the rulers' band around it. */
function viewBoxOf(sight) {
    const [left, top, width, height] = sightBox(sight);
    const band = rulerBand();
    return [left - band, top - band, width + 2 * band, height + 2 * band];
}

/**
 * The graduated border on the four sides, as js/hud.js drawRulers: dark
 * bands, the column's x above and below, the row's y left and right.
 */
function drawRulers(sight) {
    const band = rulerBand();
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

/** Moves the view to `to`, sliding from where it is. */
function slideView(svg, to) {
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

/** The mist of a level `depth` levels down: less contrast, toward the mist colour, and a blur. */
function fogFilter(defs, depth) {
    const [contrast, blur] = FOG[Math.min(depth, FOG.length) - 1];
    const filter = node('filter', { id: `board-fog-${depth}`, x: '-10%', y: '-10%', width: '120%', height: '120%', 'color-interpolation-filters': 'sRGB' });
    const transfer = node('feComponentTransfer');
    ['feFuncR', 'feFuncG', 'feFuncB'].forEach((channel, i) => {
        transfer.append(node(channel, { type: 'linear', slope: contrast, intercept: ((1 - contrast) * MIST[i]).toFixed(3) }));
    });
    filter.append(transfer, node('feGaussianBlur', { stdDeviation: blur }));
    defs.append(filter);
    return `url(#board-fog-${depth})`;
}

/** A filter by id, its region a little wider than what it draws (blurs and shadows spill). */
function filterNode(defs, id, ...steps) {
    const filter = node('filter', { id, x: '-10%', y: '-10%', width: '120%', height: '120%' });
    filter.append(...steps);
    defs.append(filter);
    return `url(#${id})`;
}

/** The ragged edge of the holes: noise displaces their outline by a few units. */
const tearSteps = () => [
    node('feTurbulence', { type: 'fractalNoise', baseFrequency: TEAR[0], numOctaves: 2, seed: 7, result: 'noise' }),
    node('feDisplacementMap', { in: 'SourceGraphic', in2: 'noise', scale: TEAR[1], xChannelSelector: 'R', yChannelSelector: 'G', result: 'torn' }),
];

/** The levels below, deepest first, seen only through the cells of this level that have no ground. */
function drawLevelsBelow(board, defs) {
    const covered = new Set(board.placed.filter((cell) => ['ground', 'material'].includes(cell.layer)).map((cell) => `${cell.x},${cell.y}`));
    const { sight } = board;
    const empty = [];
    for (let x = sight.minX; x <= sight.maxX; x++) {
        for (let y = sight.minY; y <= sight.maxY; y++) {
            if (!covered.has(`${x},${y}`)) {
                empty.push(cellPath(x, y));
            }
        }
    }
    const tear = filterNode(defs, 'board-tear', ...tearSteps());
    const mask = node('mask', { id: 'board-void', maskUnits: 'userSpaceOnUse', x: -1e5, y: -1e5, width: 2e5, height: 2e5 });
    mask.append(node('path', { d: empty.join(''), fill: '#fff', filter: tear }));
    defs.append(mask);
    const merge = node('feMerge');
    merge.append(node('feMergeNode', { in: 'halo' }), node('feMergeNode', { in: 'SourceGraphic' }));
    const glowFilter = filterNode(defs, 'board-glow', node('feGaussianBlur', { stdDeviation: GLOW_BLUR, result: 'halo' }), merge);
    const gridFog = filterNode(defs, 'board-grid-fog', node('feGaussianBlur', { stdDeviation: FOG[0][1] }));

    const cx = cellLeft(sight.x) + TILE / 2;
    const cy = cellTop(sight.y) + TILE / 2;
    // lower-level: the projection hides it (css/hud.css), its planes show those levels instead
    const levels = node('g', { class: 'board-below lower-level', mask: 'url(#board-void)', 'pointer-events': 'none' });
    for (const level of board.below) {
        const depth = sight.z - level.sight.z;
        const transform = `translate(${cx} ${cy}) scale(${LEVEL_SCALE ** depth}) translate(${-cx} ${-cy})`;
        const shrunk = node('g', { transform, filter: fogFilter(defs, depth) });
        const [left, top, width, height] = sightBox(level.sight);
        if (level.background) {
            shrunk.append(node('rect', { x: left, y: top, width, height, fill: pattern(defs, `board-below-${depth}-ground`, level.background) }));
        }
        const prefix = `board-below-${depth}`;
        shrunk.append(drawPlaced(level.placed.filter((cell) => !cell.glows), defs, prefix), drawEntities(level.entities));
        levels.append(shrunk);
        // What glows (lava, fire) passes the mist by, with a halo
        const glowing = level.placed.filter((cell) => cell.glows);
        if (glowing.length) {
            const glow = node('g', { transform, filter: glowFilter });
            glow.append(drawPlaced(glowing, defs, `${prefix}-glow`));
            levels.append(glow);
        }
        // Every level shows its cells: its own grid, under a lighter mist
        const grid = node('g', { transform, filter: gridFog, opacity: BELOW_GRID_OPACITY });
        grid.append(node('rect', { x: left, y: top, width, height, fill: pattern(defs, `${prefix}-grid`, GRID_IMAGE) }));
        levels.append(grid);
    }
    // The floor around the holes casts its shadow into them
    const shadow = filterNode(defs, 'board-shadow', ...tearSteps(),
        node('feGaussianBlur', { in: 'torn', stdDeviation: SHADOW[0] }),
        node('feOffset', { dx: SHADOW[1], dy: SHADOW[1] }));
    const floor = [...[...covered].map((key) => key.split(',').map(Number)), ...board.floorAround].map(([x, y]) => cellPath(x, y));
    const shade = node('g', { filter: shadow, opacity: SHADOW[2] });
    shade.append(node('path', { d: floor.join(''), fill: '#000' }));
    // This level's grid stays on its floor: the holes show the grids below
    const floorMask = node('mask', { id: 'board-floor', maskUnits: 'userSpaceOnUse', x: -1e5, y: -1e5, width: 2e5, height: 2e5 });
    floorMask.append(node('path', { d: floor.join(''), fill: '#fff' }));
    defs.append(floorMask);
    levels.append(shade);
    return levels;
}

/**
 * The weather over the whole view, as the current board's mask: its image
 * repeated from the view's top-left corner, at its own size. Drawn still;
 * it drifts with the animations, a later step.
 */
async function drawWeather(weather, defs, [left, top, width, height]) {
    const [w, h] = await imageSize(weather.image);
    const tile = node('pattern', { id: 'board-weather', patternUnits: 'userSpaceOnUse', x: left, y: top, width: w, height: h });
    tile.append(node('image', { href: weather.image, width: w, height: h }));
    defs.append(tile);
    return node('rect', { x: left, y: top, width, height, fill: 'url(#board-weather)', 'pointer-events': 'none' });
}

async function drawBoard(svg, board) {
    const [left, top, width, height] = sightBox(board.sight);

    const defs = node('defs');
    const content = [defs];
    if (board.background) {
        const [w, h] = await imageSize(board.background);
        content.push(node('rect', {
            x: left, y: top, width, height, fill: pattern(defs, 'ground-pattern', board.background, w, h),
        }));
    }
    if (board.below.length) {
        content.push(drawLevelsBelow(board, defs));
    }
    const placedIn = (layers) => board.placed.filter((cell) => layers.includes(cell.layer));
    const entitiesOf = (test) => board.entities.filter((entity) => test(entity.type ?? ''));
    sunkMask(defs);
    const inElement = new Set(placedIn(['element']).map((cell) => `${cell.x},${cell.y}`));
    content.push(
        drawPlaced(placedIn(GROUND_LAYERS), defs, 'board', { edges: true }),
        // The player may hide the grid and the weather (the layers popover)
        ...(optionOn('hideGrid') ? [] : [node('rect', {
            x: left, y: top, width, height, fill: pattern(defs, 'board-grid', GRID_IMAGE), 'pointer-events': 'none',
            ...(board.below.length ? { mask: 'url(#board-floor)' } : {}),
        })]),
        drawEntities(entitiesOf((type) => WALKED_ON.includes(type)), inElement),
        drawPlaced(placedIn(LYING_LAYERS), defs, 'board-lying'),
        drawEntities(entitiesOf((type) => CHARACTERS.includes(type)), inElement),
        drawEntities(entitiesOf((type) => !WALKED_ON.includes(type) && !CHARACTERS.includes(type)), inElement),
        drawPlaced(placedIn(['foreground']), defs, 'board-front'),
        ...(board.weather && !optionOn('noMask') ? [await drawWeather(board.weather, defs, [left, top, width, height])] : []),
        drawBlocked(board),
        drawRulers(board.sight),
        node('image', { id: 'board-step-arrow', href: ARROW_IMAGE, width: TILE, height: TILE, visibility: 'hidden', 'pointer-events': 'none' }),
    );
    svg.replaceChildren(...content);
}

async function fetchBoard() {
    const response = await fetch('api/board/view.php');
    if (!response.ok) {
        throw new Error(`api/board/view.php: ${response.status}`);
    }
    return response.json();
}

async function postStep(body) {
    const response = await fetch('api/board/move.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(body),
    });
    if (!response.ok) {
        throw new Error(`api/board/move.php: ${response.status}`);
    }
    return response.json();
}

/**
 * Asks the step's question in a dialog: the question's own choices, or
 * Oui / Non. Resolves to the chosen value, or null when dismissed.
 */
async function ask(question) {
    const choices = question.choices.length ? question.choices : [{ value: 1, label: 'Oui' }, { value: 0, label: 'Non' }];
    const answer = await openDialog(question.text, choices.map((choice) => [String(choice.value), choice.label]));
    const value = answer === null ? null : Number(answer.button);
    // A yes/no question is only answered by yes
    return question.choices.length || value === 1 ? value : null;
}

/** Asks for a text (an inscription…), pre-filled; null when cancelled. */
async function askText(label, initial) {
    const answer = await openDialog(label, [['ok', 'Valider'], ['', 'Annuler']], initial);
    return answer && answer.button === 'ok' ? answer.text : null;
}

/**
 * A modal dialog with a text, its buttons [value, label] and, when
 * `initial` is given, a text field. Resolves to the button pressed and the
 * text, or null when dismissed.
 */
function openDialog(text, buttons, initial = undefined) {
    const dialog = document.createElement('dialog');
    dialog.className = 'board-dialog';
    const form = document.createElement('form');
    form.method = 'dialog';
    const field = initial === undefined ? null : element('input');
    if (field) {
        field.value = initial;
        form.append(field);
    }
    const row = element('div', 'board-dialog-buttons');
    for (const [value, label] of buttons) {
        const button = element('button', '', label);
        button.value = value;
        row.append(button);
    }
    form.append(row);
    dialog.append(element('p', '', text), form);
    document.body.append(dialog);
    dialog.showModal();

    return new Promise((resolve) => {
        dialog.addEventListener('close', () => {
            dialog.remove();
            resolve(dialog.returnValue === '' ? null : { button: dialog.returnValue, text: field?.value ?? '' });
        });
    });
}

/** A DOM element with its text, built without parsing any HTML. */
function element(tag, className, text) {
    const el = document.createElement(tag);
    if (className) {
        el.className = className;
    }
    if (text !== undefined) {
        el.textContent = text;
    }
    return el;
}

/* What a look at a cell tells (api/board/observe.php): who is there,
 * topmost first, the elements, then what the cell itself says. */
/**
 * Looks at a cell (api/board/observe.php): the selection strip and the
 * actions grid show it, as the HUD does on the game's page.
 */
async function observe(x, y, panels, act, entity = 0, cellActions = {}) {
    const response = await fetch(`api/board/observe.php?x=${x}&y=${y}${entity ? `&entity=${entity}` : ''}`);
    if (!response.ok) {
        const note = element('div', 'case-infos');
        note.append(element('div', 'text', (await response.json()).error ?? `${response.status}`));
        panels.strip.replaceChildren(note);
        panels.actions.replaceChildren();
        return;
    }
    const cell = await response.json();
    // Kept per tab, reopened at the next load (js/hud.js initSelectionMemory, same keys)
    window.aooStore?.set('hudSelCoords', `${x},${y}`);
    cell.card ? window.aooStore?.set('hudSelEntity', String(cell.card.id)) : window.aooStore?.remove('hudSelEntity');
    renderSelection(cell, panels.strip, {
        showNodes,
        look: (id) => observe(x, y, panels, act, id, cellActions),
        pick: cellActions.pick,
        takePassage: cellActions.takePassage,
    });
    renderActions(cell.card, panels.actions, act);
}

async function postAction(body) {
    const response = await fetch('api/board/act.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(body),
    });
    if (!response.ok) {
        throw new Error(`api/board/act.php: ${response.status}`);
    }
    return response.json();
}

/**
 * The character's counters (api/board/character.php), as the current
 * board's top bar: a pool shows the part already spent as a gauge.
 */
async function showCounters() {
    const response = await fetch('api/board/character.php');
    if (!response.ok) {
        return;
    }
    // The HUD's own pills, as TopBarView::pill draws them
    for (const counter of (await response.json()).counters) {
        const pill = document.getElementById(`hud-pill-${counter.key}`);
        if (!pill) {
            continue;
        }
        pill.className = `hud-pill${counter.tone ? ` hud-pill--${counter.tone}` : ''}${counter.missingPct !== null ? ' hud-pill--gauge' : ''}`;
        pill.title = counter.title;
        pill.style.removeProperty('--hud-missing');
        if (counter.missingPct !== null) {
            pill.style.setProperty('--hud-missing', `${counter.missingPct}%`);
        }
        pill.querySelector('.hud-pill-value').textContent = counter.value;
    }
}

/**
 * Draws the board in `svg` and plays it: steps (keys, two clicks), and a
 * click on a cell shows it in `panels.strip`, its actions in
 * `panels.actions`; `status` tells what the server answered.
 */
export async function loadBoard(svg, status, panels, { onMoved = () => {}, onChanged = () => {}, projection = null } = {}) {
    let board;
    await redraw();

    // step: the cell moved by, for the projection's slide
    async function redraw(step = null) {
        // The counters change with every step and action
        showCounters();
        const next = await fetchBoard();
        const tilted = projection?.beforeRedraw() ?? false;
        board = next;
        await drawBoard(svg, board);
        // Tilted, the projection slides its planes itself
        tilted ? svg.setAttribute('viewBox', viewBoxOf(board.sight).join(' ')) : slideView(svg, viewBoxOf(board.sight));
        const viewer = board.entities.find((entity) => entity.x === board.sight.x && entity.y === board.sight.y && CHARACTERS.includes(entity.type ?? ''));
        projection?.afterRedraw(board.planes, sightBox(board.sight), step, viewer?.id ?? 0);
    }

    /* Notices are the game's own HTML (biome names in colour…), as the
     * current board shows them */
    function tell(html) {
        status.innerHTML = html;
    }

    let moving = false;
    async function step(dx, dy) {
        if (moving) {
            return;
        }
        moving = true;
        aim(null);
        tell('');
        try {
            const request = { x: board.sight.x + dx, y: board.sight.y + dy };
            let result = await postStep(request);
            while (result.status === 'asks') {
                const answer = await ask(result.question);
                if (answer === null) {
                    return;
                }
                request[result.question.field] = answer;
                result = await postStep(request);
            }
            if (result.status === 'died') {
                // The death screen is armed: the game's page shows it
                location.href = 'index.php';
                return;
            }
            const message = document.createElement('span');
            message.textContent = result.message;
            tell([result.deathReport, message.innerHTML, ...result.biomeNotices, ...result.notices].filter(Boolean).join('<br>'));
            if (result.status === 'moved' || result.paid) {
                await redraw(result.status === 'moved' ? [dx, dy] : null);
                // The old cell's selection is stale: one's own cell, at the centre again
                window.aooStore?.remove('hudSelCoords');
                onMoved();
                onChanged();
                lookAtOwnCell();
            }
        } finally {
            moving = false;
        }
    }

    // A display option switched in the layers popover: drawn again at once
    document.addEventListener('board:options', async () => {
        await drawBoard(svg, board);
        svg.setAttribute('viewBox', viewBoxOf(board.sight).join(' '));
    });

    document.addEventListener('keydown', (event) => {
        const delta = STEP_KEYS[event.key];
        if (delta) {
            event.preventDefault();
            step(...delta);
        }
    });
    /* An action from the card: asks its text first when it carries one,
     * runs, shows the report in the card, then the board and the card
     * read the cell again (wounds, a building gone…). */
    let observed = null;
    // As the HUD after every load or step: the panel shows one's own cell
    function lookAtOwnCell() {
        observed = [board.sight.x, board.sight.y];
        observe(...observed, panels, act, 0, cellActions);
    }
    async function act(card, action, request = null) {
        let body = request;
        if (!body) {
            body = { action: action.name, targetId: card.id, seenAt: card.at };
            if (action.askText) {
                const text = await askText(action.askText.label, action.askText.default);
                if (text === null) {
                    return;
                }
                body.text = text;
            }
        }
        // The result in the HUD's sheet, dice first when the action rolls some; the card stays as it is
        let ran = false;
        const html = await withDice(async () => {
            const result = await postAction(body);
            ran = result.status === 'ran';
            return ran ? result.deathReport + result.report : element('div', 'action-blocked', result.message).outerHTML;
        });
        showResult(html, ran ? () => act(card, action, body) : null);
        if (ran) {
            onChanged();
            await redraw();
            await observe(observed[0], observed[1], panels, act, card.id, cellActions);
        }
    }

    /* What the cell offers itself: picking up what lies on one's own cell
     * (pickup.php answers a sentence), and the passage under one's feet,
     * a step onto one's own cell. */
    const cellActions = {
        pick: async (fields) => {
            const response = await fetch('pickup.php', { method: 'POST', body: new URLSearchParams(fields) });
            tell(element('span', '', await response.text()).outerHTML);
            await redraw();
            await observe(observed[0], observed[1], panels, act, 0, cellActions);
        },
        takePassage: () => step(0, 0),
    };

    /* A click on one of the eight cells around the character shows the
     * step arrow there, unless the server would refuse the step; a second
     * click on that cell takes the step, as on the current board. */
    let aimed = null;
    function aim(cell) {
        aimed = cell;
        const arrow = svg.querySelector('#board-step-arrow');
        if (!cell) {
            arrow.setAttribute('visibility', 'hidden');
            return;
        }
        arrow.setAttribute('x', cellLeft(cell[0]));
        arrow.setAttribute('y', cellTop(cell[1]) - ARROW_LIFT);
        arrow.setAttribute('visibility', 'visible');
    }
    svg.addEventListener('click', (event) => {
        const point = new DOMPoint(event.clientX, event.clientY).matrixTransform(svg.getScreenCTM().inverse());
        const cell = [Math.floor(point.x / TILE), -Math.floor(point.y / TILE)];
        const dx = cell[0] - board.sight.x;
        const dy = cell[1] - board.sight.y;
        if (aimed && aimed[0] === cell[0] && aimed[1] === cell[1]) {
            aim(null);
            step(dx, dy);
            return;
        }
        const blocked = board.blocked.some(([x, y]) => x === cell[0] && y === cell[1]);
        aim(Math.max(Math.abs(dx), Math.abs(dy)) === 1 && !blocked ? cell : null);
        // Any cell in sight: what is there, as the current board's panel
        observed = cell;
        observe(cell[0], cell[1], panels, act, 0, cellActions);
    });
    /* A click outside the strips closes the selection: the strip names the
     * place again (js/hud.js initTheaterMode) */
    const KEEPS_SELECTION = '#ajax-data, #hud-actions, #hud-zoom, #hud-layers, #hud-side, #hud-topbar, #svg-view,'
        + ' .aoo-dialog-bg, #hud-action-modal, .hud-panel, #hud-rail, #hud-dots, #hud-carousel, #hud-backdrop, .board-dialog';
    const rest = () => {
        const place = (document.getElementById('hud-location')?.textContent ?? '').split('—')[0].trim();
        renderIdleSelection(panels.strip, place, board.weather?.label ?? '');
        panels.actions.replaceChildren();
    };
    document.addEventListener('click', (event) => {
        if (!panels.strip.querySelector('.hud-sel') || !event.target.isConnected || event.target.closest(KEEPS_SELECTION)) {
            return;
        }
        window.aooStore?.remove('hudSelCoords');
        rest();
    });

    // The selection left open before a reload comes back, except on phones (the drawer would open by itself)
    const phone = matchMedia('(max-width: 1023px)').matches && matchMedia('(pointer: coarse)').matches;
    const saved = phone ? null : window.aooStore?.get('hudSelCoords');
    if (saved) {
        const [x, y] = saved.split(',').map(Number);
        observed = [x, y];
        observe(x, y, panels, act, Number(window.aooStore.get('hudSelEntity')) || 0, cellActions);
    } else {
        lookAtOwnCell();
    }

    return {
        // Looks again at the cell in the strip (one's message of the day shows on one's card)
        refreshSelection() {
            if (panels.strip.querySelector('.hud-sel') && observed) {
                observe(...observed, panels, act, Number(window.aooStore?.get('hudSelEntity')) || 0, cellActions);
            }
        },
    };
}
