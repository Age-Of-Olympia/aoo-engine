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
/** The card of the entity looked at: portrait, type, health, then what the viewer can do with it. */
function entityCard(card, act) {
    const box = element('div', 'board-entity');
    const portrait = element('img', 'board-portrait');
    portrait.src = card.portrait;
    portrait.alt = '';
    box.append(portrait, element('h2', '', card.name), element('p', 'board-type', card.typeLabel));
    if (card.pvPct !== null) {
        const health = element('div', 'board-health');
        health.style.setProperty('--pv', `${card.pvPct}%`);
        health.title = `${card.pvPct} %`;
        box.append(health);
    }
    const buttons = element('div', 'board-actions');
    for (const action of card.actions) {
        const button = element('button', 'board-action');
        const icon = element('span', `ra ${action.icon}`);
        if (action.iconColor) {
            icon.style.color = action.iconColor;
        }
        button.append(icon, ' ', element('span', '', action.label));
        button.title = action.usable ? (action.costs.length ? `Coût : ${action.costs.join(', ')}` : '') : 'Action indisponible, les pré-requis ne sont pas remplis';
        button.disabled = !action.usable;
        button.addEventListener('click', () => (action.url ? location.assign(action.url) : act(card, action)));
        buttons.append(button);
    }
    for (const link of card.links) {
        const button = element('button', 'board-action');
        button.append(element('span', `ra ${link.icon}`), ' ', element('span', '', link.label));
        button.disabled = link.url === null;
        button.title = link.title ?? '';
        button.addEventListener('click', () => location.assign(link.url));
        buttons.append(button);
    }
    box.append(buttons, element('div', 'board-report'));
    return box;
}

/** A line with a small picture and a text. */
function thumbLine(image, text) {
    const line = element('div', 'board-line');
    const picture = element('img');
    picture.src = image;
    picture.alt = '';
    line.append(picture, element('span', '', text));
    return line;
}

/**
 * What lies on the cell: on one's own cell, each line and the whole can
 * be picked up (pickup.php); elsewhere, where to go to do it.
 */
function lootBlock(loot, pick) {
    const block = element('div', 'board-block');
    block.append(element('h3', '', 'Au sol'));
    const takeButton = (fields) => {
        const button = element('button', 'board-take', '✋');
        button.title = 'Ramasser cette ligne';
        button.addEventListener('click', () => pick(fields));
        return button;
    };
    for (const stack of loot.stacks) {
        const line = thumbLine(stack.image, `${stack.label} x${stack.n}`);
        if (loot.onOwnCell) {
            line.append(takeButton({ itemId: stack.itemId }));
        }
        block.append(line);
    }
    for (const exemplar of loot.exemplars) {
        const state = exemplar.broken ? ' — brisé' : ` — durabilité ${exemplar.durability}/${exemplar.durabilityMax}`;
        const line = thumbLine(exemplar.image, exemplar.label + state);
        if (loot.onOwnCell) {
            line.append(takeButton({ instanceId: exemplar.instanceId }));
        }
        block.append(line);
    }
    if (loot.onOwnCell) {
        const all = element('button', 'board-action');
        all.append(element('span', 'ra ra-hand'), ' Tout ramasser');
        all.addEventListener('click', () => pick({}));
        block.append(all);
    } else {
        block.append(element('p', 'board-note', 'Allez sur la case pour pouvoir ramasser.'));
    }
    return block;
}

function observationPanel(cell, act, look, pick, takePassage) {
    const panel = element('div', 'board-observation');
    if (cell.card) {
        panel.append(entityCard(cell.card, act));
    }
    if (cell.passage) {
        const passage = element('button', 'board-action');
        passage.append(element('span', 'ra ra-hole-ladder'), ` ${cell.passage}`);
        passage.addEventListener('click', takePassage);
        panel.append(passage);
    }
    if (cell.loot) {
        panel.append(lootBlock(cell.loot, pick));
    }
    for (const container of cell.containers) {
        const block = element('div', 'board-block');
        block.append(element('h3', '', `Dans ${container.name}`));
        container.entries.forEach((entry) => block.append(thumbLine(entry.image, entry.label)));
        panel.append(block);
    }
    // The others on the cell: a click looks at them instead, as the current panel's "aussi ici"
    for (const entity of cell.entities.filter((entity) => entity.id !== cell.card?.id)) {
        const card = element('button', 'board-card board-other');
        card.addEventListener('click', () => look(entity.id));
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

async function observe(x, y, panel, act, entity = 0, cellActions = {}) {
    const response = await fetch(`api/board/observe.php?x=${x}&y=${y}${entity ? `&entity=${entity}` : ''}`);
    if (!response.ok) {
        panel.replaceChildren(element('p', 'board-note', (await response.json()).error ?? `${response.status}`));
        return;
    }
    panel.replaceChildren(observationPanel(
        await response.json(),
        act,
        (id) => observe(x, y, panel, act, id, cellActions),
        cellActions.pick,
        cellActions.takePassage,
    ));
    panel.hidden = false;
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
async function showCounters(bar) {
    const response = await fetch('api/board/character.php');
    if (!response.ok) {
        return;
    }
    const character = await response.json();
    const name = element('strong', 'board-name', character.name);
    const pills = character.counters.map((counter) => {
        const pill = element('span', `board-pill${counter.tone ? ` board-pill--${counter.tone}` : ''}`);
        pill.title = counter.title;
        if (counter.missingPct !== null) {
            pill.style.setProperty('--missing', `${counter.missingPct}%`);
        }
        pill.append(element('span', 'board-pill-label', counter.label), element('span', '', counter.value));
        return pill;
    });
    bar.replaceChildren(name, ...pills);
}

export async function loadBoard(svg, status, panel, bar) {
    let board;
    await redraw();

    async function redraw() {
        // The counters change with every step and action
        showCounters(bar);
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
    /* An action from the card: asks its text first when it carries one,
     * runs, shows the report in the card, then the board and the card
     * read the cell again (wounds, a building gone…). */
    let observed = null;
    async function act(card, action) {
        const body = { action: action.name, targetId: card.id, seenAt: card.at };
        if (action.askText) {
            const text = await askText(action.askText.label, action.askText.default);
            if (text === null) {
                return;
            }
            body.text = text;
        }
        const result = await postAction(body);
        if (result.status !== 'ran') {
            tell(element('span', '', result.message).outerHTML);
            return;
        }
        await redraw();
        await observe(observed[0], observed[1], panel, act, card.id, cellActions);
        // The report is the game's own HTML (rolls, damage), as the current board shows it
        const report = panel.querySelector('.board-report');
        if (report) {
            report.innerHTML = result.deathReport + result.report;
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
            await observe(observed[0], observed[1], panel, act, 0, cellActions);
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
        observe(cell[0], cell[1], panel, act, 0, cellActions);
    });
}
