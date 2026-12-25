/*
 * The palette: the tool chosen, what it sends for a cell, its angle, the
 * last ones used, and what is about to be placed following the pointer. A
 * tool stays chosen until Escape, a second click on it or a click in the
 * palette's empty space.
 */

import { element } from '../board/dom.js';
import { TYPED_IN, covered } from './keys.js';
import { TILE, cellLeft, cellPath, cellTop, node } from '../board/svg.js';

const TURNING = ['tiles', 'elements'];
// Tools that place nothing of their own on the cell
const PLACES_NOTHING = ['eraser', 'biome_brush', 'harvest_mode'];
// Tools that act on a click only
const CLICKS = ['infos', 'biome_outline', 'biome_brush', 'harvest_mode'];
const RECENT_SHOWN = 8;
// In the palette and around the board, what a click is meant for
const CLICKABLE = 'summary, img, input, select, textarea, button, label, a, #svg-view';
const isEmptySpace = (target) => target.closest('.tool-sidebar, #map-view-container') && !target.closest(CLICKABLE);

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

const nameOf = (tool) => tool.dataset.element ?? tool.dataset.name ?? tool.getAttribute('src');
const keyOf = (tool) => `${tool.dataset.type} ${nameOf(tool)}`;
const sections = () => [...document.querySelectorAll('.tool-sidebar details')];
const titleOf = (section) => section.querySelector('summary').textContent.trim();

export class Palette {
    /** `board`: the frame around `svg`; `onChange` is told when another tool, or none, is chosen. */
    constructor(board, svg, onChange) {
        this.svg = svg;
        this.tool = null;
        this.rotation = 0;
        // The settings typed for each tool, by its key
        this.settings = new Map();
        this.recent = [];
        this.onChange = onChange;
        this.cursor = document.body.appendChild(element('div', 'custom-cursor'));
        this.cursor.hidden = true;
        for (const tool of document.querySelectorAll('.map')) {
            tool.title ||= tool.dataset.name ?? '';
            Object.assign(tool, { tabIndex: 0, role: 'button', ariaPressed: 'false', ariaLabel: tool.title });
        }
        this.pressed = document.body;
        document.addEventListener('mousedown', ({ target }) => { this.pressed = target; });
        document.addEventListener('click', (event) => this.click(event));
        document.addEventListener('mousemove', (event) => this.follow(event));
        document.addEventListener('keydown', (event) => {
            if (covered()) {
                return;
            }
            if (event.key === 'Escape') {
                this.choose(null);
            } else if (['Enter', ' '].includes(event.key) && event.target.matches('.map')) {
                event.preventDefault();
                event.target.click();
            } else if (event.key.toLowerCase() === 'r' && !event.ctrlKey && !event.metaKey && !event.target.closest(TYPED_IN)) {
                this.rotate(90);
            }
        });
        board.addEventListener('wheel', (event) => this.turn(event), { passive: false });
        document.getElementById('palette-search').addEventListener('input', (event) => search(event.target.value));
    }

    get type() {
        return this.tool?.dataset.type ?? null;
    }

    /** Whether a drag applies it to every cell crossed; a figure of several cells is placed one at a time. */
    get drags() {
        const { w, h } = this.tool ? figureOf(this.tool) : { w: 0, h: 0 };
        return w * h === 1 && !CLICKS.includes(this.type);
    }

    /** The tool as the server takes it. */
    stroke() {
        return {
            type: this.type,
            src: nameOf(this.tool),
            params: this.tool.dataset.params === undefined ? '' : fieldValue(paramsField(this.type)),
            rotation: this.rotation,
        };
    }

    click(event) {
        const tool = event.target.closest('.map');
        if (tool) {
            this.choose(tool === this.tool ? null : tool);
            this.follow(event);
        } else if (isEmptySpace(event.target) && isEmptySpace(this.pressed)) {
            // Pressed there too: a stroke that ends off the board keeps the tool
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
        if (this.tool) {
            this.settings.set(keyOf(this.tool), fieldValue(paramsField(this.type)));
            this.tool.classList.remove('selected');
            this.tool.ariaPressed = 'false';
        }
        this.tool = tool;
        this.rotation = 0;
        if (tool) {
            tool.classList.add('selected');
            tool.ariaPressed = 'true';
            offerParams(tool, this.settings.get(keyOf(tool)) ?? '');
            this.remember(tool);
        }
        this.drawCursor();
        this.tell();
        this.onChange(this.type);
    }

    /* The tools always in view have no need of it */
    remember(tool) {
        if (!tool.closest('.palette-tools') && !this.recent.includes(tool)) {
            this.recent = [tool, ...this.recent].slice(0, RECENT_SHOWN);
        }
        this.showRecent();
    }

    showRecent() {
        document.getElementById('palette-recent').replaceChildren(...this.recent.map((tool) => {
            const button = element('button', tool === this.tool ? 'selected' : '');
            Object.assign(button, { type: 'button', title: tool.title });
            button.append(Object.assign(new Image(), { src: figureOf(tool).pieces[0].src, alt: tool.title }));
            button.addEventListener('click', () => this.choose(tool === this.tool ? null : tool));
            return button;
        }));
    }

    /* The tool in hand, in words */
    tell() {
        document.getElementById('palette-tool').textContent = this.tool
            ? `Outil : ${this.tool.title}${this.rotation ? `, tourné de ${this.rotation}°` : ''}`
            : 'Aucun outil : un clic centre la vue sur la case';
        this.showRecent();
    }

    /** What to find again after the page loads: the tool, its angle, the settings, the last tools, the sections and the search. */
    state() {
        const chosen = this.tool && keyOf(this.tool);
        if (chosen) {
            this.settings.set(chosen, fieldValue(paramsField(this.type)));
        }
        return {
            tool: chosen,
            rotation: this.rotation,
            settings: [...this.settings],
            recent: this.recent.map(keyOf),
            search: document.getElementById('palette-search').value,
            open: sections().filter((section) => section.dataset.openBefore === undefined ? section.open : section.dataset.openBefore === '1').map(titleOf),
            scroll: document.querySelector('.tool-sidebar').scrollTop,
        };
    }

    /* A tool this plan does not offer is let go */
    restore({ tool, rotation, settings, recent, search: query, open, scroll }) {
        const tools = new Map([...document.querySelectorAll('.map')].map((offered) => [keyOf(offered), offered]));
        for (const section of sections()) {
            section.open = open.includes(titleOf(section));
        }
        document.getElementById('palette-search').value = query;
        search(query);
        this.settings = new Map(settings);
        this.recent = recent.map((key) => tools.get(key)).filter(Boolean);
        if (tools.has(tool)) {
            this.choose(tools.get(tool));
            document.activeElement?.blur();
            this.rotate(rotation);
        }
        document.querySelector('.tool-sidebar').scrollTop = scroll;
        this.showRecent();
    }

    drawCursor() {
        this.cursor.hidden = this.tool === null;
        if (this.tool === null) {
            return;
        }
        const { w, h, pieces } = figureOf(this.tool);
        Object.assign(this.cursor.style, { width: `${w * TILE}px`, height: `${h * TILE}px` });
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
        this.turnCursor();
    }

    // As large as the board's cells at this zoom
    turnCursor() {
        this.cursor.style.transform = `scale(${this.svg.getScreenCTM()?.a ?? 1}) rotate(${this.rotation}deg)`;
    }

    /* The wheel over the board turns a ground or an element by a quarter
     * before it is placed, as R does; Ctrl + wheel stays the zoom */
    turn(event) {
        if (!event.ctrlKey && TURNING.includes(this.type)) {
            event.preventDefault();
            this.rotate(event.deltaY > 0 ? 90 : 270);
        }
    }

    rotate(angle) {
        if (TURNING.includes(this.type)) {
            this.rotation = (this.rotation + angle) % 360;
            this.turnCursor();
            this.tell();
        }
    }
}

const paramsField = (type) => document.getElementById(`${type}-params`);
const fieldValue = (field) => (field?.type === 'checkbox' && !field.checked ? '' : field?.value.trim() ?? '');

/* A field whose setting belongs to each tool (data-own) shows what was typed
 * for this one, else an example; the others keep theirs from one tool to the
 * next. On a phone the focus would scroll the page away. */
function offerParams(tool, typed) {
    const field = paramsField(tool.dataset.type);
    if (field?.dataset.own === undefined) {
        return;
    }
    const takesOne = tool.dataset.params !== undefined;
    Object.assign(field, { value: takesOne ? typed : '', disabled: !takesOne, placeholder: tool.dataset.hint ?? 'Sans paramètre' });
    if (takesOne && window.innerWidth > 768) {
        field.focus();
        field.select();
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
