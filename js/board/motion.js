/*
 * What moves on the board, as the current board moves it
 * (App\View\AnimatedLayersView): each group of cells sharing an animated
 * image, a turn and a phase is one HTML layer repeating the texture,
 * masked to the cells. A sliding texture is moved by the compositor (a
 * transform stepped at the player's rate); an image that animates itself
 * (GIF, animated WebP) becomes a film of still frames the compositor steps
 * through, cut from the strip the server made of it (AnimatedStrip) or
 * decoded here; failing both it plays as the layer's background. The
 * weather slides the same way.
 *
 * The rate is the game's per-browser setting (AnimationQualityView): 60,
 * 30, 12 or 6 positions a second, or paused.
 */

import { TILE, cellLeft, cellTop, node } from './svg.js';

/* Safari, and every browser on iOS, applies no SVG mask to a
 * <foreignObject> and leaves its composited content out of the board's
 * scaling: a moving layer would cover the whole board */
const WEBKIT = /iP(hone|ad|od)/.test(navigator.userAgent)
    || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1)
    || /^((?!chrome|chromium|crios|android|edg|fxios).)*safari/i.test(navigator.userAgent);

const QUALITY_KEY = 'aoo-animation-quality';
const XHTML = 'http://www.w3.org/1999/xhtml';

/** The weather's slide: [x, y] in images per loop (WeatherView::MOTIONS). */
const WEATHER_MOTIONS = { down: [0, 1], up: [0, -1], left: [-1, 0], right: [1, 0] };

function quality() {
    try {
        return localStorage.getItem(QUALITY_KEY) || defaultQuality();
    } catch {
        return defaultQuality();
    }
}

const defaultQuality = () => document.querySelector('.anim-quality')?.dataset.default ?? '12';
const reducedMotion = () => matchMedia('(prefers-reduced-motion: reduce)').matches;

/** Nothing moves: the animations paused in the options, or reduced motion asked by the system. */
export const motionOff = () => quality() === 'off' || reducedMotion();

/*
 * Everything moves as compositor animations (Web Animations), as the
 * current board's CSS animations do: a moved layer is never repainted. A
 * transform set from script inside the board's SVG would repaint it on
 * every step.
 */

/**
 * A move's timing at a rate: every frame (also while paused), or `rate`
 * positions a second spread over its segments, never more than one per
 * device pixel travelled: a slower step would recomposite for nothing seen.
 */
function easing(rate, seconds, segments, pixels) {
    if (rate === 'smooth' || rate === 'off') {
        return 'linear';
    }
    const steps = Math.min(seconds * Number(rate), Math.ceil(pixels * devicePixelRatio));
    return `steps(${Math.max(1, Math.round(steps / segments))})`;
}

/** The distance a move travels over its loop, in board units. */
const travel = (frames) => frames.slice(1).reduce((sum, [x, y], i) => sum + Math.hypot(x - frames[i][0], y - frames[i][1]), 0);

/** Runs a looping animation on `element`, paused when the player stopped them. */
function loop(element, keyframes, seconds, timing) {
    element.style.willChange = 'transform';
    const animation = element.animate(keyframes, { duration: seconds * 1000, iterations: Infinity, easing: timing });
    if (motionOff()) {
        // Always the same still picture
        animation.pause();
        animation.currentTime = 0;
    } else {
        // Counted from the page's start: a board drawn again goes on where the last one was
        animation.startTime = 0;
    }
}

/** Ends the loops within `root`, about to leave the page: running, they would keep it in memory and go on costing. */
export function endLoops(root) {
    for (const animation of root.getAnimations({ subtree: true })) {
        if (animation.effect.getTiming().iterations === Infinity) {
            animation.cancel();
        }
    }
}

function html(tag, style = {}) {
    const element = document.createElementNS(XHTML, tag);
    Object.assign(element.style, { position: 'absolute', maxWidth: 'none', maxHeight: 'none' }, style);
    return element;
}

/* Frames shorter than this play at it, as browsers play GIFs (10 ms and
 * less mean "as fast as the old browsers could", which they read as 100) */
const SHORTEST_FRAME_US = 20000;
const SLOW_FRAME_US = 100000;
const films = new Map();

/**
 * An animated image's frames, once each, as still images, with its loop's
 * duration: cut from the server's strip (AnimatedStrip) when there is one,
 * else decoded here; null where neither can be done.
 */
function filmOf({ animated, strip, frames, seconds }) {
    const key = strip || animated;
    if (!films.has(key)) {
        films.set(key, (strip ? cutStrip(strip, Number(frames), Number(seconds)) : decodeFilm(animated)).catch(() => null));
    }
    return films.get(key);
}

/* The server's strip, its frames one under the other, cut into one image
 * per frame: one request and no decoding, in every browser */
async function cutStrip(url, count, seconds) {
    const image = new Image();
    image.src = url;
    await image.decode();
    const [width, height] = [image.naturalWidth, image.naturalHeight / count];
    const frames = [];
    for (let i = 0; i < count; i++) {
        const canvas = Object.assign(document.createElement('canvas'), { width, height });
        canvas.getContext('2d').drawImage(image, 0, i * height, width, height, 0, 0, width, height);
        frames.push(URL.createObjectURL(await new Promise((resolve) => canvas.toBlob(resolve, 'image/webp'))));
    }
    return { frames, seconds };
}

async function decodeFilm(url) {
    if (!('ImageDecoder' in window)) {
        return null;
    }
    const response = await fetch(url);
    const decoder = new ImageDecoder({ data: await response.arrayBuffer(), type: response.headers.get('Content-Type') ?? '' });
    await decoder.tracks.ready;
    const count = decoder.tracks.selectedTrack.frameCount;
    const frames = [];
    let micros = 0;
    for (let i = 0; i < count; i++) {
        const { image } = await decoder.decode({ frameIndex: i });
        const canvas = new OffscreenCanvas(image.displayWidth, image.displayHeight);
        canvas.getContext('2d').drawImage(image, 0, 0);
        micros += image.duration > SHORTEST_FRAME_US ? image.duration : SLOW_FRAME_US;
        image.close();
        frames.push(URL.createObjectURL(await canvas.convertToBlob()));
    }
    decoder.close();
    return count > 1 ? { frames, seconds: micros / 1e6 } : null;
}

/* The film in place of the animated image: every frame a layer the size
 * of the texture, stacked in one strip the compositor steps through, one
 * frame a step; nothing decodes or repaints while it plays */
async function playAsFilm(texture) {
    const film = await filmOf(texture.dataset);
    if (film && !texture.isConnected) {
        // A redraw puts the board on the page once drawn whole
        await new Promise((resolve) => requestAnimationFrame(resolve));
    }
    if (!film || !texture.isConnected || texture.dataset.filmed) {
        return;
    }
    texture.dataset.filmed = '1';
    const strip = html('div', { inset: '0' });
    film.frames.forEach((frame, k) => {
        strip.append(html('div', {
            left: '0', right: '0', top: `${k * 100}%`, height: '100%',
            background: texture.style.background.replace(/url\([^)]*\)/, `url("${frame}")`),
        }));
    });
    const count = film.frames.length;
    strip.dataset.film = count;
    loop(strip, [{ transform: 'translateY(0)' }, { transform: `translateY(-${count * 100}%)` }], film.seconds, `steps(${count})`);
    texture.replaceWith(strip);
}

/** A div sliding through `frames` ([x, y] evenly spaced) once per `seconds`, looping. */
function slider(frames, seconds) {
    const move = html('div', { inset: '0' });
    slideThrough(move, frames, seconds);
    return move;
}

function slideThrough(move, frames, seconds) {
    const segments = frames.length - 1;
    Object.assign(move.dataset, { seconds, segments, pixels: travel(frames) });
    loop(move, frames.map(([x, y]) => ({ transform: `translate(${x}px,${y}px)` })), seconds, easing(quality(), seconds, segments, travel(frames)));
}

/* The texture block overhangs its frame by a tile on every side, so no
 * step of a slide uncovers an edge. A turned block is a square turned
 * about a cell centre, wide enough to cover the layer at any angle, its
 * corner on the board's grid so the turned texture lands on it too */
function frameStyle(turn, width, height) {
    if (!turn) {
        return { left: '0', top: '0', width: `${width}px`, height: `${height}px` };
    }
    const [cx, cy] = [TILE / 2 + TILE * Math.floor(width / (2 * TILE)), TILE / 2 + TILE * Math.floor(height / (2 * TILE))];
    const r = TILE * Math.ceil((Math.hypot(width, height) + TILE) / TILE) + TILE / 2;
    return { left: `${cx - r}px`, top: `${cy - r}px`, width: `${2 * r}px`, height: `${2 * r}px`, transform: `rotate(${turn}deg)` };
}

/**
 * One group of cells sharing an image that moves, a turn and a shift: a
 * masked layer whose texture slides or animates itself. Each cell is
 * [x, y] or [x, y, mask] for a bend's half faded by its mask. `still`
 * stands in for a self-animated image while the animations are paused.
 */
export function movingLayer(defs, id, { cells, motion, still, opacity = 1, turn = 0, shift = [0, 0] }) {
    const xs = cells.map(([x]) => cellLeft(x));
    const ys = cells.map(([, y]) => cellTop(y));
    const box = { left: Math.min(...xs), top: Math.min(...ys) };
    [box.width, box.height] = [Math.max(...xs) + TILE - box.left, Math.max(...ys) + TILE - box.top];
    defs.append(cellsMask(id, cells, box, motion.shape, turn));

    if (WEBKIT) {
        return plainLayer(defs, id, box, { motion, still, opacity, turn, shift });
    }

    let inner = texture(motion, still, shift);
    // A sway is two moves, one per axis, nested so they add up
    for (const move of [...(motion.moves ?? [])].reverse()) {
        const outer = slider(move.frames, move.seconds);
        outer.append(inner);
        inner = outer;
    }
    const frame = html('div', frameStyle(turn, box.width, box.height));
    frame.append(inner);
    const clip = html('div', { position: 'relative', left: '0', top: '0', width: `${box.width}px`, height: `${box.height}px`, overflow: 'hidden', opacity });
    clip.append(frame);
    const object = node('foreignObject', { x: box.left, y: box.top, width: box.width, height: box.height, mask: `url(#${id})`, 'pointer-events': 'none' });
    object.append(clip);
    return object;
}

/* The layer in plain SVG, for WebKit: one shape under the same mask, filled
 * with the texture as a pattern turned like the frame (frameStyle). A
 * sliding texture stands still; an image that animates itself plays */
function plainLayer(defs, id, { left, top, width, height }, { motion, still, opacity, turn, shift }) {
    const middle = (from, size) => from + TILE / 2 + TILE * Math.floor(size / (2 * TILE));
    const pattern = node('pattern', {
        id: `${id}-texture`, patternUnits: 'userSpaceOnUse', x: left + shift[0], y: top + shift[1], width: TILE, height: TILE,
        ...(turn ? { patternTransform: `rotate(${turn} ${middle(left, width)} ${middle(top, height)})` } : {}),
    });
    const image = node('image', { href: motion.texture ?? (quality() === 'off' ? still : motion.animated), width: TILE, height: TILE });
    if (motion.animated) {
        Object.assign(image.dataset, { animated: motion.animated, still });
    }
    pattern.append(image);
    defs.append(pattern);
    return node('rect', { x: left, y: top, width, height, fill: `url(#${id}-texture)`, mask: `url(#${id})`, opacity, 'pointer-events': 'none' });
}

/* The layer's shape: its cells, each the texture's own shape when it has
 * one (a puddle), turned with it; a bend's faded half wrapped in its mask.
 * The masked box keeps an empty tile around the layer: Chromium drops the
 * device-pixel row the box's edge cuts at a fractional zoom, which showed
 * the texture across the whole layer */
function cellsMask(id, cells, { left, top, width, height }, shapeImage, turn) {
    const mask = node('mask', { id, maskUnits: 'userSpaceOnUse', x: left - TILE, y: top - TILE, width: width + 2 * TILE, height: height + 2 * TILE });
    for (const [x, y, cellMask = null] of cells) {
        const cell = { x: cellLeft(x), y: cellTop(y), width: TILE, height: TILE };
        const shape = shapeImage
            ? node('image', { ...cell, href: shapeImage, ...(turn ? { transform: `rotate(${turn} ${cell.x + TILE / 2} ${cell.y + TILE / 2})` } : {}) })
            : node('rect', { ...cell, fill: '#fff' });
        const half = cellMask ? node('g', { mask: cellMask }) : null;
        half?.append(shape);
        mask.append(half ?? shape);
    }
    return mask;
}

/* The repeated texture. A sliding one overhangs by a tile so no step
 * uncovers an edge; one that animates itself stays in place, plays on its
 * own compositing layer until its film is ready, and shows its still
 * version while paused, as on the game's page */
function texture(motion, still, shift) {
    const overhang = motion.moves ? TILE : 0;
    const div = html('div', {
        left: `-${overhang}px`, top: `-${overhang}px`, right: `-${overhang}px`, bottom: `-${overhang}px`,
        background: `url("${motion.texture ?? motion.animated}") ${shift[0] + overhang}px ${shift[1] + overhang}px / ${TILE}px ${TILE}px`,
    });
    if (motion.animated) {
        div.style.willChange = 'transform';
        div.dataset.animated = motion.animated;
        div.dataset.still = still;
        if (motion.strip) {
            Object.assign(div.dataset, { strip: motion.strip, frames: motion.frames, seconds: motion.seconds });
        }
        if (quality() === 'off') {
            div.style.backgroundImage = `url("${still}")`;
        } else {
            playAsFilm(div);
        }
    }
    return div;
}

/**
 * The weather over the whole view, its image repeated from the view's
 * top-left corner at its own size, sliding one image along its direction
 * per loop (WeatherView).
 */
export function weatherLayer(weather, [w, h], [left, top, width, height]) {
    const [dx, dy] = WEATHER_MOTIONS[weather.direction] ?? [0, 0];
    const moving = (dx || dy) && weather.seconds > 0;
    if (WEBKIT) {
        return plainWeather(weather.image, [w, h], [left, top, width, height], moving ? { by: [dx * w, dy * h], seconds: weather.seconds } : null);
    }
    // Sliding, it starts one image back so no step uncovers its edge
    const texture = html('div', {
        left: `${dx > 0 ? -w : 0}px`, top: `${dy > 0 ? -h : 0}px`, width: `${width + (dx ? w : 0)}px`, height: `${height + (dy ? h : 0)}px`,
        background: `url("${weather.image}") 0 0 / ${w}px ${h}px`,
    });
    let inner = texture;
    if (moving) {
        inner = slider([[0, 0], [dx * w, dy * h]], weather.seconds);
        inner.append(texture);
    }
    const box = html('div', { position: 'relative', width: `${width}px`, height: `${height}px`, overflow: 'hidden' });
    box.append(inner);
    const object = node('foreignObject', { x: left, y: top, width, height, 'pointer-events': 'none', class: 'board-weather' });
    object.append(box);
    return object;
}

/* The weather in plain SVG, for WebKit, which shows no moving layer in a
 * <foreignObject>: one shape filled with the image, sliding in a frame cut
 * to the view */
function plainWeather(href, [w, h], [left, top, width, height], slide) {
    const frame = node('svg', { x: left, y: top, width, height, 'pointer-events': 'none', class: 'board-weather' });
    const pattern = node('pattern', { id: 'board-weather-texture', patternUnits: 'userSpaceOnUse', width: w, height: h });
    pattern.append(node('image', { href, width: w, height: h }));
    const [dx, dy] = slide?.by ?? [0, 0];
    // It starts one image back so no step uncovers its edge
    const sky = node('rect', {
        x: dx > 0 ? -w : 0, y: dy > 0 ? -h : 0, width: width + (dx ? w : 0), height: height + (dy ? h : 0), fill: 'url(#board-weather-texture)',
    });
    frame.append(pattern, sky);
    if (slide) {
        slideThrough(sky, [[0, 0], [dx, dy]], slide.seconds);
    }
    return frame;
}

/* Everything moving on the page at the chosen rate, the ladder's water
 * swatch too: stepped, smooth, or paused. A film keeps its own frames;
 * an image that animates itself, where no film could be made, shows its
 * still version while paused */
function applyQuality(rate) {
    const paused = rate === 'off' || reducedMotion();
    for (const move of document.querySelectorAll('[data-segments], [data-film]')) {
        const seconds = Number(move.dataset.seconds) || parseFloat(getComputedStyle(move).animationDuration) || 1;
        const segments = Number(move.dataset.segments) || 1;
        const pixels = Number(move.dataset.pixels) || Infinity;
        for (const animation of move.getAnimations()) {
            if (!move.dataset.film) {
                animation.effect.updateTiming({ easing: easing(rate, seconds, segments, pixels) });
            }
            paused ? animation.pause() : animation.play();
        }
    }
    for (const texture of document.querySelectorAll('[data-animated]')) {
        const image = rate === 'off' ? texture.dataset.still : texture.dataset.animated;
        if (texture.localName === 'image') {
            texture.setAttribute('href', image);
            continue;
        }
        texture.style.backgroundImage = `url("${image}")`;
        if (rate !== 'off') {
            playAsFilm(texture);
        }
    }
}

/**
 * The rate ladder in the display options (AnimationQualityView): one
 * click chooses, kept per browser under the game page's key; the lit
 * rate is the only one in the tab order, its line says what it means.
 */
/* Every rates menu on the page shows `rate` chosen, with its hint, and
 * the animations follow it */
function showQuality(rate) {
    for (const menu of document.querySelectorAll('.anim-quality')) {
        for (const button of menu.querySelectorAll('[data-quality]')) {
            const chosen = button.dataset.quality === rate;
            button.setAttribute('aria-checked', String(chosen));
            button.tabIndex = chosen ? 0 : -1;
        }
        const hint = menu.querySelector('.anim-quality-hint');
        if (hint) {
            hint.textContent = menu.querySelector(`[data-quality="${rate}"]`)?.dataset.hint ?? '';
        }
    }
    applyQuality(rate);
}

function choose(rate) {
    try {
        localStorage.setItem(QUALITY_KEY, rate);
    } catch {
        // Private mode: this page only
    }
    showQuality(rate);
}

/** A rates menu drawn later (the profile on the new board) shows the rate chosen. */
export const markAnimationQuality = () => showQuality(quality());

export function mountAnimationQuality() {
    document.addEventListener('click', (event) => {
        const button = event.target.closest('.anim-quality [data-quality]');
        if (!button) {
            return;
        }
        choose(button.dataset.quality);
    });
    // The arrows move the choice along the ladder, as in any group of radio buttons
    document.addEventListener('keydown', (event) => {
        const by = { ArrowRight: 1, ArrowDown: 1, ArrowLeft: -1, ArrowUp: -1 }[event.key];
        const rate = event.target.closest?.('.anim-quality [data-quality]');
        if (by && rate) {
            event.preventDefault();
            const rates = [...rate.closest('.anim-quality').querySelectorAll('[data-quality]')];
            const next = rates[(rates.indexOf(rate) + by + rates.length) % rates.length];
            choose(next.dataset.quality);
            next.focus();
        }
    });
    showQuality(quality());
}
