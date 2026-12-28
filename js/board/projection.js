/*
 * The projection view (module « Niveaux : vue en projection »), as
 * js/level-projection.js runs it on the game's page: the board tilts and
 * the levels below the viewer stack under it like floors, the levels above
 * over it, every level keeping its size. Orthographic: the stage is scaled,
 * tilted 58°, turned, and the levels spread apart; the player sets the gap
 * and the turn. Each level is a plane cut to the viewer's sight, framed
 * and numbered: the levels below drawn as on the board (below.js) without
 * shrinking, the levels above only by the edge of their ground, the rest
 * under a mist (LowerLevelView::above), the viewer's board as the top
 * plane. The projection is a view only: no click reaches the board while
 * it is on.
 */

import { LEVEL_SCALE, drawLevel, levelFilters } from './below.js';
import { tell } from './dialog.js';
import { drawEntities, drawPlaced } from './layers.js';
import { endLoops } from './motion.js';
import { cellPath, node, sightBox } from './svg.js';

const KEY = 'aooLevelProjection';
const TILT = 58;
const SCALE = 0.6;
// The planes' transition to flat, as css/hud.css .level-plane-wrap
const FOLD_MS = 900;
/* The inside of a level above, and the base under its edge */
const ABOVE_MIST = '#a8b3c2';
const GROUND_BASE = '#6f7f90';

/* The dotted frame and the level's number, as LowerLevelView::frame() draws
 * them on the planes below, here in the board's world units */
function frame([left, top, w, h], level) {
    const k = w / 1050;
    const group = node('g', { class: 'level-plane-frame', 'pointer-events': 'none' });
    const box = { x: left + 3 * k, y: top + 3 * k, width: w - 6 * k, height: h - 6 * k, fill: 'none' };
    // A dark outline under the light dashes: readable on light floors too
    group.append(node('rect', { stroke: '#2b3440', 'stroke-opacity': '.5', 'stroke-width': 9 * k, ...box }));
    group.append(node('rect', { stroke: '#c9d6e2', 'stroke-opacity': '.9', 'stroke-width': 5 * k, 'stroke-dasharray': `${22 * k} ${14 * k}`, ...box }));
    const tag = node('text', { x: (left + w * 0.025).toFixed(1), y: (top + w * 0.08).toFixed(1), class: 'level-plane-tag' });
    tag.style.fontSize = `${(w * 0.06).toFixed(1)}px`;
    tag.style.strokeWidth = `${(w * 0.012).toFixed(1)}px`;
    tag.textContent = `z ${level}`;
    group.append(tag);
    return group;
}

/** A plane: one SVG over the viewer's sight, with its own defs. */
function planeSvg(sight, depth) {
    const svg = node('svg', { class: 'level-plane', viewBox: sightBox(sight).join(' '), 'pointer-events': 'none' });
    svg.dataset.depth = depth;
    const defs = node('defs');
    svg.append(defs);
    return { svg, defs };
}

/** A level below, flat, cut to the viewer's sight. */
function belowPlane(level, viewer) {
    const depth = viewer.z - level.sight.z;
    const { svg, defs } = planeSvg(viewer, depth);
    svg.append(...drawLevel(level, depth, levelFilters(defs, `proj-${level.sight.z}`)), frame(sightBox(viewer), level.sight.z));
    return svg;
}

/**
 * A level above: the edge of its ground drawn plainly, the rest under an
 * opaque mist. The server tells no more than that (BoardReader::above):
 * one sees where the level is, not what is on it.
 */
function abovePlane(level, viewer) {
    const edge = new Set(level.placed.filter((cell) => cell.layer === 'ground' || cell.layer === 'material').map((cell) => `${cell.x},${cell.y}`));
    const shape = (cells) => cells.map(([x, y]) => cellPath(x, y)).join('');
    const { svg, defs } = planeSvg(viewer, viewer.z - level.sight.z);
    svg.append(
        node('path', { d: shape(level.mist), fill: ABOVE_MIST }),
        node('path', { d: shape([...edge].map((key) => key.split(','))), fill: GROUND_BASE }),
        drawPlaced(level.placed, defs, `proj-above-${level.sight.z}`),
        drawEntities(level.entities),
        frame(sightBox(viewer), level.sight.z),
    );
    return svg;
}

/**
 * The weather tilted: its plane just above the board, cut to the viewer's
 * floor when there are levels below. An SVG foreignObject is not drawn in
 * a 3D-turned plane, so its HTML moves into a plane of its own, scaled
 * from the board's units to the plane (fitWeather); `back()` returns it.
 */
function weatherPlane(svg, box) {
    const object = svg.querySelector('.board-weather');
    // Drawn in plain SVG (motion.js plainWeather), it tilts with the board
    if (object?.localName !== 'foreignObject') {
        return null;
    }
    const layer = object.firstElementChild;
    const plane = wrap(layer, 0.4);
    plane.classList.add('level-projection-weather');
    Object.assign(layer.style, { position: 'absolute', left: '0', top: '0', transformOrigin: '0 0' });
    const floor = svg.querySelector('#board-floor path');
    if (floor) {
        const cut = `<svg xmlns="http://www.w3.org/2000/svg" viewBox="${box.join(' ')}" preserveAspectRatio="none"><path d="${floor.getAttribute('d')}" fill="#fff"/></svg>`;
        plane.style.maskImage = plane.style.webkitMaskImage = `url("data:image/svg+xml,${encodeURIComponent(cut)}")`;
    }
    return {
        plane,
        fit: (side) => { layer.style.transform = `scale(${side / box[2]})`; },
        back: () => {
            Object.assign(layer.style, { position: 'relative', left: '', top: '', transform: '', transformOrigin: '' });
            object.append(layer);
        },
    };
}

function wrap(child, k) {
    const div = document.createElement('div');
    div.className = 'level-plane-wrap';
    div.dataset.k = k;
    div.append(child);
    return div;
}

/** The plane corner facing the viewer for a turn: the one the turn brings closest to the bottom. */
function facingCorner(rot) {
    const corners = [[1, 1], [0, 1], [0, 0], [1, 0]];
    const distance = (angle) => {
        const d = Math.abs((((angle + rot) % 360) + 360) % 360 - 90);
        return Math.min(d, 360 - d);
    };
    const angles = [45, 135, 225, 315];
    return corners[angles.indexOf(angles.reduce((best, angle) => (distance(angle) < distance(best) ? angle : best)))];
}

/**
 * The planes of a board's levels, as wrapped layers in painting order:
 * the levels below (deepest first) and those above (nearest first), with
 * how deep and high the stack goes.
 */
function levelPlanes(board) {
    const viewer = board.sight;
    const below = [...board.below].sort((a, b) => a.sight.z - b.sight.z);
    const above = board.above.map((level) => abovePlane(level, viewer))
        .map((plane) => wrap(plane, -Number(plane.dataset.depth)));
    return {
        below: below.map((level) => wrap(belowPlane(level, viewer), -(viewer.z - level.sight.z))),
        above,
        deepest: below.length ? viewer.z - below[0].sight.z : 0,
        highest: Math.max(0, ...above.map((plane) => Number(plane.dataset.k))),
    };
}

/** The projection's state and moves: tilt, fold back, follow a step. */
class Projection {
    constructor(svg, frame, zoom) {
        this.svg = svg;
        this.frame = frame;
        this.zoom = () => Math.max(1, zoom());
        this.state = { on: false, gap: 150, rot: 45 };
        try {
            Object.assign(this.state, JSON.parse(localStorage.getItem(KEY) || '{}'));
        } catch {
            // A broken saved state falls back to the defaults
        }
        this.built = null;
        this.folding = null;
        this.board = null;
        this.quick = null;
    }

    save() {
        localStorage.setItem(KEY, JSON.stringify(this.state));
    }

    /* Flat: the stage as the board lies on the page, every level on it, the
     * levels above faded out; the CSS transitions carry it to the tilt and back */
    flatten() {
        const { view, stage, flat: known } = this.built;
        const side = view.clientWidth;
        const flat = known ?? { x: 0, y: 0, size: side };
        const s = flat.size / side;
        view.style.height = `${this.frame.clientHeight}px`;
        this.built.weather?.fit(side);
        const pose = (scale) => `translate3d(${flat.x + flat.size / 2 - side / 2}px,${flat.y + flat.size / 2 - side / 2}px,0px) scale3d(${scale},${scale},${scale}) rotateX(0deg) rotateZ(0deg)`;
        for (const plane of stage.children) {
            /* A level below lies as the flat board shows it, shrunk by its
             * depth about the character (below.js): the tilt starts from there */
            const depth = Math.max(0, -Number(plane.dataset.k));
            plane.style.transform = `${pose(s * LEVEL_SCALE ** depth)} translateZ(0px)`;
            if (Number(plane.dataset.k) >= 1) {
                plane.style.opacity = '0';
            }
        }
    }

    /* The tilted stack: the artifact's scale, smaller when the unzoomed
     * stack would not fit the frame's height. No 3D scene: each plane
     * carries the whole tilt and its own height, painted as flat layers in
     * page order. recenter: the frame scrolls back to the middle */
    layout(recenter = false) {
        // Folding back, the planes go flat: a resize of the frame (its scrollbars going) must not tilt them again
        if (!this.built || this.folding) {
            return;
        }
        const { view, stage, deepest, highest } = this.built;
        const w = this.frame.clientWidth * this.zoom();
        view.style.width = `${w}px`;
        this.built.weather?.fit(w);
        const lift = Math.sin(TILT * Math.PI / 180);
        const half = w * 0.707 * Math.cos(TILT * Math.PI / 180);
        const gap = this.state.gap * this.zoom();
        const [below, up] = [deepest * gap * lift, highest * gap * lift];
        const scale = Math.min(SCALE, (this.frame.clientHeight - 48) / ((2 * half + below + up) / this.zoom()));
        const height = scale * (2 * half + below + up) + 48;
        view.style.height = `${height}px`;
        const pose = `translate3d(0px,${24 + scale * (half + up) - w / 2}px,0px) scale3d(${scale},${scale},${scale}) rotateX(${TILT}deg) rotateZ(${this.state.rot}deg)`;
        for (const plane of stage.children) {
            plane.style.transform = `${pose} translateZ(${Number(plane.dataset.k) * gap}px)`;
            plane.style.opacity = '';
        }
        this.placeTags();
        if (recenter) {
            this.frame.scrollTo({ left: (w - this.frame.clientWidth) / 2, top: (height - this.frame.clientHeight) / 2, behavior: recenter === 'smooth' ? 'smooth' : 'auto' });
        }
    }

    // Each level's number on the corner of its plane that faces the viewer
    placeTags() {
        const [right, bottom] = facingCorner(this.state.rot);
        for (const tag of this.built.stage.querySelectorAll('.level-plane-tag')) {
            const box = tag.ownerSVGElement.viewBox.baseVal;
            const size = parseFloat(tag.style.fontSize) || 20;
            tag.setAttribute('x', box.x + (right ? box.width - size * 0.5 : size * 0.5));
            tag.setAttribute('y', box.y + (bottom ? box.height - size * 0.5 : size * 1.3));
            tag.setAttribute('text-anchor', right ? 'end' : 'start');
        }
    }

    /* The viewer's board as the top plane, cut to the sight: an opaque base
     * and a shadow under its floors, its frame and number. Returns what it
     * added, to take away when the board goes home */
    dressTopPlane(box, level) {
        const added = [];
        const floor = this.svg.querySelector('#board-floor path');
        const firstLayer = this.svg.querySelector('.board-placed');
        if (floor && firstLayer) {
            const shadow = floor.cloneNode();
            shadow.setAttribute('fill', '#000');
            shadow.setAttribute('opacity', '0.45');
            shadow.setAttribute('transform', 'translate(10 14)');
            shadow.setAttribute('class', 'level-projection-shadow');
            const base = floor.cloneNode();
            base.setAttribute('fill', '#6f7f90');
            firstLayer.before(shadow, base);
            added.push(shadow, base);
        }
        const tag = frame(box, level);
        this.svg.append(tag);
        added.push(tag);
        this.svg.setAttribute('viewBox', box.join(' '));
        this.svg.classList.add('level-projection-top');
        // Above level 0 the board's ground is the sky: hidden, the levels below show through
        this.svg.classList.toggle('level-projection-air', level > 0);
        return added;
    }

    // Where the sight lies on screen while the board is flat: the flat pose of the transitions
    flatPose(box) {
        const mapBox = this.frame.getBoundingClientRect();
        const svgBox = this.svg.getBoundingClientRect();
        const vb = this.svg.viewBox.baseVal;
        if (!vb.width) {
            return null;
        }
        const k = svgBox.width / vb.width;
        // From inside the frame's border, where the tilted view is laid out
        const [left, top] = [mapBox.left + this.frame.clientLeft, mapBox.top + this.frame.clientTop];
        return { x: svgBox.left - left + (box[0] - vb.x) * k, y: svgBox.top - top + (box[1] - vb.y) * k, size: box[2] * k };
    }

    // Tilts the board, its levels from the board's data; false without the module
    enter(instant) {
        if (this.built || !this.board) {
            return false;
        }
        const box = sightBox(this.board.sight);
        const entryScroll = [this.frame.scrollLeft, this.frame.scrollTop];
        const flat = this.flatPose(box);
        const view = document.createElement('div');
        view.className = `level-projection${instant ? ' level-projection--instant' : ''}`;
        const stage = document.createElement('div');
        stage.className = 'level-projection-stage';
        view.append(stage);
        const { below, above, deepest, highest } = levelPlanes(this.board);

        const viewBox = this.svg.getAttribute('viewBox');
        const added = this.dressTopPlane(box, this.board.sight.z);
        const placeholder = document.createComment('level projection');
        this.svg.before(placeholder);
        const weather = weatherPlane(this.svg, box);
        // The board's grey, whatever the theme (Classes\View::BOARD_BACKGROUND), under the whole stack: on its bottom plane
        const grey = getComputedStyle(this.svg).backgroundColor;
        const top = wrap(this.svg, 0);
        (below[0] ?? top).style.background = grey;
        stage.append(...below, top, ...(weather ? [weather.plane] : []), ...above);
        placeholder.before(view);
        this.frame.scrollLeft = 0;
        this.frame.scrollTop = 0;
        this.built = { view, stage, placeholder, viewBox, added, deepest, highest, flat, entryScroll, weather, zoom: this.zoom() };
        if (!instant) {
            // The flat pose at once, transitions off, then on again: the tilt starts from it
            view.classList.add('level-projection--instant');
            this.flatten();
            [...stage.children].forEach((plane) => getComputedStyle(plane).transform);
            view.classList.remove('level-projection--instant');
            [...stage.children].forEach((plane) => getComputedStyle(plane).transform);
        }
        this.layout(instant ? true : 'smooth');
        return true;
    }

    // The board goes home, flat, where the frame was scrolled
    leave() {
        clearTimeout(this.folding);
        this.folding = null;
        if (!this.built) {
            return;
        }
        const { added, viewBox, placeholder, view, entryScroll, weather } = this.built;
        this.built = null;
        weather?.back();
        added.forEach((node) => node.remove());
        this.svg.setAttribute('viewBox', viewBox);
        this.svg.classList.remove('level-projection-top', 'level-projection-air');
        placeholder.before(this.svg);
        placeholder.remove();
        endLoops(view);
        view.remove();
        const { frame } = this;
        [frame.scrollLeft, frame.scrollTop] = entryScroll ?? [(frame.scrollWidth - frame.clientWidth) / 2, (frame.scrollHeight - frame.clientHeight) / 2];
    }

    // Zoomed while tilted: the flat board will be that size too, in the middle of the frame
    zoomed() {
        const { built, frame } = this;
        if (!built || this.folding) {
            return;
        }
        if (built.flat && built.zoom !== this.zoom()) {
            const size = built.flat.size * this.zoom() / built.zoom;
            built.flat = { x: (frame.clientWidth - size) / 2, y: (frame.clientHeight - size) / 2, size };
            built.zoom = this.zoom();
            built.entryScroll = null;
        }
        this.layout(true);
    }

    // Back to flat, then home once the transition is over
    fold() {
        if (!this.built || this.folding) {
            return;
        }
        if (matchMedia('(prefers-reduced-motion: reduce)').matches) {
            this.leave();
            this.showControls();
            return;
        }
        this.flatten();
        this.frame.scrollTo({ left: 0, top: 0, behavior: 'smooth' });
        /* The board goes home once every plane lies flat: when their
         * transitions end, not on a clock that can be a few frames early
         * (the board would jump the last pixels); the clock stays as a
         * safety, should a transition never run */
        const { stage } = this.built;
        const settled = stage.getAnimations({ subtree: true }).map((animation) => animation.finished.catch(() => {}));
        const home = () => {
            if (this.folding) {
                clearTimeout(this.folding);
                this.folding = null;
                this.leave();
                this.showControls();
            }
        };
        this.folding = setTimeout(home, FOLD_MS + 300);
        Promise.all(settled).then(home);
    }

    showControls() {
        document.getElementById('hud-projection')?.classList.toggle('hud-layer--on', Boolean(this.built));
        this.quick?.classList.toggle('hud-projection-quick--on', Boolean(this.built));
        const controls = document.getElementById('hud-projection-controls');
        if (controls) {
            controls.hidden = !this.built;
        }
    }

    // Tilted again if on: at once after a redraw, or from flat
    apply(instant) {
        this.leave();
        if (this.state.on && this.enter(instant) && instant) {
            const { view } = this.built;
            void view.offsetHeight;
            requestAnimationFrame(() => view.classList.remove('level-projection--instant'));
        }
        this.showControls();
    }

    /* The switch in the display options: on (tilts) or off (folds back).
     * The levels around come with the board only while the view is on: the
     * first tilt asks for them (`reload`) */
    async toggle() {
        if (this.folding || this.opening) {
            return;
        }
        this.state.on = !this.built;
        this.save();
        if (!this.state.on) {
            this.fold();
            return;
        }
        if (this.board) {
            this.apply(false);
        } else {
            this.opening = true;
            let read = false;
            try {
                read = await this.reload();
            } finally {
                this.opening = false;
            }
            if (!read) {
                // The page has said why
                this.state.on = false;
                this.save();
                return;
            }
        }
        if (this.built) {
            document.dispatchEvent(new CustomEvent('board:tilted'));
        } else {
            tell('La vue en projection n\'est pas disponible ici.');
            this.state.on = false;
            this.save();
        }
    }
}

/* The quick switch among the board's buttons: on a computer with the
 * zoom, on a phone in place of the display options' medallion */
function quickSwitch(onClick) {
    const quick = document.createElement('button');
    quick.id = 'hud-projection-quick';
    quick.title = 'Vue en projection';
    quick.setAttribute('aria-label', 'Vue en projection');
    quick.append(Object.assign(document.createElement('span'), { className: 'ra ra-level-three' }));
    quick.addEventListener('click', onClick);
    const phone = matchMedia('(max-width: 1023px)');
    const place = () => (phone.matches
        ? document.getElementById('hud-layers').append(quick)
        : document.getElementById('hud-zoom').insertBefore(quick, document.getElementById('hud-zoom-in')));
    place();
    phone.addEventListener('change', place);
    return quick;
}

/**
 * Mounts the projection's switches (the display options' entry, its gap and
 * turn sliders, a quick button) around `svg` in `frame` (#game-map);
 * `zoom()` is the board's zoom, `reload()` reads the board again and
 * says whether it could. Returns the hooks the board calls around a
 * redraw.
 */
export function mountProjection(svg, frame, zoom, reload) {
    const projection = new Projection(svg, frame, zoom);
    projection.reload = reload;
    const button = document.getElementById('hud-projection');
    if (button) {
        const gap = document.getElementById('hud-projection-gap');
        const rot = document.getElementById('hud-projection-rot');
        gap.value = projection.state.gap;
        rot.value = projection.state.rot;
        projection.quick = quickSwitch(() => button.click());
        projection.showControls();
        button.addEventListener('click', () => projection.toggle());
        const setting = (input, key) => input.addEventListener('input', () => {
            projection.state[key] = Number(input.value);
            projection.save();
            projection.layout();
        });
        setting(gap, 'gap');
        setting(rot, 'rot');
        new ResizeObserver(() => projection.layout()).observe(frame);
        document.addEventListener('board:zoomed', () => projection.zoomed());
    }

    let scrolled = null;
    return {
        // Tilted or folding back: only a view, no step from it
        tilted: () => Boolean(projection.built || projection.folding),
        // Folded back, for what needs the flat board
        close: () => projection.built && projection.toggle(),
        // Before the board is drawn again: back to flat at once
        beforeRedraw() {
            scrolled = projection.built && [frame.scrollLeft, frame.scrollTop];
            projection.leave();
        },
        // On, or being switched on: the board is asked for with the levels around
        wanted: () => projection.state.on,
        // The new board is in: tilted again at once, or for the first time, from flat
        afterRedraw(board) {
            projection.board = board.projection ? board : null;
            projection.apply(!projection.opening);
            // Drawn again, not opened: where the player had scrolled it
            if (scrolled && projection.built) {
                [frame.scrollLeft, frame.scrollTop] = scrolled;
            }
        },
    };
}
