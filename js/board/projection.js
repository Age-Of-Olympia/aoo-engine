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

import { drawLevel, levelFilters } from './below.js';
import { drawEntities, drawPlaced } from './layers.js';
import { cellPath, node, sightBox } from './svg.js';

const KEY = 'aooLevelProjection';
const TILT = 58;
const SCALE = 0.6;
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
 * A level above: the cells on the edge of its ground (beside a cell
 * without ground, diagonals included) drawn plainly, the rest under an
 * opaque mist — one sees where it is, not what is on it. Null when nothing
 * is built there in sight.
 */
function abovePlane(level, viewer) {
    const ground = new Set(level.placed.filter((cell) => cell.layer === 'ground' || cell.layer === 'material').map((cell) => `${cell.x},${cell.y}`));
    const inSight = ([x, y]) => x >= viewer.minX && x <= viewer.maxX && y >= viewer.minY && y <= viewer.maxY;
    const cells = [...ground].map((key) => key.split(',').map(Number)).filter(inSight);
    if (!cells.length) {
        return null;
    }
    const bare = (x, y) => !ground.has(`${x},${y}`);
    const edge = new Set(cells.filter(([x, y]) => [-1, 0, 1].some((dx) => [-1, 0, 1].some((dy) => bare(x + dx, y + dy)))).map(([x, y]) => `${x},${y}`));
    const onEdge = (thing) => edge.has(`${thing.x},${thing.y}`);
    const shape = (keep) => cells.filter(keep).map(([x, y]) => cellPath(x, y)).join('');
    const { svg, defs } = planeSvg(viewer, viewer.z - level.sight.z);
    svg.append(
        node('path', { d: shape(([x, y]) => !edge.has(`${x},${y}`)), fill: ABOVE_MIST }),
        node('path', { d: shape(([x, y]) => edge.has(`${x},${y}`)), fill: GROUND_BASE }),
        drawPlaced(level.placed.filter(onEdge), defs, `proj-above-${level.sight.z}`),
        drawEntities(level.entities.filter(onEdge)),
        frame(sightBox(viewer), level.sight.z),
    );
    return svg;
}

function wrap(child, k) {
    const div = document.createElement('div');
    div.className = 'level-plane-wrap';
    div.dataset.k = k;
    div.append(child);
    return div;
}

/**
 * Mounts the projection's switches (the display options' entry, its gap and
 * turn sliders, and a quick button among the board's) around `svg` in
 * `frame` (#game-map). `zoom()` is the board's zoom. Returns the hooks the
 * board calls around a redraw.
 */
export function mountProjection(svg, frameNode, zoom) {
    const button = document.getElementById('hud-projection');
    const state = { on: false, gap: 150, rot: 45 };
    try {
        Object.assign(state, JSON.parse(localStorage.getItem(KEY) || '{}'));
    } catch {
        // A broken saved state falls back to the defaults
    }
    const save = () => localStorage.setItem(KEY, JSON.stringify(state));
    let built = null;
    let folding = null;
    let current = null;

    /* Flat: the stage as the board lies on the page, every level on it, the
     * levels above faded out; the CSS transitions carry it to the tilt and back */
    function flatten() {
        const side = built.view.clientWidth;
        const flat = built.flat ?? { x: 0, y: 0, size: side };
        const s = flat.size / side;
        built.view.style.height = `${frameNode.clientHeight}px`;
        const pose = `translate3d(${flat.x + flat.size / 2 - side / 2}px,${flat.y + flat.size / 2 - side / 2}px,0px) scale3d(${s},${s},${s}) rotateX(0deg) rotateZ(0deg)`;
        for (const plane of built.stage.children) {
            plane.style.transform = `${pose} translateZ(0px)`;
            if (Number(plane.dataset.k) >= 1) {
                plane.style.opacity = '0';
            }
        }
    }

    // recenter: after a zoom, the frame scrolls back to the middle of the stack
    function layout(recenter) {
        if (!built) {
            return;
        }
        const w = frameNode.clientWidth * Math.max(1, zoom());
        built.view.style.width = `${w}px`;
        const lift = Math.sin(TILT * Math.PI / 180);
        const half = w * 0.707 * Math.cos(TILT * Math.PI / 180);
        const gap = state.gap * Math.max(1, zoom());
        const below = built.deepest * gap * lift;
        const up = built.highest * gap * lift;
        // The artifact's scale, smaller when the unzoomed stack would not fit the frame's height
        const scale = Math.min(SCALE, (frameNode.clientHeight - 48) / ((2 * half + below + up) / Math.max(1, zoom())));
        const height = scale * (2 * half + below + up) + 48;
        built.view.style.height = `${height}px`;
        const ty = 24 + scale * (half + up) - w / 2;
        /* No 3D scene: each plane carries the whole tilt and its own height,
         * painted as flat layers in page order, the levels below first */
        const pose = `translate3d(0px,${ty}px,0px) scale3d(${scale},${scale},${scale}) rotateX(${TILT}deg) rotateZ(${state.rot}deg)`;
        for (const plane of built.stage.children) {
            plane.style.transform = `${pose} translateZ(${Number(plane.dataset.k) * gap}px)`;
            plane.style.opacity = '';
        }
        placeTags();
        if (recenter === true || recenter === 'smooth') {
            frameNode.scrollTo({ left: (w - frameNode.clientWidth) / 2, top: (height - frameNode.clientHeight) / 2, behavior: recenter === true ? 'auto' : 'smooth' });
        }
    }

    /* Each level's number on the corner of its plane that faces the viewer:
     * the corner the turn brings closest to the bottom */
    function placeTags() {
        const corners = [[1, 1], [0, 1], [0, 0], [1, 0]];
        let best = 0;
        let nearest = 360;
        [45, 135, 225, 315].forEach((angle, i) => {
            const d = Math.abs((((angle + state.rot) % 360) + 360) % 360 - 90);
            if (Math.min(d, 360 - d) < nearest) {
                nearest = Math.min(d, 360 - d);
                best = i;
            }
        });
        const [right, bottom] = corners[best];
        for (const tag of built.stage.querySelectorAll('.level-plane-tag')) {
            const box = tag.ownerSVGElement.viewBox.baseVal;
            const size = parseFloat(tag.style.fontSize) || 20;
            tag.setAttribute('x', box.x + (right ? box.width - size * 0.5 : size * 0.5));
            tag.setAttribute('y', box.y + (bottom ? box.height - size * 0.5 : size * 1.3));
            tag.setAttribute('text-anchor', right ? 'end' : 'start');
        }
    }

    // Tilts the board, its levels from the board's data
    function enter(instant) {
        if (built || !current) {
            return false;
        }
        const viewer = current.sight;
        const level = viewer.z;
        const box = sightBox(viewer);

        // Where the sight lies on screen while the board is flat: the flat pose of the transitions
        const entryScroll = [frameNode.scrollLeft, frameNode.scrollTop];
        const mapBox = frameNode.getBoundingClientRect();
        const svgBox = svg.getBoundingClientRect();
        const vb = svg.viewBox.baseVal;
        const k = vb.width ? svgBox.width / vb.width : 1;
        const flat = vb.width ? { x: svgBox.left - mapBox.left + (box[0] - vb.x) * k, y: svgBox.top - mapBox.top + (box[1] - vb.y) * k, size: box[2] * k } : null;

        const view = document.createElement('div');
        view.className = `level-projection${instant ? ' level-projection--instant' : ''}`;
        const stage = document.createElement('div');
        stage.className = 'level-projection-stage';
        view.append(stage);

        // Painted in page order, deepest first; the levels above over the board, nearest first
        const below = [...current.below].sort((a, b) => a.sight.z - b.sight.z);
        for (const plane of below) {
            stage.append(wrap(belowPlane(plane, viewer), -(viewer.z - plane.sight.z)));
        }
        const above = current.above.map((plane) => abovePlane(plane, viewer)).filter(Boolean)
            .map((svgPlane) => wrap(svgPlane, -Number(svgPlane.dataset.depth)));
        const deepest = below.length ? viewer.z - below[0].sight.z : 0;
        const highest = Math.max(0, ...above.map((plane) => Number(plane.dataset.k)));

        // The viewer's board, cut to the sight: an opaque base and a shadow under its floors
        const added = [];
        const floor = svg.querySelector('#board-floor path');
        const firstLayer = svg.querySelector('.board-placed');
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
        svg.append(tag);
        added.push(tag);
        const viewBox = svg.getAttribute('viewBox');
        svg.setAttribute('viewBox', box.join(' '));
        svg.classList.add('level-projection-top');
        // Above level 0 the board's ground is the sky: hidden, the levels below show through
        svg.classList.toggle('level-projection-air', level > 0);

        const placeholder = document.createComment('level projection');
        svg.before(placeholder);
        stage.append(wrap(svg, 0));
        above.forEach((plane) => stage.append(plane));
        placeholder.before(view);
        frameNode.scrollLeft = 0;
        frameNode.scrollTop = 0;
        built = { view, stage, placeholder, viewBox, added, deepest, highest, flat, entryScroll };
        if (!instant) {
            // The flat pose at once, transitions off, then on again: the tilt starts from it
            view.classList.add('level-projection--instant');
            flatten();
            [...stage.children].forEach((plane) => getComputedStyle(plane).transform);
            view.classList.remove('level-projection--instant');
            [...stage.children].forEach((plane) => getComputedStyle(plane).transform);
        }
        layout(instant ? true : 'smooth');
        return true;
    }

    function leave() {
        clearTimeout(folding);
        folding = null;
        if (!built) {
            return;
        }
        const b = built;
        built = null;
        b.added.forEach((node) => node.remove());
        svg.setAttribute('viewBox', b.viewBox);
        svg.classList.remove('level-projection-top', 'level-projection-air');
        b.placeholder.before(svg);
        b.placeholder.remove();
        b.view.remove();
        frameNode.scrollLeft = b.entryScroll[0];
        frameNode.scrollTop = b.entryScroll[1];
    }

    // Back to flat, then the board goes home once the transition is over
    function fold() {
        if (!built || folding) {
            return;
        }
        if (matchMedia('(prefers-reduced-motion: reduce)').matches) {
            leave();
            showControls();
            return;
        }
        flatten();
        frameNode.scrollTo({ left: 0, top: 0, behavior: 'smooth' });
        folding = setTimeout(() => {
            folding = null;
            leave();
            showControls();
        }, 900);
    }

    const quick = document.createElement('button');
    function showControls() {
        button?.classList.toggle('hud-layer--on', Boolean(built));
        quick.classList.toggle('hud-projection-quick--on', Boolean(built));
        const controls = document.getElementById('hud-projection-controls');
        if (controls) {
            controls.hidden = !built;
        }
    }

    /* After a step every level slides one cell into its new place, as the
     * flat board does, while the viewer's own sprites stay in the middle */
    function slide(step, viewerId) {
        const cells = sightBox(current.sight)[2] / 50;
        const from = `translate(${step[0] * 100 / cells}%,${-step[1] * 100 / cells}%)`;
        for (const plane of built.stage.querySelectorAll('.level-plane-wrap > svg')) {
            plane.animate([{ transform: from }, { transform: 'none' }], { duration: 250, easing: 'ease-out' });
        }
        const avatar = svg.querySelector(`image[data-id="${viewerId}"]`);
        const stay = `translate(${-step[0] * 50}px,${step[1] * 50}px)`;
        for (const sprite of [avatar, avatar?.previousElementSibling].filter((node) => node && node.tagName === 'image')) {
            sprite.animate([{ transform: stay }, { transform: 'none' }], { duration: 250, easing: 'ease-out' });
        }
    }

    function apply(instant, step = null, viewerId = 0) {
        leave();
        if (state.on && enter(instant) && instant) {
            const view = built.view;
            void view.offsetHeight;
            requestAnimationFrame(() => view.classList.remove('level-projection--instant'));
            if (step && (step[0] || step[1]) && Math.abs(step[0]) <= 1 && Math.abs(step[1]) <= 1) {
                slide(step, viewerId);
            }
        }
        showControls();
    }

    if (button) {
        const gap = document.getElementById('hud-projection-gap');
        const rot = document.getElementById('hud-projection-rot');
        gap.value = state.gap;
        rot.value = state.rot;
        // At hand on the board too: on a computer with the zoom, on a phone in place of the display options' medallion
        quick.id = 'hud-projection-quick';
        quick.title = 'Vue en projection';
        quick.setAttribute('aria-label', 'Vue en projection');
        quick.innerHTML = '<span class="ra ra-level-three"></span>';
        quick.addEventListener('click', () => button.click());
        const phone = matchMedia('(max-width: 1023px)');
        const placeQuick = () => {
            phone.matches
                ? document.getElementById('hud-layers').append(quick)
                : document.getElementById('hud-zoom').insertBefore(quick, document.getElementById('hud-zoom-in'));
            showControls();
        };
        placeQuick();
        phone.addEventListener('change', placeQuick);
        button.addEventListener('click', () => {
            if (folding) {
                return;
            }
            state.on = !built;
            save();
            if (!state.on) {
                fold();
                return;
            }
            apply(false);
            if (!built) {
                (window.aooAlert ?? alert)('La vue en projection n\'est pas disponible sur ce plateau : faites un pas, puis réessayez.');
                state.on = false;
                save();
            }
        });
        gap.addEventListener('input', () => { state.gap = Number(gap.value); save(); layout(); });
        rot.addEventListener('input', () => { state.rot = Number(rot.value); save(); layout(); });
        new ResizeObserver(() => layout()).observe(frameNode);
    }

    return {
        isOn: () => Boolean(built),
        // Before the board is drawn again: back to flat at once
        beforeRedraw: () => {
            const was = Boolean(built);
            leave();
            return was;
        },
        // The new board is in: tilted again at once, sliding by the step taken
        afterRedraw(board, step = null, viewerId = 0) {
            current = board.projection ? board : null;
            apply(true, step, viewerId);
        },
    };
}
