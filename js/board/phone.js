/*
 * The HUD on narrow screens, as js/hud.js initMobile runs it: the bottom
 * carousel (discussions, then the selection with its actions) and its bar
 * of named segments, folding that band to give its height to the board,
 * the navigation drawer, full screen, and two fingers zooming the board.
 * The carousel's panes and the drawer's entries come from the server
 * (HudLayoutView, HudRailView); on the desktop CSS makes the carousel
 * transparent to the grid.
 */

const FOLD_KEY = 'hudSheetFolded';
const narrow = () => matchMedia('(max-width: 1023px)').matches;
const touch = () => matchMedia('(pointer: coarse)').matches;

function scrollCarouselTo(carousel, index, smooth) {
    carousel.scrollTo({ left: index * carousel.clientWidth, behavior: smooth ? 'smooth' : 'auto' });
}

/** Brings the narrow-screen HUD to life; `zoom` drives the board's zoom for two fingers. */
export function mountPhone(hud, zoom) {
    const carousel = document.getElementById('hud-carousel');
    const dots = document.getElementById('hud-dots');

    /* One named segment per pane, synced to the scroll; the discussions'
     * segment echoes the unread events count (side-panel.js) */
    ['Discussions', 'Sélection & actions'].forEach((label, index) => {
        const segment = document.createElement('button');
        segment.className = 'hud-seg';
        segment.dataset.index = index;
        segment.textContent = label;
        const badge = document.createElement('span');
        badge.className = 'hud-seg-badge';
        badge.style.display = 'none';
        segment.append(badge);
        dots.append(segment);
    });
    const sync = () => {
        const index = Math.round(carousel.scrollLeft / Math.max(1, carousel.clientWidth));
        dots.querySelectorAll('.hud-seg').forEach((segment) => segment.classList.toggle('hud-seg--active', Number(segment.dataset.index) === index));
    };
    carousel.addEventListener('scroll', sync);

    /* Tapping the active segment folds the band down to its bar, tapping a
     * segment unfolds it on that pane; kept per character */
    const setFolded = (folded) => {
        hud.classList.toggle('hud--sheet-folded', folded);
        window.aooStore?.setLocal(FOLD_KEY, folded ? '1' : '');
        // The board's frame changed size without the window resizing
        window.dispatchEvent(new Event('resize'));
    };
    dots.addEventListener('click', (event) => {
        const segment = event.target.closest('.hud-seg');
        if (!segment) {
            return;
        }
        const index = Number(segment.dataset.index);
        if (hud.classList.contains('hud--sheet-folded')) {
            setFolded(false);
            scrollCarouselTo(carousel, index, false);
        } else if (segment.classList.contains('hud-seg--active')) {
            setFolded(true);
        } else {
            scrollCarouselTo(carousel, index, true);
        }
    });
    if (narrow() && window.aooStore?.getLocal(FOLD_KEY) === '1') {
        hud.classList.add('hud--sheet-folded');
    }

    const menu = document.querySelector('#hud-rail #menu');

    // Full screen hides the browser's bars (Android; iOS has no Fullscreen API for pages)
    if (narrow() && touch() && document.fullscreenEnabled) {
        const entry = document.createElement('a');
        entry.id = 'hud-fullscreen';
        entry.title = 'Plein écran';
        entry.innerHTML = '<button><span class="ra ra-sunbeams"></span> Plein écran</button>';
        // With the menu's entries, before the top bar's shortcuts
        const shortcuts = menu.querySelector('.hud-rail-sep.hud-quick-clone');
        shortcuts ? shortcuts.before(entry) : menu.append(entry);
        entry.addEventListener('click', (event) => {
            event.preventDefault();
            document.fullscreenElement ? document.exitFullscreen() : document.documentElement.requestFullscreen();
        });
        document.addEventListener('fullscreenchange', () => {
            const label = document.fullscreenElement ? 'Quitter le plein écran' : 'Plein écran';
            entry.title = label;
            entry.querySelector('button').lastChild.textContent = ` ${label}`;
        });
    }

    // The selection pane first, without a slide
    if (narrow()) {
        carousel.scrollLeft = carousel.clientWidth;
    }
    sync();

    // The navigation drawer: the burger opens it, the backdrop or a link closes it
    document.getElementById('hud-burger')?.addEventListener('click', () => hud.classList.toggle('hud--drawer-open'));
    document.getElementById('hud-backdrop')?.addEventListener('click', () => hud.classList.remove('hud--drawer-open'));
    document.getElementById('hud-rail')?.addEventListener('click', (event) => {
        if (event.target.closest('a')) {
            hud.classList.remove('hud--drawer-open');
        }
    });

    // Two fingers on the board zoom it alone, the page stays (js/zoom-gestures.js)
    const frame = document.getElementById('game-map');
    if (frame && window.zoomGestures) {
        window.zoomGestures(frame, zoom.get, zoom.set, zoom.step);
    }
}
