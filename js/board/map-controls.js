/*
 * The board's frame in the HUD, as js/hud.js runs it on the game's page:
 * its size (fitDamier), the zoom and its buttons, the theatre mode (the
 * board alone on stage) and its discussions handle. Zoom, pan and theatre
 * are kept per tab and per character (window.aooStore, js/aoo-store.js),
 * under the same keys as the game's page, so both pages share them.
 */

const ZOOM_STEP = 1.25;
const ZOOM_KEY = 'hudDamierZoom';
const PAN_KEY = 'hudDamierPan';
const store = () => window.aooStore;

const phone = () => matchMedia('(max-width: 1023px)').matches && matchMedia('(pointer: coarse)').matches;

/**
 * Mounts the frame's controls around `svg`, in `frame` (#game-map), the
 * buttons in `hud`. Returns `recenter()`, for after a step: the
 * character's new cell is the centre again.
 */
export function mountMapControls(svg, frame, hud) {
    let zoom = Number(store()?.get(ZOOM_KEY)) || 1;

    /* Zoom 1 fits the whole board, so the cap grows with the board: a
     * 13-cell board gets 2.5 plus two steps, a bigger one proportionally */
    const maxZoom = () => {
        const cells = svg.viewBox.baseVal.width / 50 || 13;
        return 2.5 * ZOOM_STEP * ZOOM_STEP * Math.max(1, cells / 13);
    };

    function center(pan = { dx: 0, dy: 0 }) {
        frame.scrollLeft = (frame.scrollWidth - frame.clientWidth) / 2 + pan.dx;
        frame.scrollTop = (frame.scrollHeight - frame.clientHeight) / 2 + pan.dy;
    }

    function fit() {
        const theater = hud.classList.contains('hud--theater') && !matchMedia('(max-width: 1023px)').matches;
        if (phone() && zoom <= 1) {
            svg.style.width = '';
            svg.style.height = '';
            svg.style.maxWidth = frame.clientHeight < frame.clientWidth ? `${Math.max(120, frame.clientHeight - 2)}px` : '';
            frame.style.width = '';
            return;
        }
        /* The whole frame's height, the width following the square board;
         * in theatre the board's column sizes itself, the height is the only
         * steady reference */
        const fitted = Math.max(120, (theater ? frame.clientHeight : Math.min(frame.clientWidth, frame.clientHeight)) - 2);
        frame.style.width = theater ? `${fitted}px` : '';
        svg.style.width = `${fitted * zoom}px`;
        svg.style.height = `${fitted * zoom}px`;
        svg.style.maxWidth = 'none';
    }

    const zoomIn = button('hud-zoom-in', 'Zoomer', '+');
    const zoomOut = button('hud-zoom-out', 'Dézoomer', '-');
    function setZoom(value) {
        zoom = Math.min(maxZoom(), Math.max(1, value));
        store()?.set(ZOOM_KEY, String(zoom));
        fit();
        center();
        zoomOut.disabled = zoom <= 1;
        zoomIn.disabled = zoom >= maxZoom();
    }
    zoomIn.addEventListener('click', () => setZoom(zoom * ZOOM_STEP));
    zoomOut.addEventListener('click', () => setZoom(zoom / ZOOM_STEP));

    const theaterButton = button('hud-theater-btn', 'Mode théâtre : le plateau seul en scène', '⛶');
    function setTheater(on) {
        hud.classList.toggle('hud--theater', on);
        theaterButton.title = on ? 'Quitter le mode théâtre' : 'Mode théâtre : le plateau seul en scène';
        store()?.set('hudTheater', on ? '1' : '0');
        fit();
        center();
    }
    theaterButton.addEventListener('click', () => setTheater(!hud.classList.contains('hud--theater')));

    // In theatre one still looks at what people say: the discussions open and close
    const chatButton = button('hud-theater-chat-btn', 'Discussions', '');
    chatButton.innerHTML = '<span class="ra ra-speech-bubbles"></span>';
    chatButton.addEventListener('click', () => {
        const on = !hud.classList.contains('hud--theater-chat');
        hud.classList.toggle('hud--theater-chat', on);
        store()?.set('hudTheaterChat', on ? '1' : '0');
    });
    hud.classList.toggle('hud--theater-chat', store()?.get('hudTheaterChat') === '1');

    const controls = document.createElement('div');
    controls.id = 'hud-zoom';
    controls.append(chatButton, theaterButton, zoomIn, zoomOut);
    hud.append(controls);

    // The pan, as a shift from the centre, kept while scrolling
    let panTimer = null;
    frame.addEventListener('scroll', () => {
        clearTimeout(panTimer);
        panTimer = setTimeout(() => store()?.set(PAN_KEY, JSON.stringify({
            dx: Math.round(frame.scrollLeft - (frame.scrollWidth - frame.clientWidth) / 2),
            dy: Math.round(frame.scrollTop - (frame.scrollHeight - frame.clientHeight) / 2),
        })), 150);
    });

    new ResizeObserver(() => fit()).observe(frame);
    if (store()?.get('hudTheater') === '1') {
        setTheater(true);
    }
    setZoom(zoom);
    try {
        center(JSON.parse(store()?.get(PAN_KEY) ?? 'null') ?? undefined);
    } catch {
        center();
    }

    return {
        recenter() {
            store()?.remove(PAN_KEY);
            center();
        },
        refit() {
            setZoom(zoom);
        },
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
