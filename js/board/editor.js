/*
 * The map editor's board (tiled.php) drawn by the new board: the board
 * around the editor's camera, then one transparent square per cell over
 * it, the cells the editor's tools click, colour and outline (js/tiled.js,
 * the biomes, the outline, the blocked cells), as the old board drew them.
 */

import { fetchEditorBoard } from './api.js';
import { drawBoard } from './draw.js';
import { TILE, cellLeft, cellTop, node, sightBox } from './svg.js';

// No border nor step mark: the editor numbers the cells in its own tool
const OPTIONS = new Set(['hideBoardCoords']);

/** Draws the board now and after each change (js/tiled.js refreshBoard). */
export function mountEditorBoard(svg) {
    window.tiledRedraw = () => drawEditorBoard(svg);
    return window.tiledRedraw();
}

/* Draws the board into `svg`, then lets the editor's scripts paint over it again */
async function drawEditorBoard(svg) {
    const board = await fetchEditorBoard();
    await drawBoard(svg, board, OPTIONS);
    const [left, top, width, height] = sightBox(board.sight);
    svg.setAttribute('viewBox', `${left} ${top} ${width} ${height}`);
    svg.append(editorCells(board));
    shareOverlays(board.editor);
}

/* The cells, as the old board's rect.case and in its order, column by column (the biome legend follows it):
 * "x,y", the full coordinates for the console, the refused ones marked */
function editorCells({ sight, blocked }) {
    const refused = new Set(blocked.map(([x, y]) => `${x},${y}`));
    const cells = node('g', { id: 'editor-cells' });
    for (let x = sight.minX; x <= sight.maxX; x++) {
        for (let y = sight.maxY; y >= sight.minY; y--) {
            cells.append(node('rect', {
                class: 'case', 'data-coords': `${x},${y}`, 'data-coords-full': `${x},${y},${sight.z},${sight.plan}`,
                ...(refused.has(`${x},${y}`) ? { 'data-blocked': '1' } : {}),
                x: cellLeft(x), y: cellTop(y), width: TILE, height: TILE, fill: 'transparent',
            }));
        }
    }
    return cells;
}

/* What the editor draws over the board comes with it; its page scripts read it from window, as from the old view */
function shareOverlays(editor) {
    Object.assign(window, {
        tiledBiomes: editor.biomes,
        tiledBiomeLevels: editor.biomeLevels,
        tiledDigWarnings: editor.digWarnings,
        tiledWhere: editor.where,
        tiledUndoNext: editor.undoNext,
    });
    for (const repaint of ['paintBiomes', 'drawOutline', 'applyTiledZoom', 'showDigWarnings']) {
        window[repaint]?.();
    }
}
