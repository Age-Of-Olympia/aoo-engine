/*
 * The new board's endpoints (api/board/): what the character sees, a look
 * at a cell, a step, an action, the character's counters. Each answers
 * JSON; a failed request throws (failure() words it for the player).
 */

/** What to tell the player of a gesture that failed: refused or broken on the server, never answered, or our own mistake. */
export function failure(error) {
    console.error(error);
    if (error instanceof HttpError) {
        return `Le serveur n'a pas pu répondre (erreur ${error.status}). Réessayez dans un instant.`;
    }
    // fetch() rejects with a TypeError of its own when nothing answers
    return navigator.onLine && !/fetch|network|load failed/i.test(error.message)
        ? 'Une erreur est survenue : rechargez la page.'
        : 'Le serveur ne répond pas : vérifiez votre connexion, puis réessayez.';
}

class HttpError extends Error {
    constructor(status, url) {
        super(`${url}: ${status}`);
        this.status = status;
    }
}

async function json(response, url) {
    if (!response.ok) {
        throw new HttpError(response.status, url);
    }
    return response.json();
}

export const getJson = async (url) => json(await fetch(url), url);
export const postJson = async (url, body) => json(await fetch(url, {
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

export const fetchBoard = async () => spread(await getJson('api/board/view.php'));
export const fetchEditorBoard = async () => spread(await getJson('api/board/editor.php'));
export const fetchCharacter = () => getJson('api/board/character.php');
export const postStep = (body) => postJson('api/board/move.php', body);
export const postTeleport = (body) => postJson('api/editor/teleport.php', body);
export const postAction = (body) => postJson('api/board/act.php', body);
export const postDrop = (body) => postJson('api/board/drop.php', body);

/** A look at a cell, at an entity there when asked: null and the reason when out of sight. */
export async function fetchCell(x, y, entity = 0) {
    let response;
    try {
        response = await fetch(`api/board/observe.php?x=${x}&y=${y}${entity ? `&entity=${entity}` : ''}`);
    } catch (error) {
        return { cell: null, error: failure(error) };
    }
    if (!response.ok) {
        return { cell: null, error: (await response.json().catch(() => ({}))).error ?? String(response.status) };
    }
    return { cell: await response.json(), error: null };
}
