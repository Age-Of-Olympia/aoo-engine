/*
 * The tool applied to a rectangle of cells: its corners typed, picked in
 * the right-click menu, or dragged on the board with Shift.
 */

import { confirm, tell } from '../board/dialog.js';
import { cellAt, cellPath, node } from '../board/svg.js';

const FIELDS = { beginX: 'zone-params-begin-x', beginY: 'zone-params-begin-y', endX: 'zone-params-end-x', endY: 'zone-params-end-y' };
// Up to there a zone is applied without a question: « Annuler » takes it back whole
const UNASKED_CELLS = 50;
const field = (name) => document.getElementById(FIELDS[name]);

export class Zone {
    /** `paint` takes the rectangle's corners. */
    constructor(canvas, palette, paint) {
        this.canvas = canvas;
        this.palette = palette;
        this.paint = paint;
        this.drag = null;
        this.applying = false;
        this.dragged = false;
        canvas.addLayer(() => this.highlight());
        canvas.svg.addEventListener('mousedown', (event) => this.start(event));
        document.addEventListener('mousemove', (event) => this.move(event));
        document.addEventListener('mouseup', () => this.end());
        // Before the palette's: the zone is dropped, the tool stays in hand
        document.addEventListener('keydown', (event) => event.key === 'Escape' && this.drop(event), { capture: true });
        document.getElementById('zone-apply').addEventListener('click', () => this.apply());
    }

    begin([x, y]) {
        [field('beginX').value, field('beginY').value] = [x, y];
    }

    finish([x, y]) {
        [field('endX').value, field('endY').value] = [x, y];
    }

    start(event) {
        this.dragged = false;
        if (event.shiftKey && event.button === 0) {
            event.preventDefault();
            document.activeElement?.blur();
            const cell = cellAt(this.canvas.svg, event);
            this.drag = [cell, cell];
            this.canvas.drawLayers();
        }
    }

    move(event) {
        if (this.drag && !this.applying && this.canvas.svg.contains(event.target)) {
            this.drag[1] = cellAt(this.canvas.svg, event);
            this.canvas.drawLayers();
        }
    }

    async end() {
        // The zone stays lit while the question is asked; the click that answers it ends no drag
        if (!this.drag || this.applying) {
            return;
        }
        this.begin(this.drag[0]);
        this.finish(this.drag[1]);
        this.dragged = true;
        this.applying = true;
        try {
            await this.apply();
        } finally {
            this.applying = false;
            this.drag = null;
            this.canvas.drawLayers();
        }
    }

    drop(event) {
        if (this.drag && !this.applying) {
            event.stopImmediatePropagation();
            this.drag = null;
            this.dragged = true;
            this.canvas.drawLayers();
        }
    }

    /** Whether the click just made ends a drag: it paints nothing on its own. */
    endsDrag() {
        return this.dragged;
    }

    highlight() {
        if (!this.drag) {
            return [];
        }
        const [[x1, y1], [x2, y2]] = this.drag;
        let d = '';
        for (let x = Math.min(x1, x2); x <= Math.max(x1, x2); x++) {
            for (let y = Math.min(y1, y2); y <= Math.max(y1, y2); y++) {
                d += cellPath(x, y);
            }
        }
        return [node('path', { class: 'zone-pick', d })];
    }

    async apply() {
        if (!this.palette.tool) {
            await tell("Choisissez d'abord un outil dans la palette, puis appliquez-le à la zone.");
            return;
        }
        const zone = Object.fromEntries(Object.keys(FIELDS).map((name) => [name, field(name).value.trim()]));
        if (!Object.values(zone).every((value) => /^-?\d+$/.test(value))) {
            await tell('Indiquez les quatre coordonnées en nombres entiers.');
            return;
        }
        const cells = (Math.abs(zone.endX - zone.beginX) + 1) * (Math.abs(zone.endY - zone.beginY) + 1);
        // The eraser's question comes from the server, which knows what it would take
        const asked = this.palette.type === 'biome_brush' || (this.palette.type !== 'eraser' && cells > UNASKED_CELLS);
        if (!asked || await confirm(`Appliquer « ${this.palette.tool.title} » à ${cells} case${cells > 1 ? 's' : ''} ?`)) {
            await this.paint({ from: [zone.beginX, zone.beginY], to: [zone.endX, zone.endY] });
        }
    }
}
