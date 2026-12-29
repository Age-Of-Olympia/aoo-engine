/*
 * The board's frame in the HUD, as js/hud.js runs it on the game's page:
 * its size (fitDamier), the zoom and its buttons, the theatre mode (the
 * board alone on stage) and its discussions handle. Zoom, pan and theatre
 * are kept per tab and per character (window.aooStore, js/aoo-store.js),
 * under the same keys as the game's page, so both pages share them.
 */

import { postForm } from './api.js';
import { settings as store } from './page-state.js';
import { mountMinimap } from './minimap.js';

const ZOOM_STEP = 1.25;
const ZOOM_KEY = 'hudDamierZoom';
const PAN_KEY = 'hudDamierPan';

const phone = () => matchMedia('(max-width: 1023px)').matches && matchMedia('(pointer: coarse)').matches;

/** The board's frame: its size, zoom, theatre mode and pan. */
class BoardFrame {
    constructor(svg, frame, hud) {
        this.svg = svg;
        this.frame = frame;
        this.hud = hud;
        this.zoom = Number(store()?.get(ZOOM_KEY)) || 1;
        this.zoomIn = button('hud-zoom-in', 'Zoomer', '+');
        this.zoomOut = button('hud-zoom-out', 'Dézoomer', '-');
        this.theaterButton = button('hud-theater-btn', 'Mode théâtre : le plateau seul en scène', '⛶');
    }

    /* Zoom 1 fits the whole board, so the cap grows with the board: a
     * 13-cell board gets 2.5 plus two steps, a bigger one proportionally */
    maxZoom() {
        const cells = this.svg.viewBox.baseVal.width / 50 || 13;
        return 2.5 * ZOOM_STEP * ZOOM_STEP * Math.max(1, cells / 13);
    }

    center(pan = { dx: 0, dy: 0 }) {
        const { frame } = this;
        frame.scrollLeft = (frame.scrollWidth - frame.clientWidth) / 2 + pan.dx;
        frame.scrollTop = (frame.scrollHeight - frame.clientHeight) / 2 + pan.dy;
    }

    /* On a phone at zoom 1, the board's natural size (capped at the frame's
     * height when that is shorter); elsewhere the whole frame's height, the
     * width following the square board. In theatre the board's column sizes
     * itself: the height is the only steady reference */
    fit() {
        const { svg, frame } = this;
        if (phone() && this.zoom <= 1) {
            svg.style.width = '';
            svg.style.height = '';
            svg.style.maxWidth = frame.clientHeight < frame.clientWidth ? `${Math.max(120, frame.clientHeight - 2)}px` : '';
            frame.style.width = '';
            return;
        }
        const theater = this.hud.classList.contains('hud--theater') && !matchMedia('(max-width: 1023px)').matches;
        const fitted = Math.max(120, (theater ? frame.clientHeight : Math.min(frame.clientWidth, frame.clientHeight)) - 2);
        frame.style.width = theater ? `${fitted}px` : '';
        svg.style.width = `${fitted * this.zoom}px`;
        svg.style.height = `${fitted * this.zoom}px`;
        svg.style.maxWidth = 'none';
    }

    setZoom(value) {
        this.zoom = Math.min(this.maxZoom(), Math.max(1, value));
        store()?.set(ZOOM_KEY, String(this.zoom));
        this.fit();
        this.center();
        // The tilted view follows the same zoom (projection.js)
        document.dispatchEvent(new CustomEvent('board:zoomed'));
        this.zoomOut.disabled = this.zoom <= 1;
        this.zoomIn.disabled = this.zoom >= this.maxZoom();
    }

    setTheater(on) {
        this.hud.classList.toggle('hud--theater', on);
        this.theaterButton.title = on ? 'Quitter le mode théâtre' : 'Mode théâtre : le plateau seul en scène';
        store()?.set('hudTheater', on ? '1' : '0');
        this.fit();
        this.center();
    }

    // The pan, as a shift from the centre, kept while scrolling
    savePan() {
        const { frame } = this;
        store()?.set(PAN_KEY, JSON.stringify({
            dx: Math.round(frame.scrollLeft - (frame.scrollWidth - frame.clientWidth) / 2),
            dy: Math.round(frame.scrollTop - (frame.scrollHeight - frame.clientHeight) / 2),
        }));
    }

    // Undefined: none, the centre
    savedPan() {
        try {
            return JSON.parse(store()?.get(PAN_KEY) ?? 'null') ?? undefined;
        } catch {
            return undefined;
        }
    }
}

// In theatre one still looks at what people say: the discussions open and close
function chatHandle(hud) {
    const chat = button('hud-theater-chat-btn', 'Discussions', '');
    chat.append(Object.assign(document.createElement('span'), { className: 'ra ra-speech-bubbles' }));
    chat.addEventListener('click', () => {
        const on = !hud.classList.contains('hud--theater-chat');
        hud.classList.toggle('hud--theater-chat', on);
        store()?.set('hudTheaterChat', on ? '1' : '0');
    });
    hud.classList.toggle('hud--theater-chat', store()?.get('hudTheaterChat') === '1');
    return chat;
}

/**
 * Mounts the frame's controls around `svg`, in `frame` (#game-map), the
 * buttons in `hud`. Returns recenter() (after a step: the character's new
 * cell is the centre again), refit() (after the board is drawn) and the
 * zoom for two-finger gestures.
 */
export function mountMapControls(svg, frame, hud) {
    const board = new BoardFrame(svg, frame, hud);
    board.zoomIn.addEventListener('click', () => board.setZoom(board.zoom * ZOOM_STEP));
    board.zoomOut.addEventListener('click', () => board.setZoom(board.zoom / ZOOM_STEP));
    board.theaterButton.addEventListener('click', () => board.setTheater(!hud.classList.contains('hud--theater')));
    const controls = document.createElement('div');
    controls.id = 'hud-zoom';
    controls.append(chatHandle(hud), board.theaterButton, board.zoomIn, board.zoomOut);
    hud.append(controls);

    const pan = board.savedPan();
    let drawn = false;
    let panTimer = null;
    frame.addEventListener('scroll', () => {
        clearTimeout(panTimer);
        // What scrolls before the board is drawn is not the player
        panTimer = setTimeout(() => drawn && board.savePan(), 150);
    });
    new ResizeObserver(() => board.fit()).observe(frame);
    // The window resized or turned: the character in the middle again
    window.addEventListener('resize', () => requestAnimationFrame(() => {
        board.fit();
        board.center();
    }));
    mountMinimap();
    mountLayers();
    if (store()?.get('hudTheater') === '1') {
        board.setTheater(true);
    }
    // The zoom's limits wait for the board's size: refit()
    board.fit();
    board.center(pan);

    return {
        recenter() {
            store()?.remove(PAN_KEY);
            board.center();
        },
        refit() {
            board.setZoom(board.zoom);
            board.center(pan);
            drawn = true;
        },
        zoom: { get: () => board.zoom, set: (value) => board.setZoom(value), step: ZOOM_STEP },
    };
}

function button(id, title, text) {
    const element = document.createElement('button');
    element.id = id;
    element.title = title;
    element.setAttribute('aria-label', title);
    element.textContent = text;
    return element;
}

/* The board's display options the new board draws itself, at once; any
 * other reloads the page, as js/hud.js hudApplyBoardOption does */
const LIVE_OPTIONS = ['hideBoardCoords', 'hideGrid', 'noMask', 'raceHint', 'raceHintMax', 'showBlockedTiles', 'hideStructureBorders', 'hideReachRadar'];
// What the board shows: the live ones, and the buildings' layer, drawn again with the page
const BOARD_OPTIONS = [...LIVE_OPTIONS, 'hideBuildingsLayer'];

/**
 * An option the server just switched (account.php), applied to the board
 * as the game's page does (js/hud.js hudApplyBoardOption): the layers
 * menu shows it, the board draws it at once or the page reloads. False
 * for an option the board does not show.
 */
export function applyBoardOption(option, on) {
    if (!BOARD_OPTIONS.includes(option)) {
        return false;
    }
    document.querySelector(`.hud-layer[data-option="${option}"]`)?.classList.toggle('hud-layer--on', on);
    if (LIVE_OPTIONS.includes(option)) {
        document.dispatchEvent(new CustomEvent('board:option', { detail: { option, on } }));
    } else {
        location.reload();
    }
    return true;
}

/* The popover grows upwards from its medallion: on a short screen it
 * keeps to the room under the top bar and scrolls (css/hud.css) */
const POP_MARGIN = 8;
const POP_MIN = 120;
function fitUnderTopBar(pop, button) {
    const ceiling = document.getElementById('hud-topbar')?.getBoundingClientRect().bottom ?? 0;
    const room = button.getBoundingClientRect().bottom - ceiling - POP_MARGIN;
    pop.style.maxHeight = `${Math.max(POP_MIN, room)}px`;
}

/**
 * The layers popover (#hud-layers): opened by its medallion, closed by a
 * click elsewhere; each entry switches its option (account.php).
 */
function mountLayers() {
    const button = document.getElementById('hud-layers-btn');
    const pop = document.getElementById('hud-layers-pop');
    if (!button || !pop) {
        return;
    }
    button.addEventListener('click', (event) => {
        event.stopPropagation();
        pop.hidden = !pop.hidden;
        if (!pop.hidden) {
            fitUnderTopBar(pop, button);
        }
    });
    document.addEventListener('click', (event) => {
        if (!event.target.closest('#hud-layers')) {
            pop.hidden = true;
        }
    });
    pop.addEventListener('click', async (event) => {
        const layer = event.target.closest('.hud-layer[data-option]');
        if (!layer) {
            return;
        }
        await postForm('account.php', { option: layer.dataset.option });
        applyBoardOption(layer.dataset.option, !layer.classList.contains('hud-layer--on'));
    });
}
