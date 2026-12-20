/*
 * The minimap (MinimapView): the plan's picture in layers, the other
 * characters and oneself as markers in percentages, drawn again from data
 * after each step. The picture is sized to its ratio, to fit its cell like
 * object-fit: contain while the markers stay on it (js/hud.js fitMinimap).
 */

import { element } from './dom.js';

let shown = null;

function fit() {
    const box = document.getElementById('hud-minimap');
    const map = box?.querySelector('.hud-minimap-map');
    const ratio = Number(map?.dataset.ratio);
    if (!map || !ratio) {
        return;
    }
    // Fractional sizes, as jQuery reads them on the game's page: whole pixels left the picture a pixel short
    const style = getComputedStyle(box);
    const rect = box.getBoundingClientRect();
    const inner = (size, from, to) => size - parseFloat(style[from]) - parseFloat(style[to]);
    const status = box.querySelector('.hud-minimap-divine-status');
    const statusStyle = status ? getComputedStyle(status) : null;
    const statusHeight = status ? status.getBoundingClientRect().height + parseFloat(statusStyle.marginTop) + parseFloat(statusStyle.marginBottom) : 0;
    const width = Math.min(inner(rect.width, 'borderLeftWidth', 'borderRightWidth') - 8, (inner(rect.height, 'borderTopWidth', 'borderBottomWidth') - statusHeight - 8) * ratio);
    map.style.width = `${width}px`;
    map.style.height = `${width / ratio}px`;
}

function marker(className, [x, y]) {
    const mark = element('span', className);
    mark.style.left = `${x}%`;
    mark.style.top = `${y}%`;
    return mark;
}

/* The map's content: its layers (kept when they did not change, no image
 * is loaded again), then the others' markers and oneself's, last so it
 * stays on top */
function drawMap(link, map) {
    const layers = JSON.stringify(map.layers);
    if (link.dataset.layers !== layers) {
        link.dataset.layers = layers;
        link.replaceChildren(...map.layers.map((src) => Object.assign(element('img'), { src, alt: '' })));
    }
    link.querySelectorAll('span').forEach((mark) => mark.remove());
    for (const other of map.others) {
        const mark = marker(`hud-minimap-player${other.known ? '' : ' hud-minimap-player--far'}`, [other.x, other.y]);
        mark.style.setProperty('--minimap-race', other.color);
        link.append(mark);
    }
    if (map.me) {
        const me = marker('hud-minimap-me', [map.me.x, map.me.y]);
        me.title = 'Vous êtes ici';
        link.append(me);
    }
}

/** Draws the minimap from its data (MinimapView::data) in place of what the server drew. */
export function showMinimap(data) {
    const box = document.getElementById('hud-minimap');
    if (!box || JSON.stringify(data) === shown) {
        return;
    }
    shown = JSON.stringify(data);
    const status = data.status === null ? [] : [element('div', 'hud-minimap-divine-status', data.status)];
    let map;
    if (data.map) {
        map = box.querySelector('.hud-minimap-map') ?? element('a', 'hud-minimap-map');
        map.href = data.map.href;
        map.title = data.map.title;
        map.dataset.ratio = data.map.ratio;
        drawMap(map, data.map);
    } else {
        map = element('a', 'hud-minimap-placeholder', ' Carte');
        map.href = 'map.php';
        map.title = 'Ouvrir la carte';
        map.prepend(element('span', 'ra ra-scroll-unfurled'));
    }
    box.replaceChildren(...status, map);
    fit();
}

/** Keeps the minimap's picture fitted to its cell. */
export function mountMinimap() {
    const box = document.getElementById('hud-minimap');
    if (box) {
        new ResizeObserver(fit).observe(box);
        fit();
    }
}
