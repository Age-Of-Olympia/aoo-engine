/*
 * The tool applied to a rectangle of cells: its corners typed, picked in
 * the right-click menu, or dragged on the board with Shift.
 */

import { confirm, tell } from '../board/dialog.js';
import { cellAt, cellPath, node } from '../board/svg.js';

const FIELDS = { beginX: 'zone-params-begin-x', beginY: 'zone-params-begin-y', endX: 'zone-params-end-x', endY: 'zone-params-end-y' };
const field = (name) => document.getElementById(FIELDS[name]);

export class Zone {
    constructor(canvas, palette) {
        this.canvas = canvas;
        this.palette = palette;
        this.drag = null;
        this.applying = false;
        this.dragged = false;
        canvas.addLayer(() => this.highlight());
        canvas.svg.addEventListener('mousedown', (event) => this.start(event));
        document.addEventListener('mousemove', (event) => this.move(event));
        document.addEventListener('mouseup', () => this.end());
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
        const stroke = this.palette.stroke();
        const cells = (Math.abs(zone.endX - zone.beginX) + 1) * (Math.abs(zone.endY - zone.beginY) + 1);
        // Many cells change at once: their number first, a warning for the eraser
        const question = stroke.type === 'eraser'
            ? `Vider entièrement ${cells} case(s) (sol, éléments, matières, plantes, routes…) ?`
            : `Appliquer « ${stroke.src} » à ${cells} case(s) ?`;
        if (await confirm(question)) {
            await this.canvas.change('paint', { ...stroke, from: [zone.beginX, zone.beginY], to: [zone.endX, zone.endY] });
        }
    }
}
