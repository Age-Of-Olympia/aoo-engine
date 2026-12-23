/*
 * The new board's endpoints (api/board/): what the character sees, a look
 * at a cell, a step, an action, the character's counters. Each answers
 * JSON; a failed request throws.
 */

async function json(response, url) {
    if (!response.ok) {
        throw new Error(`${url}: ${response.status}`);
    }
    return response.json();
}

const get = async (url) => json(await fetch(url), url);
const post = async (url, body) => json(await fetch(url, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(body),
}), url);

/**
 * A board's placed things come by groups of one image (Placed::grouped):
 * spread back to one record per cell, in the same order, for the drawing.
 */
function spread(board) {
    board.placed = board.placed.flatMap(({ cells, ...group }) => cells.map(([x, y, rotation = 0, shiftX = 0, shiftY = 0]) => ({ ...group, x, y, rotation, shift: [shiftX, shiftY] })));
    board.below.forEach(spread);
    board.above.forEach(spread);
    return board;
}

export const fetchBoard = async () => spread(await get('api/board/view.php'));
export const fetchEditorBoard = async () => spread(await get('api/board/editor.php'));
export const fetchCharacter = () => get('api/board/character.php');
export const postStep = (body) => post('api/board/move.php', body);
export const postTeleport = (body) => post('api/editor/teleport.php', body);
export const postAction = (body) => post('api/board/act.php', body);

/** A look at a cell, at an entity there when asked: null and the reason when out of sight. */
export async function fetchCell(x, y, entity = 0) {
    const response = await fetch(`api/board/observe.php?x=${x}&y=${y}${entity ? `&entity=${entity}` : ''}`);
    if (!response.ok) {
        return { cell: null, error: (await response.json().catch(() => ({}))).error ?? String(response.status) };
    }
    return { cell: await response.json(), error: null };
}
