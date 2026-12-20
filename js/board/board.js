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

/** A pattern repeating `image` every width x height units, aligned on the grid. */
function pattern(defs, id, image, width = TILE, height = TILE) {
    const tile = node('pattern', { id, patternUnits: 'userSpaceOnUse', width, height });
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

/** Placed things, one shape per layer and image, turned cells apart, bottom to top. */
function drawPlaced(placed, defs, idPrefix) {
    const layer = node('g', { class: 'board-placed' });
    const paths = new Map();
    for (const cell of placed) {
        if (cell.rotation) {
            const cx = cellLeft(cell.x) + TILE / 2;
            const cy = cellTop(cell.y) + TILE / 2;
            layer.append(node('image', {
                href: cell.image, x: cellLeft(cell.x), y: cellTop(cell.y), width: TILE, height: TILE,
                transform: `rotate(${cell.rotation} ${cx} ${cy})`, opacity: cell.opacity,
            }));
            continue;
        }
        const key = `${cell.layer}|${cell.image}|${cell.opacity}`;
        if (!paths.has(key)) {
            const shape = node('path', { fill: pattern(defs, `${idPrefix}-img-${paths.size}`, cell.image), opacity: cell.opacity });
            paths.set(key, { shape, d: [] });
            layer.append(shape);
        }
        paths.get(key).d.push(cellPath(cell.x, cell.y));
    }
    for (const { shape, d } of paths.values()) {
        shape.setAttribute('d', d.join(''));
    }
    return layer;
}

function drawEntities(entities) {
    const layer = node('g', { class: 'board-entities' });
    for (const entity of entities) {
        if (!entity.avatar) {
            continue;
        }
        // A figure or a wide type spans its box, stretched like the current board's sprites
        const image = node('image', {
            href: entity.avatar, x: cellLeft(entity.x), y: cellTop(entity.y),
            width: entity.width * TILE, height: entity.height * TILE, preserveAspectRatio: 'none',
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
function viewBoxOf(sight) {
    return [cellLeft(sight.minX), cellTop(sight.maxY), (sight.maxX - sight.minX + 1) * TILE, (sight.maxY - sight.minY + 1) * TILE];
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

/** The levels below, deepest first, seen only through the cells of this level that have no ground. */
function drawLevelsBelow(board, defs) {
    const covered = new Set(board.placed.filter((cell) => cell.layer !== 'element').map((cell) => `${cell.x},${cell.y}`));
    const { sight } = board;
    const empty = [];
    for (let x = sight.minX; x <= sight.maxX; x++) {
        for (let y = sight.minY; y <= sight.maxY; y++) {
            if (!covered.has(`${x},${y}`)) {
                empty.push(cellPath(x, y));
            }
        }
    }
    const mask = node('mask', { id: 'board-void', maskUnits: 'userSpaceOnUse', x: -1e5, y: -1e5, width: 2e5, height: 2e5 });
    mask.append(node('path', { d: empty.join(''), fill: '#fff' }));
    defs.append(mask);

    const cx = cellLeft(sight.x) + TILE / 2;
    const cy = cellTop(sight.y) + TILE / 2;
    const levels = node('g', { class: 'board-below', mask: 'url(#board-void)', 'pointer-events': 'none' });
    for (const level of board.below) {
        const depth = sight.z - level.sight.z;
        const shrunk = node('g', {
            transform: `translate(${cx} ${cy}) scale(${LEVEL_SCALE ** depth}) translate(${-cx} ${-cy})`,
            filter: fogFilter(defs, depth),
        });
        const [left, top, width, height] = viewBoxOf(level.sight);
        if (level.background) {
            shrunk.append(node('rect', { x: left, y: top, width, height, fill: pattern(defs, `board-below-${depth}-ground`, level.background) }));
        }
        shrunk.append(drawPlaced(level.placed, defs, `board-below-${depth}`), drawEntities(level.entities));
        levels.append(shrunk);
    }
    return levels;
}

async function drawBoard(svg, board) {
    const [left, top, width, height] = viewBoxOf(board.sight);

    const defs = node('defs');
    const content = [defs];
    if (board.background) {
        const [w, h] = await imageSize(board.background);
        content.push(node('rect', {
            x: left, y: top, width, height, fill: pattern(defs, 'board-ground', board.background, w, h),
        }));
    }
    if (board.below.length) {
        content.push(drawLevelsBelow(board, defs));
    }
    const placedIn = (layers) => board.placed.filter((cell) => layers.includes(cell.layer));
    const entitiesOf = (test) => board.entities.filter((entity) => test(entity.type ?? ''));
    content.push(
        drawPlaced(placedIn(GROUND_LAYERS), defs, 'board'),
        node('rect', { x: left, y: top, width, height, fill: pattern(defs, 'board-grid', GRID_IMAGE), 'pointer-events': 'none' }),
        drawEntities(entitiesOf((type) => WALKED_ON.includes(type))),
        drawPlaced(placedIn(LYING_LAYERS), defs, 'board-lying'),
        drawEntities(entitiesOf((type) => CHARACTERS.includes(type))),
        drawEntities(entitiesOf((type) => !WALKED_ON.includes(type) && !CHARACTERS.includes(type))),
        drawPlaced(placedIn(['foreground']), defs, 'board-front'),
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
function ask(question) {
    const dialog = document.createElement('dialog');
    dialog.className = 'board-dialog';
    const text = document.createElement('p');
    text.textContent = question.text;
    const choices = question.choices.length ? question.choices : [{ value: 1, label: 'Oui' }, { value: 0, label: 'Non' }];
    const buttons = document.createElement('form');
    buttons.method = 'dialog';
    for (const choice of choices) {
        const button = document.createElement('button');
        button.value = String(choice.value);
        button.textContent = choice.label;
        buttons.append(button);
    }
    dialog.append(text, buttons);
    document.body.append(dialog);
    dialog.showModal();

    return new Promise((resolve) => {
        dialog.addEventListener('close', () => {
            dialog.remove();
            const answer = dialog.returnValue === '' ? null : Number(dialog.returnValue);
            // A yes/no question is only answered by yes
            resolve(question.choices.length || answer === 1 ? answer : null);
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
function observationPanel(cell) {
    const panel = element('div', 'board-observation');
    for (const entity of cell.entities) {
        const card = element('div', 'board-card');
        const image = element('img');
        image.src = entity.image;
        image.alt = '';
        card.append(image, element('span', '', entity.name));
        panel.append(card);
    }
    for (const found of cell.elements) {
        const card = element('div', 'board-card');
        const image = element('img');
        image.src = found.image;
        image.alt = '';
        if (found.rotation) {
            image.style.transform = `rotate(${found.rotation}deg)`;
        }
        const text = element('span', '', found.label);
        if (found.effectIcon) {
            text.append(' ', element('span', `ra ${found.effectIcon}`));
        }
        card.append(image, text);
        panel.append(card);
    }
    const notes = [
        cell.forbidden && '⛔ Case non praticable.',
        cell.biomes.length && `🗺️ ${cell.biomes.length > 1 ? 'Biomes' : 'Biome'} : ${cell.biomes.join(' / ')}`,
        cell.wayUp && `🧭 ${cell.wayUp}`,
        cell.lineOfFireBlockedBy && `🏹 Ligne de tir bloquée par ${cell.lineOfFireBlockedBy}.`,
        `x${cell.x}, y${cell.y}, z${cell.z}`,
    ];
    for (const note of notes.filter(Boolean)) {
        panel.append(element('p', 'board-note', note));
    }
    return panel;
}

async function observe(x, y, panel) {
    const response = await fetch(`api/board/observe.php?x=${x}&y=${y}`);
    if (!response.ok) {
        panel.replaceChildren(element('p', 'board-note', (await response.json()).error ?? `${response.status}`));
        return;
    }
    panel.replaceChildren(observationPanel(await response.json()));
    panel.hidden = false;
}

export async function loadBoard(svg, status, panel) {
    let board;
    await redraw();

    async function redraw() {
        board = await fetchBoard();
        await drawBoard(svg, board);
        slideView(svg, viewBoxOf(board.sight));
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
                await redraw();
            }
        } finally {
            moving = false;
        }
    }

    document.addEventListener('keydown', (event) => {
        const delta = STEP_KEYS[event.key];
        if (delta) {
            event.preventDefault();
            step(...delta);
        }
    });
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
        observe(cell[0], cell[1], panel);
    });
}
