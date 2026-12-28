/*
 * Reach radar: while an action waits for its confirmation (js/hud.js arms the
 * button), colours the cells up to the target by what the player's own dice
 * can do there.
 * Green: the threshold is always reached, orange: it depends on the dice,
 * red: never. Off unless the player turns the "reachRadar" option on.
 */
(function () {
    'use strict';

    var COLORS = {
        certain: 'rgb(30, 150, 50)',
        possible: 'rgb(245, 150, 0)',
        impossible: 'rgb(200, 20, 30)'
    };
    var SVG_NS = 'http://www.w3.org/2000/svg';

    /* Raised by each request and each clearing: an answer born before is dropped. */
    var generation = 0;

    function isOn() {
        return $('.hud-layer[data-option="reachRadar"]').hasClass('hud-layer--on');
    }

    function clear() {
        generation++;
        $('.radar-mark').remove();
    }

    function draw(svg, tag, attributes) {
        var mark = document.createElementNS(SVG_NS, tag);
        mark.setAttribute('class', 'radar-mark');
        mark.setAttribute('pointer-events', 'none');
        Object.keys(attributes).forEach(function (name) {
            mark.setAttribute(name, attributes[name]);
        });
        svg.appendChild(mark);
    }

    /* The tint alone takes the colour of the ground (red on sand reads as
     * orange): a plain dot on each cell keeps the three colours apart. */
    function paint(cell, outlook, isTarget) {
        var svg = cell.ownerSVGElement;
        var x = parseFloat(cell.getAttribute('x'));
        var y = parseFloat(cell.getAttribute('y'));
        var width = parseFloat(cell.getAttribute('width'));
        var height = parseFloat(cell.getAttribute('height'));

        draw(svg, 'rect', {
            x: x, y: y, width: width, height: height,
            fill: COLORS[outlook], 'fill-opacity': 0.3,
            stroke: isTarget ? COLORS[outlook] : 'none', 'stroke-width': 5
        });
        if (!isTarget) {
            draw(svg, 'circle', {
                cx: x + width / 2, cy: y + height / 2, r: width / 8,
                fill: COLORS[outlook], stroke: 'white', 'stroke-width': 1.5
            });
        }
    }

    /* onTarget(label) receives what the radar says of the target, in words. */
    function show(button, onTarget) {
        clear();
        if (!isOn() || !button.dataset.action) {
            return;
        }
        var asked = generation;

        $.getJSON('api/map/reach_radar.php', {
            action: button.dataset.action,
            targetId: button.dataset.targetId
        }, function (radar) {
            if (asked !== generation || !radar) {
                return;
            }
            radar.cells.forEach(function (at, i) {
                var cell = document.querySelector('.case[data-coords="' + at.x + ',' + at.y + '"]');
                if (cell) {
                    paint(cell, at.outlook, i === radar.cells.length - 1);
                }
            });
            onTarget(radar.label);
        });
    }

    window.reachRadar = { show: show, clear: clear };
})();
