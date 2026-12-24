/*
 * Choosing the cell to build on (js/build_picker.js on the game's page):
 * the screen dimmed but for the builder's reach, framed in the tutorial's
 * pulsing gold (css/tutorial/tutorial.css); in the board, a red tint on
 * the blocked cells within reach and, under the pointer, the built form's
 * cells, green when all are free and red otherwise, with its picture. The clicked cell is the
 * form's origin; some cell of the form must touch the builder (the
 * server's rule, BuildSitePick, judges again). Escape or « Annuler » leave.
 */

import { element } from './dom.js';
import { TILE, cellLeft, cellTop, node } from './svg.js';

const OK = 'rgba(40, 167, 69, .85)';
const BAD = 'rgba(220, 53, 69, .85)';
const BLOCKED_TINT = 'rgba(220, 53, 69, .32)';
const OUTLINE = 3;
// The frame's margin around the reach, and the hole's around the frame, in screen pixels (TutorialHighlighter)
const FRAME_GAP = 5;
const HOLE_GAP = 4;

const key = (x, y) => `${x},${y}`;
const inSight = (sight, x, y) => x >= sight.minX && x <= sight.maxX && y >= sight.minY && y <= sight.maxY;

function banner(pending, footprint, cancel) {
    const box = element('div', 'tx-banner');
    box.id = 'build-picker-banner';
    box.style.cssText = 'position:fixed;top:12px;left:50%;transform:translateX(-50%);z-index:100000;border-radius:6px;'
        + 'padding:10px 16px;font-weight:bold;box-shadow:0 2px 10px rgba(0,0,0,0.4);';
    const button = element('button', '', 'Annuler');
    button.id = 'build-picker-cancel';
    button.style.marginLeft = '10px';
    button.addEventListener('click', cancel);
    box.append(
        element('span', 'ra ra-tower'),
        ` Construire ${pending.name} : cliquez une case libre adjacente`
        + (footprint.length > 1 ? ` (emprise de ${footprint.length} cases, la case cliquée est l’origine)` : '')
        + (pending.buildFor === 'faction' ? ' — pour votre faction' : '') + ' ',
        button,
    );
    return box;
}

/** The dimmed screen with its hole, and the gold frame, kept on the reach while the board moves or zooms. */
class Spotlight {
    constructor() {
        this.veil = node('svg', { style: 'position:fixed;inset:0;width:100vw;height:100vh;z-index:9998;pointer-events:none' });
        const mask = node('mask', { id: 'build-picker-mask', maskUnits: 'userSpaceOnUse' });
        this.hole = node('rect', { rx: 6, ry: 6, fill: '#000' });
        mask.append(node('rect', { width: '100%', height: '100%', fill: '#fff' }), this.hole);
        this.veil.append(mask, node('rect', { width: '100%', height: '100%', fill: '#000', 'fill-opacity': 0.5, mask: 'url(#build-picker-mask)' }));
        this.frame = element('div', 'build-picker-frame');
        this.frame.id = 'build-picker-frame';
        this.box = null;
    }

    // `box`: the reach in the board's units, [left, top, size]; `svg`: the board
    show(svg, box) {
        this.svg = svg;
        this.box = box;
        document.body.append(this.veil, this.frame);
        const follow = () => {
            if (this.box) {
                this.place();
                requestAnimationFrame(follow);
            }
        };
        follow();
    }

    place() {
        const matrix = this.svg.getScreenCTM();
        if (!matrix) {
            return;
        }
        const [left, top, size] = this.box;
        const corner = new DOMPoint(left, top).matrixTransform(matrix);
        const side = size * matrix.a;
        const [x, y, w] = [corner.x - FRAME_GAP, corner.y - FRAME_GAP, side + 2 * FRAME_GAP];
        Object.assign(this.frame.style, { left: `${x}px`, top: `${y}px`, width: `${w}px`, height: `${w}px` });
        for (const [name, value] of [['x', x - HOLE_GAP], ['y', y - HOLE_GAP], ['width', w + 2 * HOLE_GAP], ['height', w + 2 * HOLE_GAP]]) {
            this.hole.setAttribute(name, value);
        }
    }

    hide() {
        this.box = null;
        this.veil.remove();
        this.frame.remove();
    }
}

/** One build's choice of cell on `board`'s data, drawn in `layer` (an SVG group over the board). */
export class BuildPicker {
    constructor(pending, board, layer, onPick, onLeave) {
        this.pending = pending;
        this.footprint = pending.footprint?.length ? pending.footprint : [[0, 0]];
        this.extent = Math.max(...this.footprint.flat().map(Math.abs));
        this.layer = layer;
        this.onPick = onPick;
        this.onLeave = onLeave;
        this.know(board);
        this.ghost = node('g', { 'pointer-events': 'none' });
        this.banner = banner(pending, this.footprint, () => this.leave());
        this.spotlight = new Spotlight();
        this.escape = (event) => event.key === 'Escape' && this.leave();
    }

    know(board) {
        this.board = board;
        this.blocked = new Set(board.blocked.map(([x, y]) => key(x, y)));
    }

    /** The board drawn again under the choice, the character having walked or something having changed. */
    moveTo(board) {
        this.know(board);
        this.draw();
    }

    start() {
        this.draw();
        this.spotlight.show(this.layer.ownerSVGElement, this.spotlight.box);
        document.body.append(this.banner);
        document.addEventListener('keydown', this.escape);
    }

    // The reach in light, the blocked cells within it tinted
    draw() {
        const { sight } = this.board;
        const reach = 1 + this.extent;
        this.spotlight.box = [cellLeft(sight.x - reach), cellTop(sight.y + reach), (2 * reach + 1) * TILE];
        const tints = node('g');
        for (const [x, y] of this.board.blocked) {
            if (Math.max(Math.abs(x - sight.x), Math.abs(y - sight.y)) <= reach) {
                tints.append(node('rect', { x: cellLeft(x), y: cellTop(y), width: TILE, height: TILE, fill: BLOCKED_TINT }));
            }
        }
        this.layer.replaceChildren(tints, this.ghost);
    }

    cellsAt(x, y) {
        return this.footprint.map(([dx, dy]) => [x + dx, y + dy]);
    }

    // Some cell of the form within one step of the builder
    touches(x, y) {
        const { sight } = this.board;
        return this.cellsAt(x, y).some(([cx, cy]) => Math.max(Math.abs(cx - sight.x), Math.abs(cy - sight.y)) <= 1);
    }

    free(x, y) {
        return this.cellsAt(x, y).every(([cx, cy]) => inSight(this.board.sight, cx, cy) && !this.blocked.has(key(cx, cy)));
    }

    // The form under the pointer, when it would touch the builder
    hover([x, y]) {
        this.ghost.replaceChildren();
        if (!this.touches(x, y)) {
            return;
        }
        const cells = this.cellsAt(x, y).filter(([cx, cy]) => inSight(this.board.sight, cx, cy));
        const color = this.free(x, y) ? OK : BAD;
        if (this.pending.ghostImg && cells.length) {
            const xs = cells.map(([cx]) => cellLeft(cx));
            const ys = cells.map(([, cy]) => cellTop(cy));
            const [minX, minY] = [Math.min(...xs), Math.min(...ys)];
            this.ghost.append(node('image', {
                href: this.pending.ghostImg, x: minX, y: minY, width: Math.max(...xs) + TILE - minX, height: Math.max(...ys) + TILE - minY,
                opacity: 0.55, preserveAspectRatio: 'none',
            }));
        }
        for (const [cx, cy] of cells) {
            this.ghost.append(node('rect', {
                x: cellLeft(cx) + OUTLINE / 2, y: cellTop(cy) + OUTLINE / 2, width: TILE - OUTLINE, height: TILE - OUTLINE,
                fill: 'none', stroke: color, 'stroke-width': OUTLINE,
            }));
        }
    }

    // A free cell whose form touches the builder is the one; any other click does nothing
    click([x, y]) {
        if (this.touches(x, y) && this.free(x, y)) {
            this.leave();
            this.onPick(x, y);
        }
    }

    leave() {
        this.layer.replaceChildren();
        this.spotlight.hide();
        this.banner.remove();
        document.removeEventListener('keydown', this.escape);
        this.onLeave();
    }
}
