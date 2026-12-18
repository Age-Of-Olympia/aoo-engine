/* Projection view (module « Niveaux : vue en projection »): the board tilts
 * and the levels below the viewer stack under it like floors, as the relief
 * artifact drew them. Orthographic, as there: every level keeps its size;
 * the stage is scaled, tilted 58°, turned, and the levels spread apart.
 *
 * The server sends the levels below as planes (#level-planes, one SVG each,
 * cut to the viewer's sight, framed). The viewer's own board joins them as
 * the top plane, cut to the same sight. Only that plane takes clicks: the
 * levels do not interact. The weather gets a plane just above, cut to the
 * viewer's floor. Choices live in the browser (localStorage). */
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
        g.appendChild(svgNode('rect', {
            x: 3 * k, y: 3 * k, width: w - 6 * k, height: h - 6 * k, fill: 'none', stroke: '#c9d6e2',
            'stroke-opacity': '.6', 'stroke-width': 5 * k, 'stroke-dasharray': (22 * k) + ' ' + (14 * k)
        }));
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

    function layout() {
        if (!built) {
            return;
        }
        var w = built.view.clientWidth;
        var lift = Math.sin(TILT * Math.PI / 180);
        var depth = Math.cos(TILT * Math.PI / 180);
        var half = w * 0.707 * depth;
        var below = built.deepest * state.gap * lift;
        built.view.style.height = (SCALE * (2 * half + below) + 48) + 'px';
        var ty = 24 + SCALE * half - w / 2;
        built.stage.style.transform = 'translateY(' + ty + 'px) scale3d(' + SCALE + ',' + SCALE + ',' + SCALE + ') rotateX(' + TILT + 'deg) rotateZ(' + state.rot + 'deg)';
        Array.prototype.forEach.call(built.stage.children, function (p) {
            p.style.transform = 'translateZ(' + (Number(p.dataset.k) * state.gap) + 'px)';
        });
    }

    /* Tilt the board: false when there is nothing below to show */
    function enter() {
        var template = document.getElementById('level-planes');
        var svg = document.getElementById('svg-view');
        if (built || !template || !svg) {
            return false;
        }
        var ns = 'http://www.w3.org/2000/svg';
        var host = svg.parentNode;
        var cells = Array.prototype.map.call(svg.querySelectorAll('rect.case'), function (r) {
            return [Number(r.getAttribute('x')), Number(r.getAttribute('y'))];
        });
        var tile = Number(svg.querySelector('rect.case').getAttribute('width')) || 50;
        var w = Math.max.apply(null, cells.map(function (c) { return c[0]; })) + tile;
        var h = Math.max.apply(null, cells.map(function (c) { return c[1]; })) + tile;

        var view = document.createElement('div');
        view.className = 'level-projection';
        var stage = document.createElement('div');
        stage.className = 'level-projection-stage';
        view.appendChild(stage);

        var deepest = 0;
        Array.prototype.forEach.call(template.content.querySelectorAll('svg.level-plane'), function (p) {
            var clone = p.cloneNode(true);
            deepest = Math.max(deepest, Number(clone.dataset.depth));
            stage.appendChild(plane(clone, -Number(clone.dataset.depth)));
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

        host.insertBefore(view, placeholder);
        /* Into its plane once the stage is on the page: in a detached plane its drift would stop */
        if (weather) {
            keepClock(weather, function () { stage.querySelector('.level-projection-weather').appendChild(weather); });
        }
        built = { view: view, stage: stage, svg: svg, placeholder: placeholder, viewBox: viewBox, added: added,
            weather: weather, weatherHome: weatherHome, deepest: deepest };
        layout();
        return true;
    }

    function leave() {
        if (!built) {
            return;
        }
        var b = built;
        built = null;
        b.added.forEach(function (n) { n.remove(); });
        b.svg.setAttribute('viewBox', b.viewBox);
        b.svg.classList.remove('level-projection-top');
        b.placeholder.parentNode.insertBefore(b.svg, b.placeholder);
        b.placeholder.remove();
        if (b.weather && b.weatherHome) {
            keepClock(b.weather, function () { b.weatherHome.parentNode.insertBefore(b.weather, b.weatherHome); });
            b.weatherHome.remove();
        }
        b.view.remove();
    }

    function showControls() {
        var button = document.getElementById('hud-projection');
        var controls = document.getElementById('hud-projection-controls');
        if (button) {
            button.classList.toggle('hud-layer--on', !!built);
        }
        if (controls) {
            controls.hidden = !built;
        }
    }

    function apply() {
        leave();
        if (state.on) {
            enter();
        }
        showControls();
    }

    window.levelProjection = {
        isOn: function () { return !!built; },
        /* The board is about to be redrawn (a step): back to flat, then tilted again once the new board is in */
        beforeRedraw: leave,
        afterRedraw: apply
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
        button.addEventListener('click', function () {
            state.on = !built;
            save();
            apply();
            if (state.on && !built) {
                aooAlert('Rien en dessous à montrer ici : la vue en projection montre les niveaux sous le vôtre, en hauteur.');
                state.on = false;
                save();
            }
        });
        gap.addEventListener('input', function () { state.gap = Number(gap.value); save(); layout(); });
        rot.addEventListener('input', function () { state.rot = Number(rot.value); save(); layout(); });
        new ResizeObserver(layout).observe(document.getElementById('game-map') || document.body);
        /* After the HUD has sized and centred the board */
        setTimeout(apply, 300);
    });
})();
