/*
 * The palette: the tool chosen, what it sends for a cell, its angle, and
 * what is about to be placed following the pointer. A tool stays chosen
 * until Escape, a second click on it or a click in the palette's empty
 * space.
 */

import { element } from '../board/dom.js';
import { TILE, cellLeft, cellPath, cellTop, node } from '../board/svg.js';

const TURNING = ['tiles', 'elements'];
// Tools that place nothing of their own on the cell
const PLACES_NOTHING = ['eraser', 'biome_brush', 'harvest_mode'];
// In the palette, what a click is meant for
const CLICKABLE = 'summary, img, input, select, textarea, button, label, a';

const fold = (text) => text.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();

/* What the tool places: an object's pieces or a building's one image
 * (data-figure), else the thumbnail */
function figureOf(tool) {
    const figure = JSON.parse(tool.dataset.figure || 'null');
    if (figure?.img) {
        return { w: figure.w, h: figure.h, pieces: [{ src: figure.img, x: 0, y: 0, w: figure.w, h: figure.h }] };
    }
    if (figure?.cells?.length) {
        return { w: figure.w, h: figure.h, pieces: figure.cells.map(({ u, x, y }) => ({ src: u, x, y, w: 1, h: 1 })) };
    }
    const src = tool.getAttribute('src') ?? tool.querySelector('img')?.getAttribute('src') ?? '';
    return { w: 1, h: 1, pieces: [{ src, x: 0, y: 0, w: 1, h: 1 }] };
}

export class Palette {
    /** `onChange` is told when another tool, or none, is chosen. */
    constructor(board, onChange) {
        this.tool = null;
        this.rotation = 0;
        this.onChange = onChange;
        this.cursor = document.body.appendChild(element('div', 'custom-cursor'));
        this.cursor.hidden = true;
        for (const image of document.querySelectorAll('.map:not([title])')) {
            image.title = image.dataset.name ?? '';
        }
        document.addEventListener('click', (event) => this.click(event));
        document.addEventListener('mousemove', (event) => this.follow(event));
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && !document.querySelector('dialog[open]')) {
                this.choose(null);
            }
        });
        board.addEventListener('wheel', (event) => this.turn(event), { passive: false });
        document.getElementById('palette-search').addEventListener('input', (event) => search(event.target.value));
    }

    get type() {
        return this.tool?.dataset.type ?? null;
    }

    /** The tool as the server takes it. */
    stroke() {
        const { type, name, element: code, params } = this.tool.dataset;
        const field = params === undefined ? null : paramsField(type);
        return {
            type,
            src: code ?? name ?? this.tool.getAttribute('src'),
            params: field?.value ?? '',
            rotation: this.rotation,
        };
    }

    click(event) {
        const tool = event.target.closest('.map');
        if (tool) {
            this.choose(tool === this.tool ? null : tool);
            this.follow(event);
        } else if (event.target.closest('.tool-sidebar') && !event.target.closest(CLICKABLE)) {
            this.choose(null);
        }
    }

    /** What the tool will do on a cell, shown while the server is asked: SVG nodes. */
    preview([x, y]) {
        if (PLACES_NOTHING.includes(this.type)) {
            return [node('path', { class: 'zone-pick', d: cellPath(x, y) })];
        }
        const [left, top] = [cellLeft(x), cellTop(y)];
        return figureOf(this.tool).pieces.filter((piece) => piece.src).map((piece) => node('image', {
            href: piece.src, x: left + piece.x * TILE, y: top + piece.y * TILE, width: piece.w * TILE, height: piece.h * TILE,
            preserveAspectRatio: 'none', transform: `rotate(${this.rotation} ${left + TILE / 2} ${top + TILE / 2})`,
        }));
    }

    choose(tool) {
        this.tool?.classList.remove('selected');
        this.tool = tool;
        this.rotation = 0;
        tool?.classList.add('selected');
        if (tool) {
            offerParams(tool);
        }
        this.drawCursor();
        this.onChange(this.type);
    }

    drawCursor() {
        this.cursor.hidden = this.tool === null;
        if (this.tool === null) {
            return;
        }
        const { w, h, pieces } = figureOf(this.tool);
        Object.assign(this.cursor.style, { width: `${w * TILE}px`, height: `${h * TILE}px`, transform: '' });
        this.cursor.classList.toggle('custom-cursor--object', w * h > 1 || pieces.length > 1);
        this.cursor.replaceChildren(...pieces.map((piece) => {
            const image = Object.assign(new Image(), { src: piece.src, alt: '' });
            image.style.cssText = `position:absolute;left:${piece.x * TILE}px;top:${piece.y * TILE}px;width:${piece.w * TILE}px;height:${piece.h * TILE}px`;
            return image;
        }));
    }

    follow(event) {
        this.cursor.style.left = `${event.pageX - TILE / 2}px`;
        this.cursor.style.top = `${event.pageY - TILE / 2}px`;
    }

    /* The wheel over the board turns a ground or an element by a quarter
     * before it is placed; Ctrl + wheel stays the zoom */
    turn(event) {
        if (event.ctrlKey || !TURNING.includes(this.type)) {
            return;
        }
        event.preventDefault();
        this.rotation = (this.rotation + (event.deltaY > 0 ? 90 : 270)) % 360;
        this.cursor.style.transform = `rotate(${this.rotation}deg)`;
    }
}

const paramsField = (type) => document.getElementById(`${type}-params`);

/* The tool's default setting, unless one was typed; on a phone the focus would scroll the page away */
function offerParams(tool) {
    const field = paramsField(tool.dataset.type);
    if (!field || !tool.dataset.params) {
        return;
    }
    field.value ||= tool.dataset.params;
    if (window.innerWidth > 768) {
        field.focus();
        field.select?.();
    }
}

/* The thumbnails whose name holds every word typed, accents aside; the
 * sections with a match open, the others hide, all as before once empty */
function search(query) {
    const words = fold(query).split(/[\s_-]+/).filter(Boolean);
    const sidebar = document.querySelector('.tool-sidebar');
    let shown = 0;
    for (const image of sidebar.querySelectorAll('img.map')) {
        const name = fold([image.dataset.name, image.dataset.element, image.title].join(' ').replaceAll('_', ' '));
        const match = words.every((word) => name.includes(word));
        image.classList.toggle('palette-hidden', !match);
        shown += match ? 1 : 0;
    }
    for (const section of sidebar.querySelectorAll('details')) {
        section.dataset.openBefore ??= section.open ? '1' : '';
        const matches = section.querySelector('img.map:not(.palette-hidden)') !== null;
        section.classList.toggle('palette-hidden', words.length > 0 && !matches);
        section.open = words.length ? matches : section.dataset.openBefore === '1';
        if (!words.length) {
            delete section.dataset.openBefore;
        }
    }
    document.getElementById('palette-search-empty').hidden = !words.length || shown > 0;
}
