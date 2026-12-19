/* Projection view (module « Niveaux : vue en projection »): the board tilts
 * and the levels below the viewer stack under it like floors, as the relief
 * artifact drew them. Orthographic, as there: every level keeps its size;
 * the stage is scaled, tilted 58°, turned, and the levels spread apart.
 *
 * The server sends the levels below as planes (#level-planes, one SVG each,
 * cut to the viewer's sight, framed). The viewer's own board joins them as
 * the top plane, cut to the same sight. Only that plane takes clicks: the
 * levels do not interact. The weather gets a plane just above, cut to the
 * viewer's floor. The levels above where something is built come over it,
 * only their edge tiles visible, the rest under mist. With no other level
 * in sight, the viewer's level tilts alone. Choices live in the
 * browser (localStorage). */
(function () {
    'use strict';

    var KEY = 'aooLevelProjection';
    var TILT = 58;
    var SCALE = 0.6;
    var state = { on: false, gap: 150, rot: 45 };
    var built = null;

    try {
        Object.assign(state, JSON.parse(localStorage.getItem(KEY) || '{}'));
    } catch (e) {
        /* A broken saved state falls back to the defaults */
    }

    function save() {
        localStorage.setItem(KEY, JSON.stringify(state));
    }

    function svgNode(name, attrs) {
        var node = document.createElementNS('http://www.w3.org/2000/svg', name);
        Object.keys(attrs).forEach(function (k) { node.setAttribute(k, attrs[k]); });
        return node;
    }

    /* The dotted frame and the level's number, as LowerLevelView::frame() draws them on the planes below */
    function frame(w, h, level) {
        var k = w / 1050;
        var g = svgNode('g', { 'class': 'level-plane-frame', 'pointer-events': 'none' });
        var box = { x: 3 * k, y: 3 * k, width: w - 6 * k, height: h - 6 * k, fill: 'none' };
        /* A dark outline under the light dashes: readable on light floors too */
        g.appendChild(svgNode('rect', Object.assign({ stroke: '#2b3440', 'stroke-opacity': '.5', 'stroke-width': 9 * k }, box)));
        g.appendChild(svgNode('rect', Object.assign({
            stroke: '#c9d6e2', 'stroke-opacity': '.9', 'stroke-width': 5 * k, 'stroke-dasharray': (22 * k) + ' ' + (14 * k)
        }, box)));
        /* Readable on a small board: a share of the side, as LowerLevelView::frame() */
        var tag = svgNode('text', { x: (w * 0.025).toFixed(1), y: (w * 0.08).toFixed(1), 'class': 'level-plane-tag' });
        tag.style.fontSize = (w * 0.06).toFixed(1) + 'px';
        tag.style.strokeWidth = (w * 0.012).toFixed(1) + 'px';
        tag.textContent = 'z ' + level;
        g.appendChild(tag);
        return g;
    }

    /* Moving an element restarts its animations (the weather's drift): its
     * clock is noted before the move and given back after */
    function keepClock(node, move) {
        var clock = node.getAnimations ? node.getAnimations({ subtree: true }).map(function (a) { return a.currentTime; }) : [];
        var at = performance.now();
        move();
        var late = performance.now() - at;
        node.getAnimations({ subtree: true }).forEach(function (a, i) {
            if (clock[i] !== null && clock[i] !== undefined) {
                a.currentTime = clock[i] + late;
            }
        });
    }

    function plane(child, k) {
        var div = document.createElement('div');
        div.className = 'level-plane-wrap';
        div.dataset.k = k;
        div.appendChild(child);
        return div;
    }

    /* Flat: the stage as the board lies on the page, every level on it, the
     * levels above faded out. The CSS transitions carry it to the tilt and back */
    function flatten() {
        var map = document.getElementById('game-map');
        var side = built.view.clientWidth;
        var flat = built.flat || { x: 0, y: 0, size: side };
        var s = flat.size / side;
        built.view.style.height = (map ? map.clientHeight : side) + 'px';
        /* Each plane turns about the stage's centre: moved so that centre lands on the flat sight's */
        var pose = 'translate3d(' + (flat.x + flat.size / 2 - side / 2) + 'px,' + (flat.y + flat.size / 2 - side / 2) + 'px,0px)'
            + ' scale3d(' + s + ',' + s + ',' + s + ') rotateX(0deg) rotateZ(0deg)';
        Array.prototype.forEach.call(built.stage.children, function (p) {
            p.style.transform = pose + ' translateZ(0px)';
            if (Number(p.dataset.k) >= 1) {
                p.style.opacity = '0';
            }
        });
    }

    /* recenter: after a zoom, the frame scrolls back to the middle of the stack */
    function layout(recenter) {
        if (!built) {
            return;
        }
        /* The board's zoom (js/hud.js) enlarges the whole stack, gaps
         * included; the frame scrolls. At zoom 1 it fits the frame's
         * visible width, whatever the board's own container does */
        var map = document.getElementById('game-map');
        var zoom = window.hudBoardZoom ? Math.max(1, window.hudBoardZoom()) : 1;
        var base = map ? map.clientWidth : built.view.clientWidth;
        built.view.style.width = (base * zoom) + 'px';
        var w = base * zoom;
        var lift = Math.sin(TILT * Math.PI / 180);
        var depth = Math.cos(TILT * Math.PI / 180);
        var gap = state.gap * zoom;
        var half = w * 0.707 * depth;
        var below = built.deepest * gap * lift;
        var up = built.highest * gap * lift;
        /* The artifact's scale, smaller when the unzoomed stack would not fit the frame's height */
        var scale = map ? Math.min(SCALE, (map.clientHeight - 48) / ((2 * half + below + up) / zoom)) : SCALE;
        var height = scale * (2 * half + below + up) + 48;
        built.view.style.height = height + 'px';
        var ty = 24 + scale * (half + up) - w / 2;
        /* No 3D scene: each plane carries the whole tilt and its own height,
         * and is drawn as a flat layer in page order, the levels below
         * first. Without perspective it is the same picture, and the
         * browser has no planes to sort in depth (Firefox would stop
         * painting them for seconds after a step) */
        var pose = 'translate3d(0px,' + ty + 'px,0px) scale3d(' + scale + ',' + scale + ',' + scale + ') rotateX(' + TILT + 'deg) rotateZ(' + state.rot + 'deg)';
        Array.prototype.forEach.call(built.stage.children, function (p) {
            p.style.transform = pose + ' translateZ(' + (Number(p.dataset.k) * gap) + 'px)';
            p.style.opacity = '';
        });
        placeTags();
        /* 'smooth': while the stage tilts, the frame glides to the middle with it */
        if ((recenter === true || recenter === 'smooth') && map) {
            map.scrollTo({ left: (w - map.clientWidth) / 2, top: (height - map.clientHeight) / 2, behavior: recenter === true ? 'auto' : 'smooth' });
        }
    }

    /* Each level's number on the corner of its plane that faces the viewer:
     * the top left one hides under the level above. The corners sit at 45°,
     * 135°, 225° and 315° (bottom right first, screen y down); the one the
     * rotation brings closest to the bottom (90°) is the front. */
    function placeTags() {
        var corners = [[1, 1], [0, 1], [0, 0], [1, 0]];
        var best = 0;
        var gapTo90 = 360;
        [45, 135, 225, 315].forEach(function (a, i) {
            var d = Math.abs(((a + state.rot) % 360 + 360) % 360 - 90);
            if (Math.min(d, 360 - d) < gapTo90) {
                gapTo90 = Math.min(d, 360 - d);
                best = i;
            }
        });
        var c = corners[best];
        Array.prototype.forEach.call(built.stage.querySelectorAll('.level-plane-tag'), function (tag) {
            var box = tag.ownerSVGElement.viewBox.baseVal;
            var size = parseFloat(tag.style.fontSize) || 20;
            tag.setAttribute('x', c[0] ? box.width - size * 0.5 : size * 0.5);
            tag.setAttribute('y', c[1] ? box.height - size * 0.5 : size * 1.3);
            tag.setAttribute('text-anchor', c[0] ? 'end' : 'start');
        });
    }

    /* Tilt the board: false when there is nothing below to show. instant:
     * without the switch from flat (the class is there before the first
     * layout: resetting the scroll already lays the stage out) */
    function enter(instant) {
        var template = document.getElementById('level-planes');
        var svg = document.getElementById('svg-view');
        if (built || !template || !svg) {
            return false;
        }
        var ns = 'http://www.w3.org/2000/svg';
        var host = svg.parentNode;
        /* The sight's size, from the server: the board also draws a ring of
         * cells beyond it, for its scrolling, which the projection leaves out */
        var w = Number(template.dataset.width);
        var h = Number(template.dataset.height);
        /* A board drawn before the size was sent (the server keeps drawn
         * boards): the planes below carry it in their view box */
        var firstPlane = template.content.querySelector('svg.level-plane');
        if (!(w > 0 && h > 0) && firstPlane) {
            var box = (firstPlane.getAttribute('viewBox') || '').split(/\s+/).map(Number);
            w = box[2];
            h = box[3];
        }
        if (!(w > 0 && h > 0)) {
            return false;
        }

        /* Where the sight lies on screen while the board is flat, from the
         * board's top left corner: the flat pose of the transitions. The
         * sight starts at the view box's origin, the ring around it before */
        var frameNode = document.getElementById('game-map');
        /* The flat board's scroll, given back when the view goes flat again */
        var entryScroll = frameNode ? [frameNode.scrollLeft, frameNode.scrollTop] : [0, 0];
        var mapBox = (frameNode || host).getBoundingClientRect();
        var svgBox = svg.getBoundingClientRect();
        var vb = svg.viewBox.baseVal;
        var k = vb && vb.width ? svgBox.width / vb.width : 1;
        var flat = vb && vb.width ? { x: svgBox.left - mapBox.left - vb.x * k, y: svgBox.top - mapBox.top - vb.y * k, size: w * k } : null;

        var view = document.createElement('div');
        view.className = 'level-projection' + (instant ? ' level-projection--instant' : '');
        var stage = document.createElement('div');
        stage.className = 'level-projection-stage';
        view.appendChild(stage);

        /* The planes are flat layers painted in page order: from the deepest
         * level up. Levels below go under the viewer's board, levels above
         * (negative depth) over it, after the weather */
        var levels = Array.prototype.map.call(template.content.querySelectorAll('svg.level-plane'), function (p) {
            return p.cloneNode(true);
        }).sort(function (a, b) { return Number(b.dataset.depth) - Number(a.dataset.depth); });
        var deepest = 0;
        var highest = 0;
        var above = [];
        levels.forEach(function (clone) {
            var depth = Number(clone.dataset.depth);
            deepest = Math.max(deepest, depth);
            highest = Math.max(highest, -depth);
            if (depth < 0) {
                above.push(plane(clone, -depth));
            } else {
                stage.appendChild(plane(clone, -depth));
            }
        });

        /* The viewer's board: cut to the sight, an opaque base and a shadow under its floors */
        var added = [];
        var floor = document.querySelector('#lower-floor path');
        var firstTile = svg.querySelector('image[data-table="tiles"]') || svg.querySelector('rect.case');
        if (floor && firstTile) {
            var shadow = floor.cloneNode();
            shadow.setAttribute('fill', '#000');
            shadow.setAttribute('opacity', '0.45');
            shadow.setAttribute('transform', 'translate(10 14)');
            shadow.setAttribute('class', 'level-projection-shadow');
            var base = floor.cloneNode();
            base.setAttribute('fill', '#6f7f90');
            firstTile.parentNode.insertBefore(shadow, firstTile);
            firstTile.parentNode.insertBefore(base, firstTile);
            added.push(shadow, base);
        }
        var tag = frame(w, h, Number(template.dataset.level));
        svg.appendChild(tag);
        added.push(tag);
        var viewBox = svg.getAttribute('viewBox');
        svg.setAttribute('viewBox', '0 0 ' + w + ' ' + h);
        svg.classList.add('level-projection-top');
        /* Above level 0 the board's ground is the sky: hidden, the levels below show through; at 0 and below it is the floor */
        svg.classList.toggle('level-projection-air', Number(template.dataset.level) > 0);

        var placeholder = document.createComment('level projection');
        host.insertBefore(placeholder, svg);
        stage.appendChild(plane(svg, 0));

        /* The weather: its own plane just above, cut to the viewer's floor */
        var weather = host.querySelector('.view-mask');
        var weatherHome = null;
        if (weather) {
            weatherHome = document.createComment('level projection weather');
            weather.parentNode.insertBefore(weatherHome, weather);
            var sky = document.createElement('div');
            sky.className = 'level-plane-wrap level-projection-weather';
            sky.dataset.k = 0.4;
            if (floor) {
                var mask = 'url("data:image/svg+xml,' + encodeURIComponent('<svg xmlns="' + ns + '" viewBox="0 0 ' + w + ' ' + h
                    + '" preserveAspectRatio="none"><path d="' + floor.getAttribute('d') + '" fill="#fff"/></svg>') + '")';
                sky.style.webkitMaskImage = mask;
                sky.style.maskImage = mask;
            }
            stage.appendChild(sky);
        }
        above.forEach(function (p) { stage.appendChild(p); });

        host.insertBefore(view, placeholder);
        var map = document.getElementById('game-map');
        if (map) {
            map.scrollLeft = 0;
            map.scrollTop = 0;
        }
        /* Into its plane once the stage is on the page: in a detached plane its drift would stop */
        if (weather) {
            keepClock(weather, function () { stage.querySelector('.level-projection-weather').appendChild(weather); });
        }
        built = { view: view, stage: stage, svg: svg, placeholder: placeholder, viewBox: viewBox, added: added,
            weather: weather, weatherHome: weatherHome, deepest: deepest, highest: highest, flat: flat, entryScroll: entryScroll };
        if (!instant) {
            /* The flat pose at once, transitions off (the weather's clock has
             * already styled the stage), then on again: the tilt starts from it */
            view.classList.add('level-projection--instant');
            flatten();
            Array.prototype.forEach.call(stage.children, function (p) { void getComputedStyle(p).transform; });
            view.classList.remove('level-projection--instant');
            Array.prototype.forEach.call(stage.children, function (p) { void getComputedStyle(p).transform; });
        }
        layout(instant ? true : 'smooth');
        return true;
    }

    var folding = null;

    /* Back to flat, then the board goes home once the transition is over */
    function fold() {
        if (!built || folding) {
            return;
        }
        if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            leave();
            showControls();
            return;
        }
        flatten();
        var map = document.getElementById('game-map');
        if (map) {
            map.scrollTo({ left: 0, top: 0, behavior: 'smooth' });
        }
        folding = setTimeout(function () {
            folding = null;
            leave();
            showControls();
        }, 900);
    }

    function leave() {
        if (folding) {
            clearTimeout(folding);
            folding = null;
        }
        if (!built) {
            return;
        }
        var b = built;
        built = null;
        b.added.forEach(function (n) { n.remove(); });
        b.svg.setAttribute('viewBox', b.viewBox);
        b.svg.classList.remove('level-projection-top', 'level-projection-air');
        b.placeholder.parentNode.insertBefore(b.svg, b.placeholder);
        b.placeholder.remove();
        if (b.weather && b.weatherHome) {
            keepClock(b.weather, function () { b.weatherHome.parentNode.insertBefore(b.weather, b.weatherHome); });
            b.weatherHome.remove();
        }
        b.view.remove();
        var map = document.getElementById('game-map');
        if (map) {
            map.scrollLeft = b.entryScroll[0];
            map.scrollTop = b.entryScroll[1];
        }
    }

    function showControls() {
        var button = document.getElementById('hud-projection');
        var controls = document.getElementById('hud-projection-controls');
        if (button) {
            button.classList.toggle('hud-layer--on', !!built);
        }
        var quick = document.getElementById('hud-projection-quick');
        if (quick) {
            quick.classList.toggle('hud-projection-quick--on', !!built);
        }
        if (controls) {
            controls.hidden = !built;
        }
    }

    /* After a step every level slides one cell into its new place, as the
     * flat board does, while the viewer's own sprites stay in the middle */
    function slide(step) {
        var w = built.svg.viewBox.baseVal.width;
        var tile = 50;
        var cells = w / tile;
        var from = 'translate(' + (step[0] * 100 / cells) + '%,' + (-step[1] * 100 / cells) + '%)';
        Array.prototype.forEach.call(built.stage.querySelectorAll('.level-plane-wrap > svg'), function (svg) {
            svg.animate([{ transform: from }, { transform: 'none' }], { duration: 250, easing: 'ease-out' });
        });
        var stay = 'translate(' + (-step[0] * tile) + 'px,' + (step[1] * tile) + 'px)';
        /* The avatar and its shadow, written just before it (as js/hud.js finds them) */
        var avatar = document.getElementById('current-player-avatar');
        var sprites = avatar ? [avatar] : [];
        if (avatar && avatar.previousElementSibling && /-shadow$/.test(avatar.previousElementSibling.id)) {
            sprites.push(avatar.previousElementSibling);
        }
        sprites.forEach(function (sprite) {
            sprite.animate([{ transform: stay }, { transform: 'none' }], { duration: 250, easing: 'ease-out' });
        });
    }

    /* instant: tilted at once, without the switch from flat (after a step);
     * step: the cell moved by, [dx, dy] in the game's axes */
    function apply(instant, step) {
        leave();
        if (state.on && enter(instant) && instant) {
            var view = built.view;
            void view.offsetHeight;
            requestAnimationFrame(function () { view.classList.remove('level-projection--instant'); });
            if (step && (step[0] || step[1]) && Math.abs(step[0]) <= 1 && Math.abs(step[1]) <= 1) {
                slide(step);
            }
        }
        showControls();
    }

    var stepping = false;

    window.levelProjection = {
        isOn: function () { return !!built; },
        /* Between beforeRedraw and afterRedraw: the HUD leaves the slide to the projection */
        isStepping: function () { return stepping; },
        /* The board is about to be redrawn (a step): back to flat, then tilted again once the new board is in */
        beforeRedraw: function () { stepping = !!built; leave(); },
        afterRedraw: function (step) { apply(true, stepping ? step : null); stepping = false; }
    };

    document.addEventListener('DOMContentLoaded', function () {
        var button = document.getElementById('hud-projection');
        if (!button) {
            return;
        }
        var gap = document.getElementById('hud-projection-gap');
        var rot = document.getElementById('hud-projection-rot');
        gap.value = state.gap;
        rot.value = state.rot;
        /* At hand on the board too, with the zoom: the same switch as the display menu's */
        var quick = document.createElement('button');
        quick.id = 'hud-projection-quick';
        quick.title = 'Vue en projection';
        quick.setAttribute('aria-label', 'Vue en projection');
        // The game's icon font: a plain character may miss from the player's fonts
        var icon = document.createElement('span');
        icon.className = 'ra ra-level-three';
        quick.appendChild(icon);
        quick.addEventListener('click', function () { button.click(); });
        /* With the zoom on a computer; on a phone, where the zoom is hidden,
         * in place of the display menu's medallion (css/hud.css). The HUD
         * builds its zoom group once the page is ready, maybe after this script. */
        var phone = window.matchMedia('(max-width: 1023px)');
        var placeQuick = function () {
            var zoomGroup = document.getElementById('hud-zoom');
            var layers = document.getElementById('hud-layers');
            if (!zoomGroup || !layers) {
                setTimeout(placeQuick, 100);
                return;
            }
            if (phone.matches) {
                layers.appendChild(quick);
            } else {
                zoomGroup.insertBefore(quick, document.getElementById('hud-zoom-in'));
            }
            showControls();
        };
        placeQuick();
        phone.addEventListener('change', placeQuick);
        button.addEventListener('click', function () {
            if (folding) {
                return;
            }
            state.on = !built;
            save();
            if (!state.on) {
                fold();
                return;
            }
            apply();
            if (state.on && !built) {
                aooAlert('La vue en projection n\'est pas disponible sur ce plateau : faites un pas, puis réessayez.');
                state.on = false;
                save();
            }
        });
        gap.addEventListener('input', function () { state.gap = Number(gap.value); save(); layout(); });
        rot.addEventListener('input', function () { state.rot = Number(rot.value); save(); layout(); });
        new ResizeObserver(layout).observe(document.getElementById('game-map') || document.body);
        /* After the HUD has sized and centred the board */
        setTimeout(function () { apply(true); }, 300);
    });
})();
