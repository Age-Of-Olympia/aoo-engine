/*
 * The tool dragged over the board: every cell crossed takes it, in one
 * change, so one undo takes it all back. Shift makes a rectangle instead
 * (zone.js).
 */

import { cellAt } from '../board/svg.js';

/* The cells from one to the other, the first left out: a quick pointer skips some */
function between([x1, y1], [x2, y2]) {
    const steps = Math.max(Math.abs(x2 - x1), Math.abs(y2 - y1));
    return Array.from({ length: steps }, (_, i) => [
        Math.round(x1 + (x2 - x1) * (i + 1) / steps),
        Math.round(y1 + (y2 - y1) * (i + 1) / steps),
    ]);
}

export class Trail {
    /** `paint` takes the cells crossed, two at least; a single one is a click. */
    constructor(canvas, palette, paint) {
        this.canvas = canvas;
        this.palette = palette;
        this.paint = paint;
        this.cells = null;
        this.dragged = false;
        this.away = false;
        canvas.addLayer(() => (this.cells?.length > 1 ? this.cells.flatMap((cell) => palette.preview(cell)) : []));
        canvas.svg.addEventListener('mousedown', (event) => this.start(event));
        document.addEventListener('mousemove', (event) => this.move(event));
        document.addEventListener('mouseup', () => this.end());
        // Before the palette's: the stroke is dropped, the tool stays in hand
        document.addEventListener('keydown', (event) => event.key === 'Escape' && this.drop(event), { capture: true });
    }

    start(event) {
        this.dragged = false;
        if (event.button === 0 && !event.shiftKey && this.palette.drags) {
            event.preventDefault();
            // A setting just typed lets the keyboard go: the arrows are the board's
            document.activeElement?.blur();
            this.last = cellAt(this.canvas.svg, event);
            this.cells = [this.last];
            this.away = false;
        }
    }

    move(event) {
        if (!this.cells) {
            return;
        }
        if (!this.canvas.svg.contains(event.target)) {
            this.away = true;
            return;
        }
        const cell = cellAt(this.canvas.svg, event);
        // Back on the board elsewhere: what lies between was not crossed
        const crossed = this.away ? [cell] : between(this.last, cell);
        this.away = false;
        this.last = cell;
        const added = crossed
            .filter(([x, y]) => !this.cells.some((known) => known[0] === x && known[1] === y));
        if (added.length) {
            this.cells.push(...added);
            this.dragged = true;
            this.canvas.drawLayers();
        }
    }

    end() {
        const cells = this.cells;
        this.cells = null;
        if (cells?.length > 1) {
            this.paint(cells);
        }
    }

    drop(event) {
        if (this.cells) {
            event.stopImmediatePropagation();
            this.cells = null;
            // Letting the button go paints nothing
            this.dragged = true;
            this.canvas.drawLayers();
        }
    }

    /** Whether the click just made ends a drag: it paints nothing on its own. */
    endsDrag() {
        return this.dragged;
    }
}
