/*
 * HUD — Phase 1.
 * Onglets et chargement des flux du panneau latéral.
 *
 * Stratégie de rafraîchissement volontairement simple : chargement au
 * DOM ready + rechargement au clic d'onglet + bouton manuel. Pas de
 * polling — Log::get est coûteux côté serveur et un déplacement
 * recharge déjà la page entière (js/view.js). À revoir avec le vrai
 * chat (Phase 4).
 */

(function () {

    var FEEDS = {
        mdj: { url: 'load_chat.php', pane: '#hud-feed-mdj' },
        events: { url: 'load_events.php', pane: '#hud-feed-events' }
    };

    /* A feed's content in place, and for the events the unread badge */
    function showFeed(name, html) {
        $(FEEDS[name].pane).html(html);
        if (name === 'events') {
            /* Onglet ouvert : tout est vu ; sinon, compter. */
            if (activeTab() === 'events') {
                markEventsSeen();
            } else {
                updateEventsBadge();
            }
        }
    }

    function activeTab() {
        return $('.hud-tab--active').data('tab') || 'mdj';
    }

    function loadFeed(name) {
        var feed = FEEDS[name];
        if (!feed) {
            return;
        }
        $.post(feed.url)
            .done(function (data) {
                showFeed(name, data);
            })
            .fail(function () {
                $(feed.pane).html('<p class="hud-feed-empty">Impossible de charger le flux.</p>');
            });
    }

    /*
     * Compteur d'évènements non lus : compare les data-time du flux au
     * dernier passage sur l'onglet. Purement frontend, pas de marqueur
     * "lu" côté serveur en Phase 1.
     *
     * Conservé dans localStorage — il doit survivre à la fermeture de
     * l'onglet — mais PAR PERSONNAGE : ce qu'un personnage a lu ne dit
     * rien de ce que l'autre a lu, et le badge repartait faussement à
     * zéro en changeant de personnage.
     */
    var SEEN_KEY = 'hudEventsSeen';

    function updateEventsBadge() {
        var lastSeen = parseInt(aooStore.getLocal(SEEN_KEY), 10) || 0;
        /* Nos propres actions (data-own, FeedRenderer) ne sont jamais
         * « non lues » : le badge ne signale que ce que les autres
         * nous font. */
        var unread = $('#hud-feed-events .hud-feed-item').not('[data-own]').filter(function () {
            return parseInt($(this).data('time'), 10) > lastSeen;
        }).length;

        var show = unread > 0 && activeTab() !== 'events';

        $('#hud-events-badge').text(unread).toggle(show);
        /* Echoed on the « Discussions » segment of the mobile bar: the tab's
         * badge is invisible while the other pane fills the screen. */
        $('.hud-seg[data-index="0"] .hud-seg-badge').text(unread).toggle(show);
    }

    function markEventsSeen() {
        var latest = 0;
        $('#hud-feed-events .hud-feed-item').each(function () {
            latest = Math.max(latest, parseInt($(this).data('time'), 10) || 0);
        });
        if (latest > 0) {
            aooStore.setLocal(SEEN_KEY, String(latest));
        }
        $('#hud-events-badge').hide();
        $('.hud-seg[data-index="0"] .hud-seg-badge').hide();
    }

    /*
     * Centre la vue sur le joueur : le SVG place toujours le joueur au
     * centre géométrique, il suffit de centrer le défilement du
     * conteneur (utile dès que la carte déborde — mobile surtout).
     */
    function centerMap() {
        var el = document.querySelector('#hud #game-map');
        if (el) {
            el.scrollLeft = (el.scrollWidth - el.clientWidth) / 2;
            el.scrollTop = (el.scrollHeight - el.clientHeight) / 2;
        }
    }

    /*
     * Minimap : dimensionne le wrapper au ratio de l'image (data-ratio,
     * posé par MinimapView) pour tenir dans la case — équivalent
     * d'object-fit: contain, mais le marqueur en pourcentages reste
     * aligné sur l'image.
     */
    function fitMinimap() {
        var $box = $('#hud-minimap');
        var $map = $box.find('.hud-minimap-map');
        var ratio = parseFloat($map.data('ratio'));

        if (!$map.length || !ratio) {
            return;
        }

        var boxW = $box.innerWidth() - 8;
        var statusH = $box.find('.hud-minimap-divine-status').outerHeight(true) || 0;
        var boxH = $box.innerHeight() - statusH - 8;
        var w = Math.min(boxW, boxH * ratio);

        $map.css({ width: w + 'px', height: (w / ratio) + 'px' });
    }

    /*
     * Le damier s'adapte à la HAUTEUR de son cadre (comme il s'adapte
     * à l'écran en mobile) : une perception élevée reste visible en
     * entier. Taille posée en inline — l'attribut width="100%" et le
     * max-width 650px hérités du SVG ne se battent pas en CSS seul.
     * damierZoom (boutons +/− du cadre) multiplie la taille ajustée :
     * à 1 tout tient, au-delà le cadre défile (recentré sur soi).
     * Mobile : pas de boutons — le pincement sur le plateau pilote le
     * même damierZoom (initPinchZoom), la page ne zoome pas.
     */
    var damierZoom = 1;
    var DAMIER_ZOOM_STEP = 1.25;
    /* The projection view (js/level-projection.js) zooms its stage by the same factor */
    window.hudBoardZoom = function () { return damierZoom; };

    /* Zoom 1 fits the whole board, so the cap grows with the board: a
     * 13-tile board gets 2.5 plus two steps, a bigger one proportionally. */
    function damierZoomMax() {
        var svg = document.getElementById('svg-view');
        var vb = svg && (svg.dataset.origViewbox || svg.getAttribute('viewBox'));
        var tiles = vb ? Number(vb.split(/[ ,]+/)[2]) / 50 : 13;
        return 2.5 * DAMIER_ZOOM_STEP * DAMIER_ZOOM_STEP * Math.max(1, tiles / 13);
    }

    /* Réglages du damier conservés par onglet ET PAR PERSONNAGE
     * (js/aoo-store.js) : le déplacement recharge la page (view.js), le
     * joueur doit retrouver son niveau de zoom et, hors déplacement, son
     * panoramique. Après un déplacement le panoramique est remis au
     * centre : la nouvelle case du joueur EST l'endroit cliqué.
     *
     * Par personnage, parce que la PERCEPTION fixe la taille du plateau :
     * le zoom qui cadre un nain à p=4 laisse un elfe à p=7 hors champ. */
    var DAMIER_ZOOM_KEY = 'hudDamierZoom';
    var DAMIER_PAN_KEY = 'hudDamierPan';

    function restorePan() {
        var el = document.querySelector('#hud #game-map');
        var saved = null;
        try {
            saved = JSON.parse(aooStore.get(DAMIER_PAN_KEY));
        } catch (e) {
            saved = null;
        }
        if (!el || !saved) {
            return;
        }
        el.scrollLeft = (el.scrollWidth - el.clientWidth) / 2 + (saved.dx || 0);
        el.scrollTop = (el.scrollHeight - el.clientHeight) / 2 + (saved.dy || 0);
    }

    function initDamierMemory() {
        /* Panoramique : delta par rapport au centre, sauvé au fil du
         * défilement. Un recentrage (zoom, resize) sauve un delta nul,
         * cohérent avec ce que le joueur voit. */
        var panTimer = null;
        $('#hud #game-map').on('scroll', function () {
            var el = this;
            clearTimeout(panTimer);
            panTimer = setTimeout(function () {
                aooStore.set(DAMIER_PAN_KEY, JSON.stringify({
                    dx: Math.round(el.scrollLeft - (el.scrollWidth - el.clientWidth) / 2),
                    dy: Math.round(el.scrollTop - (el.scrollHeight - el.clientHeight) / 2)
                }));
            }, 150);
        });

        /* Déplacement (#go-rect, recréé à chaque panneau observe.php) :
         * après le rechargement, recentré sur la nouvelle position. */
        $(document).on('click', '#go-rect', function () {
            aooStore.remove(DAMIER_PAN_KEY);
        });
    }

    function fitDamier() {
        var svg = document.getElementById('svg-view');
        var map = document.getElementById('game-map');
        if (!svg || !map) {
            return;
        }

        /* Tactile non zoomé : mise en page naturelle du SVG. Zoomé
         * (pincement, initPinchZoom) : même dimensionnement explicite
         * que le desktop, le cadre défile. Un écran étroit SANS
         * pincement (PC en fenêtre réduite) prend la branche desktop —
         * sinon rien ne cale jamais le damier sur la hauteur du cadre. */
        if (isMobileDevice() && damierZoom <= 1) {
            svg.style.width = '';
            svg.style.height = '';
            /* The natural size follows the frame's width: in a frame
             * wider than tall (tablet in portrait), cap it at the
             * frame's height so the whole board shows. */
            svg.style.maxWidth = map.clientHeight < map.clientWidth
                ? Math.max(120, map.clientHeight - 2) + 'px'
                : '';
            map.style.width = '';
            return;
        }

        /* Toute la hauteur du cadre (−2px de garde d'arrondi), la
         * largeur suit le ratio carré du viewBox. En mode théâtre la
         * colonne du plateau est AUTO (dimensionnée par son contenu) :
         * la hauteur de scène est la seule référence stable, et le
         * cadre garde la largeur du plateau non zoomé — sinon le
         * damier zoomé élargit la colonne au lieu de défiler. */
        var theater = $('#hud').hasClass('hud--theater') && !isMobileViewport();
        var base = theater
            ? map.clientHeight
            : Math.min(map.clientWidth, map.clientHeight);
        var fitted = Math.max(120, base - 2);
        var side = fitted * damierZoom;
        map.style.width = theater ? fitted + 'px' : '';
        svg.style.width = side + 'px';
        svg.style.height = side + 'px';
        svg.style.maxWidth = 'none';

        fitWeatherMasks();
    }

    /*
     * Masques météo (.view-mask — brume, nuages) : calés EXACTEMENT
     * sur la planche. Leur width/height 100 % (et le max-width 650
     * hérité, inline) se résolvaient sur le conteneur — trop large en
     * vue standard, trop étroit au théâtre. La planche n'occupe pas
     * tout le SVG : la marge graduée (buildMapRulers) agrandit le
     * viewBox, le masque se réduit et se décale d'autant.
     */
    function fitWeatherMasks() {
        var svg = document.getElementById('svg-view');
        var $masks = $('#view .view-mask');
        if (!svg || !$masks.length) {
            return;
        }

        /* Même partage que fitDamier : les masques ne se recalent que
         * là où le SVG est dimensionné explicitement. */
        if (isMobileDevice()) {
            $masks.css({ width: '', height: '', maxWidth: '', maxHeight: '', top: '' });
            return;
        }

        var sidePx = parseFloat(svg.style.width);
        if (!sidePx) {
            return;
        }

        var vb = (svg.getAttribute('viewBox') || '0 0 650 650').split(/[ ,]+/).map(Number);
        var orig = (svg.dataset.origViewbox || svg.getAttribute('viewBox') || '0 0 650 650').split(/[ ,]+/).map(Number);
        var scale = sidePx / vb[2];

        $masks.css({
            width: (orig[2] * scale) + 'px',
            height: (orig[3] * scale) + 'px',
            maxWidth: 'none',
            maxHeight: 'none',
            top: ((orig[1] - vb[1]) * scale) + 'px'
        });
    }

    /* Les ⛔ (option showBlockedTiles) sont dessinés par view.js AVANT
     * fitDamier : après chaque redimensionnement du damier (fit, zoom,
     * re-rendu), on les redessine aux nouvelles positions. */
    function redrawBlockedMarkers() {
        /* Mid-slide they move with their cells; the slide's end redraws them */
        if (!boardSlide
            && window.showBlockedTiles
            && typeof window.drawBlockedTileMarkers === 'function'
            && sessionStorage.getItem('tutorial_active') !== 'true') {
            window.drawBlockedTileMarkers(null, 'blocked-tile-marker', $('#svg-container'));
        }
    }

    function setDamierZoom(zoom) {
        damierZoom = Math.min(damierZoomMax(), Math.max(1, zoom));
        aooStore.set(DAMIER_ZOOM_KEY, String(damierZoom));
        /* In the projection: flat for the resize (before any paint), then
         * tilted again at once, around the re-zoomed flat board */
        var projection = window.levelProjection && window.levelProjection.isOn() ? window.levelProjection : null;
        if (projection) {
            projection.beforeRedraw();
        }
        fitDamier();
        centerMap();
        redrawBlockedMarkers();
        if (projection) {
            projection.afterRedraw(null);
        }
        $('#hud-zoom-out').prop('disabled', damierZoom <= 1);
        $('#hud-zoom-in').prop('disabled', damierZoom >= damierZoomMax());
    }

    /*
     * Résultat d'action en modale par-dessus le damier (appelée par
     * js/observe.js à la place de l'écriture dans .card-text quand le
     * HUD est actif) : la fiche de la cible reste intacte — le résultat
     * est un évènement, pas une description (retour testeur). Feuille
     * papier, fermeture par ×, clic sur le fond ou Échap.
     */
    window.hudShowActionResult = function (html, isFinal) {
        /* The request is taken once: a result from a screen that sets none
         * must not replay the last one. */
        if (isFinal) {
            againAction = window.hudLastAction || null;
            window.hudLastAction = null;
        }

        /* Tutoriel : pas de modale — elle recouvrirait l'infobulle de
         * l'étape. Le résultat s'écrit dans la fiche recomposée du
         * bandeau, et les pilules se rafraîchissent quand même (l'étape
         * suivante surligne la pilule A après fouiller). */
        if (sessionStorage.getItem('tutorial_active') === 'true') {
            $('.card-text').html('').addClass('action-text')
                .append($('<div></div>').html(html));
            if (isFinal) {
                /* The refresh re-observes the target and replaces its card:
                 * write the result again into the fresh card, scripts
                 * stripped (they already ran once). */
                $.when(refreshAfterAction()).always(function () {
                    $('.card-text').html('').addClass('action-text')
                        .append($('<div></div>').append($.parseHTML(html)));
                });
            }
            return;
        }

        /* Résultat final : l'action a coûté et produit — pilules du
         * bandeau (A, PV…), prochain tour, cible observée (PV,
         * charges d'actions) et flux d'évènements se rafraîchissent. */
        if (isFinal) {
            refreshAfterAction();
        }

        var $modal = hudSheet();
        $modal.find('.hud-action-modal-body').html(html);
        /* Final results only, not after « Action Impossible » (the same
         * request would be refused the same way) nor when closing reloads
         * the page. */
        var blocked = $modal.find('.hud-action-modal-body .action-blocked, .hud-reload-on-close, .hud-no-repeat').length > 0;
        $modal.find('.hud-action-modal-again').prop('hidden', !(isFinal && !blocked && againAction));
        $modal.show();
    };

    /* The request of the last action (window.hudLastAction = {url, data},
     * set by js/observe.js and the craft panel), sent again by « Refaire ». */
    var againAction = null;

    /*
     * The paper sheet over the board, shared by the action result and the
     * tile details (mobile). One element, created on first use; closed by
     * ×, a click on the backdrop or Escape. Nodes parked in it by
     * hudSheetShowNodes go back where they came from before the sheet is
     * reused or hidden.
     */
    var sheetParked = null; /* {$nodes, $home} */

    function hudSheetRestore() {
        if (sheetParked) {
            sheetParked.$home.append(sheetParked.$nodes);
            sheetParked = null;
        }
    }

    function hudSheetHide() {
        hudSheetRestore();
        var $modal = $('#hud-action-modal').hide();
        /* A result that changed more than the panels show (consecration). */
        if ($modal.find('.hud-reload-on-close').length) {
            document.location.reload();
        }
    }

    function hudSheet() {
        var $modal = $('#hud-action-modal');

        if ($modal.length) {
            hudSheetRestore();
            return $modal;
        }

        $modal = $('<div id="hud-action-modal" role="dialog">'
            + '<div class="hud-action-modal-sheet">'
            + '<button class="hud-action-modal-close" title="Fermer" aria-label="Fermer">×</button>'
            + '<div class="hud-action-modal-body"></div>'
            + '<div class="hud-action-modal-foot">'
            + '<button type="button" class="hud-action-modal-again" hidden>Refaire la même action</button>'
            + '</div>'
            + '</div></div>').appendTo('#hud');

        $modal.on('click', function (e) {
            if (e.target === this) {
                hudSheetHide();
            }
        });
        $modal.find('.hud-action-modal-close').on('click', hudSheetHide);
        /* Sends the same request again: action.php re-runs every check
         * (points, ingredients, moved target) as for a normal click. */
        $modal.find('.hud-action-modal-again').on('click', function () {
            var again = againAction;
            hudSheetHide();
            if (!again) {
                return;
            }
            window.hudLastAction = again;
            $.post(again.url, again.data, function (data) {
                window.hudShowActionResult(data, true);
                reloadAllPanels();
            });
        });
        $(document).on('keydown.hudActionModal', function (e) {
            if (e.key === 'Escape' && $modal.is(':visible')) {
                hudSheetHide();
            }
        });

        return $modal;
    }

    /* Moves (never clones — the copy button of #case-coords keeps its
     * handler) the given nodes into the sheet, remembering where to put
     * them back. */
    function hudSheetShowNodes($nodes, $home) {
        var $modal = hudSheet();
        $modal.find('.hud-action-modal-body').empty().append($nodes);
        $modal.find('.hud-action-modal-again').prop('hidden', true);
        sheetParked = { $nodes: $nodes, $home: $home };
        $modal.show();
    }

    /*
     * Worn items (.infos-item, EquipmentSlotsView) open in the sheet —
     * from the character panel AND from the selection strip of the
     * board. The legacy js/infos.js swapped the portrait block for a
     * preview block inside the sheet page, and the two have different
     * heights: every click reflowed the panel. Capture phase, so the
     * legacy direct handler never runs in the HUD; the data-* the
     * legacy preview read are reused as they are. Craft and market
     * pictures carry the same data-* (Item::sheetAttributes).
     */
    function initItemSheet() {
        document.addEventListener('click', function (e) {
            var img = e.target.closest('#hud .infos-item, #hud .item-sheet-link');
            if (!img) {
                return;
            }
            e.stopPropagation();
            e.preventDefault();

            var $img = $(img);
            var $body = $('<div class="hud-item-sheet"></div>')
                .append($('<img class="hud-item-sheet-img" alt="" />').attr('src', $img.data('img') || img.src))
                .append($('<div class="hud-item-sheet-main"></div>')
                    .append($('<h1></h1>').html($img.data('name') || ''))
                    .append($('<p class="hud-item-sheet-text"></p>').html($img.data('text') || ''))
                    .append($('<p class="hud-item-sheet-caracs"></p>').html($img.data('caracs') || ''))
                    /* The slot's title carries what the data-* do not:
                     * the hand it sits in, the durability. */
                    .append($('<p class="hud-item-sheet-meta"></p>')
                        .text(img.classList.contains('infos-item') ? img.title : '')));

            var $modal = hudSheet();
            $modal.find('.hud-action-modal-body').empty().append($body);
            $modal.find('.hud-action-modal-again').prop('hidden', true);
            $modal.show();
        }, true);
    }

    /*
     * Après une action : re-rend la page côté serveur et ne remet à
     * jour que les valeurs vivantes — pilules du bandeau haut et
     * prochain tour. La cible observée est re-observée (PV, charges)
     * et le flux d'évènements rechargé.
     */
    /* Top bar pills, from a server re-render. Swapped as a block: the
     * malus and dodge pills, like the effect chips, are only rendered
     * while their value is not zero. */
    function refreshPills(doc) {
        var fresh = doc.querySelector('#hud-topbar .hud-pills');
        if (fresh) {
            $('#hud-topbar .hud-pills').html(fresh.innerHTML);
        }
    }

    /* Live board: the server flags the board stale when something changes
     * in the player's field of view (App\Service\Map\BoardChanges);
     * every 30 s the HUD asks, and redraws as after an action. */
    var BOARD_POLL_MS = 30000;

    function initBoardPolling() {
        setInterval(function () {
            if (document.hidden || tutorialActive() || $('#hud-action-modal').is(':visible')) {
                return;
            }
            $.getJSON('api/map/board_stale.php').done(function (data) {
                if (data && data.stale) {
                    refreshAfterAction(true);
                } else if (data && data.live !== $('#hud-topbar').attr('data-live')) {
                    /* Someone else changed our values (hit, spell,
                     * effect): only the bar needs redrawing. */
                    refreshTopBar(true);
                }
            });
        }, BOARD_POLL_MS);
    }

    /* Re-renders the page server side and copies the live values:
     * pills, board sprites, next turn. A poll is not the player coming
     * back: X-Aoo-Poll keeps index.php from starting a due turn. */
    function refreshTopBar(fromPoll) {
        return $.ajax({ url: document.location.href, cache: false, headers: fromPoll === true ? { 'X-Aoo-Poll': '1' } : {} })
            .done(function (html) {
                var doc = new DOMParser().parseFromString(html, 'text/html');

                refreshPills(doc);
                if (boardResized(doc)) {
                    applyMovedPage(doc, true);
                } else {
                    refreshBoardSprites(doc);
                }

                var freshBar = doc.getElementById('hud-topbar');
                if (freshBar) {
                    $('#hud-topbar').attr('data-live', freshBar.getAttribute('data-live'));
                }

                /* Consecrating an altar can change who controls the plan */
                var freshControl = doc.querySelector('.hud-minimap-divine-status');
                if (freshControl) {
                    $('.hud-minimap-divine-status').text(freshControl.textContent);
                    fitMinimap();
                }

                var freshTimer = doc.getElementById('next-turn-timer');
                var timer = document.getElementById('next-turn-timer');
                if (freshTimer && timer) {
                    timer.innerHTML = freshTimer.innerHTML;
                    timer.title = freshTimer.title || timer.title;
                }
            });
    }

    /* Perception sets the board's size, and every sprite's position is
     * counted from its corner: when it changes, all positions move and the
     * sprite-by-sprite diff cannot follow, so the whole board is swapped. */
    function boardResized(doc) {
        var fresh = doc.getElementById('svg-view');
        var current = document.getElementById('svg-view');

        return !!fresh && !!current
            && fresh.getAttribute('viewBox') !== (current.dataset.origViewbox || current.getAttribute('viewBox'));
    }

    function refreshAfterAction(fromPoll) {
        refreshTopBar(fromPoll);
        loadFeed('events');

        return refreshSelection();
    }

    /* Sprites du damier après une action : la bascule blessé/réparé
     * d'un bâtiment change players.avatar côté serveur — recopier les
     * href des <image> du SVG depuis le re-rendu, nœud par nœud (le
     * damier en place garde zoom et défilement). Un nœud absent du
     * re-rendu (bâtiment détruit) est retiré du damier. */
    function refreshBoardSprites(doc) {
        var freshView = doc.getElementById('svg-view');
        var currentView = document.getElementById('svg-view');
        if (!freshView || !currentView) {
            return;
        }

        /* Animated images are layers (AnimatedLayersView), not <image>s:
         * each table's group is swapped whole when it changed. */
        Array.prototype.forEach.call(freshView.querySelectorAll('.anim-layers'), function (fresh) {
            var current = document.getElementById(fresh.id);
            if (current && !fresh.isEqualNode(current)) {
                current.replaceWith(document.importNode(fresh, true));
            }
        });
        applyAnimationQuality();
        fixWebkitAnimLayers();

        /* Sprites drawn by the server (data-table), and the race borders
         * that follow them. Not #go-img / #destroy-img: the client places them. */
        var paths = {};
        $(currentView).find('image[id][data-table], rect[id$="-race"], text[id$="-mark"]').each(function () {
            var fresh = freshView.querySelector('[id="' + this.id + '"]');
            if (!fresh) {
                this.remove();
                return;
            }
            /* What the server sets, position included: a character moving
             * within sight keeps its id. Classes stay, the client adds some. */
            var freshHref = fresh.getAttribute('href') || fresh.getAttribute('xlink:href');
            var currentHref = this.getAttribute('href') || this.getAttribute('xlink:href');
            if (freshHref !== null && freshHref !== currentHref) {
                this.setAttribute('href', freshHref);
                this.setAttribute('xlink:href', freshHref);
            }
            var walker = /^players(-?\d+)$/.exec(this.id);
            if (walker && fresh.getAttribute('data-coords') !== this.getAttribute('data-coords')) {
                paths[walker[1]] = [this, fresh].map(function (img) {
                    return img.getAttribute('data-coords').split(',').map(Number);
                });
            }
            ['x', 'y', 'width', 'height', 'transform', 'style', 'data-coords'].forEach(function (name) {
                var value = fresh.getAttribute(name);
                if (value !== null && value !== this.getAttribute(name)) {
                    this.setAttribute(name, value);
                }
            }, this);
        });
        /* What a monster is doing now: its mark goes right after it */
        Array.prototype.forEach.call(freshView.querySelectorAll('text[id$="-mark"]'), function (fresh) {
            var sprite = document.getElementById(fresh.id.replace(/-mark$/, ''));
            var mark = document.getElementById(fresh.id);
            if (mark && !fresh.isEqualNode(mark)) {
                mark.replaceWith(document.importNode(fresh, true));
            } else if (sprite && !mark) {
                sprite.after(document.importNode(fresh, true));
            }
        });
        /* An action's answer gives the cells walked; the board alone only tells both ends */
        var walked = window.hudMonsterPaths || {};
        delete window.hudMonsterPaths;
        Object.keys(paths).forEach(function (id) {
            paths[id] = walked[id] || paths[id];
        });
        walkSprites(paths, []);

        /* Les images SANS id — éléments posés (sang, traces, ressources…)
         * — apparaissent aussi PENDANT une action : le sang d'une attaque
         * coule sur la case sans attendre un déplacement. Diff par
         * (table, coords, href) avec multiplicité ; chaque nouveau nœud
         * reprend la place que le re-rendu lui donne — devant le premier
         * sprite À id qui le SUIT là-bas (l'ordre du SVG est l'ordre de
         * peinture, et les tuiles portent aussi un id : ancrer sur le
         * premier image[id] du damier glissait le sang SOUS le sol). */
        var plainKey = function (img) {
            return (img.getAttribute('data-table') || '') + '|'
                + (img.getAttribute('data-coords') || '') + '|'
                + (img.getAttribute('href') || img.getAttribute('xlink:href') || '');
        };

        var byKey = {};
        Array.prototype.forEach.call(currentView.querySelectorAll('image:not([id])'), function (img) {
            var key = plainKey(img);
            (byKey[key] = byKey[key] || []).push(img);
        });

        var anchorFor = function (freshImg) {
            for (var n = freshImg.nextElementSibling; n; n = n.nextElementSibling) {
                if (n.localName === 'image' && n.id) {
                    var onBoard = currentView.querySelector('image[id="' + n.id + '"]');
                    if (onBoard) {
                        return onBoard;
                    }
                }
            }
            return null;
        };

        Array.prototype.forEach.call(freshView.querySelectorAll('image:not([id])'), function (img) {
            var key = plainKey(img);
            if (byKey[key] && byKey[key].length) {
                byKey[key].shift(); /* déjà sur le damier */
                return;
            }
            var clone = img.cloneNode(true);
            var anchor = anchorFor(img);
            if (anchor) {
                anchor.parentNode.insertBefore(clone, anchor);
            } else {
                currentView.appendChild(clone);
            }
        });

        /* Restants : disparus du re-rendu (élément consommé, nettoyé). */
        Object.keys(byKey).forEach(function (key) {
            byKey[key].forEach(function (img) { img.remove(); });
        });

        /* Sprites with an id new to the board (a character walking into
         * view), placed where the fresh render paints them. */
        Array.prototype.forEach.call(freshView.querySelectorAll('image[id][data-table], rect[id$="-race"]'), function (img) {
            if (currentView.querySelector('[id="' + img.id + '"]')) {
                return;
            }
            var clone = img.cloneNode(true);
            var anchor = anchorFor(img);
            if (anchor) {
                anchor.parentNode.insertBefore(clone, anchor);
            } else {
                currentView.appendChild(clone);
            }
        });

        /* Passage lives on the grid cells' data-blocked, not in a sprite:
         * a door opened or shut changes nothing else on the board. */
        var freshBlocked = {};
        Array.prototype.forEach.call(freshView.querySelectorAll('.case[data-blocked]'), function (cell) {
            freshBlocked[cell.getAttribute('data-coords')] = true;
        });
        Array.prototype.forEach.call(currentView.querySelectorAll('.case[data-coords]'), function (cell) {
            if (freshBlocked[cell.getAttribute('data-coords')]) {
                cell.setAttribute('data-blocked', '1');
            } else {
                cell.removeAttribute('data-blocked');
            }
        });
        redrawBlockedMarkers();
    }

    /* Re-observe la sélection courante : PV, charges, message du
     * jour… — utilisée après une action et par le bouton de
     * rafraîchissement du panneau latéral. */
    /* Resolves once the observed tile's panel is redrawn; at once when
     * nothing is selected. */
    function refreshSelection() {
        /* An action can change any tile's card: drop every cached one. */
        window.clickedCases = [];

        var selCoords = aooStore.get('hudSelCoords');
        if (!selCoords) {
            return $.Deferred().resolve();
        }
        var payload = { coords: selCoords };
        var selEntity = aooStore.get('hudSelEntity');
        if (selEntity) {
            payload.entity = selEntity;
        }
        return $.post('observe.php', payload, function (data) {
            $('#ajax-data').html(data);
        });
    }

    /*
     * Rafraîchit la vue après un déplacement SANS recharger la page
     * (appelé par js/view.js à la place du reload quand le HUD est
     * actif) : re-rend la page côté serveur et ne remplace que les
     * régions qui changent — damier, position, minimap, pilules de
     * caracs. Zoom conservé, défilement recentré sur la nouvelle case.
     */
    window.hudRefreshAfterMove = function () {
        $.ajax({ url: document.location.href, cache: false })
            .done(function (html) {
                if (!applyMovedPage(new DOMParser().parseFromString(html, 'text/html'))) {
                    return;
                }

                /* Un déplacement journalise (move — et les actions qu'il
                 * démarre : creuser…) : le flux d'évènements se recharge
                 * comme après une action, sinon l'évènement n'apparaît
                 * qu'au prochain rafraîchissement manuel. */
                loadFeed('events');
            })
            .fail(function () {
                document.location.reload();
            });
    };

    /* go.php's HUD response (App\View\Hud\MoveResponseView): the board came
     * with the step. The new cell's panel and the feed are asked for apart,
     * in parallel, the feed only when something new may show in it.
     * onApplied runs once the board is in place. */
    window.hudApplyMove = function (data, onApplied) {
        if (data.death) {
            document.location.reload();
            return;
        }

        if (boardSlide) {
            clearStepPending(boardSlide);
        }
        /* After the slide started on the click, never in the middle of it */
        if (boardSlide && boardSlide.running) {
            boardSlide.finished.then(function () {
                window.hudApplyMove(data, onApplied);
            });
            return;
        }
        var doc = new DOMParser().parseFromString('<!doctype html><body>' + data.board, 'text/html');
        movedBiome = '';
        /* A tilted board goes flat for the redraw, and tilts again on the new one */
        var projection = window.levelProjection;
        var before = ($('#current-player-avatar').attr('data-coords') || '').split(',').map(Number);
        if (projection) {
            projection.beforeRedraw();
        }
        if (!applyMovedPage(doc, false, data.paths)) {
            return;
        }
        if (projection) {
            var after = ($('#current-player-avatar').attr('data-coords') || '').split(',').map(Number);
            projection.afterRedraw([after[0] - before[0], after[1] - before[1]]);
        }
        var biomeLines = data.biome || [];

        if (onApplied) {
            onApplied();
        }

        if (data.feedChanged) {
            loadFeed('events');
        }

        /* One message per step, never two at once: what the cell's element
         * took (lava, mud…) opens a window, and the biome crossed joins it;
         * without it, the biome shows in the fading banner. */
        if (data.notice) {
            var biomePart = (movedBiome !== '' ? '<b>' + $('<span>').text(movedBiome).html() + '</b>\n' : '') + biomeLines.join('\n');
            aooAlert((biomePart !== '' ? biomePart + '\n' : '') + data.notice, { html: true });
        } else {
            showBiomeBanner(movedBiome, biomeLines);
        }
    };

    /* The board slides one cell as soon as « Aller » is clicked, without
     * waiting for go.php: everything but the rulers goes into a translated
     * group, the player's own sprites take the opposite translation and stay
     * at the centre. The incoming strip shows the ground until the
     * response's board replaces the whole group (applyMovedPage); a refusal
     * slides it back (hudSlideBack). */
    var boardSlide = null;

    /* The player's own sprites, which stay at the centre while the board
     * slides: the avatar, its shadow written just before it, and the race
     * border named after the shadow. Not by position: a building anchored
     * on the player's cell shares it. */
    function ownSprites(avatar) {
        var sprites = [avatar];
        var shadow = avatar.previousElementSibling;
        if (shadow && /-shadow$/.test(shadow.id)) {
            sprites.push(shadow);
            var race = document.getElementById(shadow.id.replace(/-shadow$/, '-race'));
            if (race) {
                sprites.push(race);
            }
        }
        return sprites;
    }

    /* The tutorial's frames and lit areas belong to cells but are drawn over
     * the page: put back on them at each frame, as long as the board moves. */
    function tutorialFollows(slide) {
        if (!window.tutorialUI || !window.tutorialUI.isActive) {
            return;
        }
        window.tutorialUI.highlighter.updatePositions();
        if (slide.playState === 'running') {
            requestAnimationFrame(function () {
                tutorialFollows(slide);
            });
        }
    }

    window.hudSlideBoard = function (target) {
        var svg = document.getElementById('svg-view');
        var avatar = document.getElementById('current-player-avatar');
        /* No slide on a tilted board (js/level-projection.js) */
        if (!svg || !avatar || boardSlide || (window.levelProjection && window.levelProjection.isOn())) {
            return;
        }
        var to = target.split(',');
        var from = avatar.getAttribute('data-coords').split(',');
        var dx = (from[0] - to[0]) * 50;
        var dy = (to[1] - from[1]) * 50;
        var off = false;
        try {
            off = localStorage.getItem(ANIMATION_QUALITY_KEY) === 'off';
        } catch (e) {
            off = false;
        }

        var g = document.createElementNS('http://www.w3.org/2000/svg', 'g');
        Array.prototype.slice.call(svg.childNodes).forEach(function (n) {
            if (n.id !== 'hud-svg-coords') {
                g.appendChild(n);
            }
        });
        svg.insertBefore(g, svg.firstChild);

        var moving = [[g, dx, dy]];
        ownSprites(avatar).forEach(function (sprite) {
            moving.push([sprite, -dx, -dy]);
        });
        /* The ⛔ signs are out of the SVG: in screen pixels, not in the
         * board's units */
        var scale = svg.getBoundingClientRect().width / svg.viewBox.baseVal.width;
        $('.blocked-tile-marker').each(function () {
            moving.push([this, dx * scale, dy * scale]);
        });
        var anims = moving.map(function (m) {
            return m[0].animate(
                [{ transform: 'translate(0px, 0px)' }, { transform: 'translate(' + m[1] + 'px, ' + m[2] + 'px)' }],
                { duration: off ? 0 : 200, easing: 'ease-out', fill: 'forwards' }
            );
        });
        boardSlide = {
            group: g, anims: anims, running: true, finished: anims[0].finished,
            pending: setTimeout(function () {
                showStepPending(svg, avatar, off);
            }, 600)
        };
        tutorialFollows(anims[0]);
        /* Rejected when a refusal cancels the slide: nothing to do then */
        boardSlide.finished.then(function () {
            if (boardSlide && boardSlide.group === g) {
                boardSlide.running = false;
            }
        }, function () {});
    };

    /* The server is slow to answer the step: a small gear on the player's
     * cell, outside the sliding group, until the response or a refusal. */
    function showStepPending(svg, avatar, still) {
        var gear = document.createElementNS('http://www.w3.org/2000/svg', 'image');
        gear.id = 'hud-step-pending';
        gear.setAttribute('href', 'img/ui/view/gear.webp');
        gear.setAttribute('width', 20);
        gear.setAttribute('height', 20);
        gear.setAttribute('x', parseFloat(avatar.getAttribute('x')) + 30);
        gear.setAttribute('y', avatar.getAttribute('y'));
        gear.setAttribute('pointer-events', 'none');
        gear.style.transformBox = 'fill-box';
        gear.style.transformOrigin = 'center';
        svg.appendChild(gear);
        if (!still) {
            gear.animate([{ transform: 'rotate(0deg)' }, { transform: 'rotate(360deg)' }], { duration: 1000, iterations: Infinity });
        }
    }

    function clearStepPending(slide) {
        clearTimeout(slide.pending);
        var gear = document.getElementById('hud-step-pending');
        if (gear) {
            gear.remove();
        }
    }

    window.hudSlideBack = function () {
        if (!boardSlide) {
            return;
        }
        var slide = boardSlide;
        boardSlide = null;
        clearStepPending(slide);
        var undo = function () {
            slide.anims.forEach(function (a) {
                a.cancel();
            });
            if (slide.group.isConnected) {
                slide.group.replaceWith.apply(slide.group, Array.prototype.slice.call(slide.group.childNodes));
            }
            redrawBlockedMarkers();
        };
        /* Not started yet: reverse() would play it from its end */
        if (!slide.anims[0].currentTime) {
            undo();
            return;
        }
        slide.anims.forEach(function (a) {
            a.reverse();
        });
        tutorialFollows(slide.anims[0]);
        slide.anims[0].finished.then(undo);
    };

    /* Puts the fresh board in place of the current one, reusing the <image>
     * nodes both share — same id, or same table, world cell and picture:
     * a reused node keeps its decoded picture, so a step does not repaint
     * the whole board. The fresh attributes are copied onto it, and the
     * result must equal the fresh render node for node, else the plain
     * swap. */
    function swapBoard(current, freshMap) {
        var key = function (img) {
            return (img.id || '') + '|' + (img.getAttribute('data-table') || '') + '|'
                + (img.getAttribute('data-coords') || '') + '|'
                + (img.getAttribute('href') || img.getAttribute('xlink:href') || '');
        };

        var pool = {};
        Array.prototype.forEach.call(current.getElementsByTagName('image'), function (img) {
            var k = key(img);
            (pool[k] = pool[k] || []).push(img);
        });

        var fresh = document.importNode(freshMap, true);
        Array.prototype.slice.call(fresh.getElementsByTagName('image')).forEach(function (img) {
            var old = img.hasChildNodes() ? null : (pool[key(img)] || []).shift();
            if (!old || old.hasChildNodes()) {
                return;
            }
            Array.prototype.slice.call(old.attributes).forEach(function (a) {
                if (!img.hasAttributeNS(a.namespaceURI, a.localName)) {
                    old.removeAttributeNS(a.namespaceURI, a.localName);
                }
            });
            /* Only what changed: rewriting an unchanged href still makes
             * the browser reprocess the image. */
            Array.prototype.forEach.call(img.attributes, function (a) {
                if (old.getAttributeNS(a.namespaceURI, a.localName) !== a.value) {
                    old.setAttributeNS(a.namespaceURI, a.name, a.value);
                }
            });
            img.replaceWith(old);
        });

        /* The same weather after the step: the layer already running stays,
         * so its animation does not start over at every step */
        /* The weather's motion and image: the browser rewrites the style
         * string it applied, and the HUD moves a running animation out of it */
        var skyKey = function (sky) {
            var layer = sky.querySelector('div');
            return (sky.querySelector('style') || {}).textContent + '|' + (layer ? layer.style.backgroundImage : '');
        };
        var oldSky = current.querySelector('.view-mask');
        /* Taken out of the page, an element restarts its animations: their
         * place is noted here and given back once the layer is in again */
        var skyClock = oldSky && oldSky.getAnimations
            ? oldSky.getAnimations({ subtree: true }).map(function (a) { return a.currentTime; }) : [];
        var skyAt = performance.now();

        if (fresh.isEqualNode(freshMap)) {
            current.replaceChildren.apply(current, Array.prototype.slice.call(fresh.childNodes));
        } else {
            current.innerHTML = freshMap.innerHTML;
        }

        var newSky = current.querySelector('.view-mask');
        if (oldSky && newSky && skyKey(oldSky) === skyKey(newSky)) {
            oldSky.setAttribute('style', newSky.getAttribute('style') || '');
            newSky.replaceWith(oldSky);
            var late = performance.now() - skyAt;
            oldSky.getAnimations({ subtree: true }).forEach(function (a, i) {
                if (skyClock[i] !== null && skyClock[i] !== undefined) {
                    a.currentTime = skyClock[i] + late;
                }
            });
        }
    }

    /* After a one-cell step, the new board starts where the old one stood
     * and slides into place in one movement; the player's own sprites take
     * the opposite translation and stay at the centre. The incoming strip
     * is already drawn: the response carries it. The outgoing strip is the
     * old board's images whose cells left the view (before: the old
     * board's images), plus its element layers (layers: one masked block
     * per layer, not per cell) clipped to that strip, kept on the trailing
     * edge until the slide ends.
     * The slide starts once the swapped board has been painted: that
     * frame is the slow one, the movement would be over before it shows. */
    function slideIn(from, before, layers) {
        var svg = document.getElementById('svg-view');
        var avatar = document.getElementById('current-player-avatar');
        /* A tilted board slides its own way (js/level-projection.js) */
        if (window.levelProjection && window.levelProjection.isStepping()) {
            return;
        }
        var off = false;
        try {
            off = localStorage.getItem(ANIMATION_QUALITY_KEY) === 'off';
        } catch (e) {
            off = false;
        }
        if (!svg || !avatar || !from || off) {
            return;
        }
        var to = avatar.getAttribute('data-coords').split(',');
        var dx = (to[0] - from[0]) * 50;
        var dy = (from[1] - to[1]) * 50;
        if ((!dx && !dy) || Math.abs(dx) > 50 || Math.abs(dy) > 50) {
            return;
        }

        var ns = 'http://www.w3.org/2000/svg';
        var g = document.createElementNS(ns, 'g');
        Array.prototype.slice.call(svg.childNodes).forEach(function (n) {
            if (n.id !== 'hud-svg-coords') {
                g.appendChild(n);
            }
        });
        svg.insertBefore(g, svg.firstChild);

        /* The outgoing strip stays where it stood, outside the sliding
         * group, and leaves with its own animation: moved into the new
         * board it would sit at negative coordinates, which Firefox and
         * Chrome on the GPU leave unpainted on the left and top edges. */
        var inView = {};
        Array.prototype.forEach.call(g.getElementsByTagName('image'), function (img) {
            inView[img.getAttribute('data-coords')] = true;
        });
        var outgoing = document.createElementNS(ns, 'g');
        before.forEach(function (img) {
            var coords = img.getAttribute('data-coords');
            if (coords && !img.isConnected && !inView[coords]) {
                outgoing.appendChild(img);
            }
        });
        /* The old layers' masks share their ids with the new ones */
        layers.forEach(function (layer) {
            $(layer).find('[id]').addBack().each(function () {
                this.id += '-out';
            });
            $(layer).find('[mask]').each(function () {
                this.setAttribute('mask', this.getAttribute('mask').replace(/\)$/, '-out)'));
            });
            outgoing.appendChild(layer);
        });
        var vb = (svg.dataset.origViewbox || svg.getAttribute('viewBox')).split(/[ ,]+/).map(Number);
        var w = vb[2];
        var h = vb[3];
        var clip = document.createElementNS(ns, 'clipPath');
        clip.id = 'slide-outgoing';
        [
            dx ? [dx > 0 ? vb[0] - w : vb[0] + w + dx, vb[1] - h, w + Math.abs(dx), 3 * h] : null,
            dy ? [vb[0] - w, dy > 0 ? vb[1] - h : vb[1] + h + dy, 3 * w, h + Math.abs(dy)] : null
        ].forEach(function (r) {
            if (r) {
                var rect = document.createElementNS(ns, 'rect');
                ['x', 'y', 'width', 'height'].forEach(function (a, i) {
                    rect.setAttribute(a, r[i]);
                });
                clip.appendChild(rect);
            }
        });
        outgoing.appendChild(clip);
        outgoing.setAttribute('clip-path', 'url(#slide-outgoing)');
        svg.insertBefore(outgoing, g.nextSibling);

        var translate = function (x, y) {
            return 'translate(' + x + 'px, ' + y + 'px)';
        };
        var moving = [[g, translate(dx, dy), translate(0, 0)], [outgoing, translate(0, 0), translate(-dx, -dy)]];
        ownSprites(avatar).forEach(function (sprite) {
            moving.push([sprite, translate(-dx, -dy), translate(0, 0)]);
        });
        moving.forEach(function (m) {
            m[0].style.transform = m[1];
        });

        requestAnimationFrame(function () {
            requestAnimationFrame(function () {
                var anim;
                moving.forEach(function (m) {
                    m[0].style.transform = '';
                    anim = m[0].animate([{ transform: m[1] }, { transform: m[2] }], { duration: 200, easing: 'ease-out' });
                });
                anim.onfinish = function () {
                    outgoing.remove();
                    g.replaceWith.apply(g, Array.prototype.slice.call(g.childNodes));
                };
            });
        });
    }

    /* Characters that walked while the board was redrawn cover their path
     * cell by cell, at the pace of the player's own step.
     * paths: character id => [[x, y], …], from the cell left to the new one;
     * before: the old board's images, to show one that walks out of sight. */
    var STEP_MS = 350;
    var STEP_HOLD = 0.4; /* share of a step spent still on the cell reached */

    function walkSprites(paths, before) {
        var avatar = document.getElementById('current-player-avatar');
        var projection = window.levelProjection;
        var off = false;
        try {
            off = localStorage.getItem(ANIMATION_QUALITY_KEY) === 'off';
        } catch (e) {
            off = false;
        }
        if (!avatar || off || (projection && (projection.isOn() || projection.isStepping()))) {
            return;
        }
        var here = avatar.getAttribute('data-coords').split(',');
        Object.keys(paths).forEach(function (id) {
            var path = paths[id];
            var end = path[path.length - 1];
            var name = 'players' + id;
            var sprites = [name, name + '-shadow', name + '-race', name + '-mark'].map(function (one) {
                return document.getElementById(one);
            }).filter(Boolean);
            var gone = !sprites.length;
            if (gone) {
                sprites = before.filter(function (img) {
                    return img.id === name || img.id === name + '-shadow';
                });
                sprites.forEach(function (img) {
                    img.setAttribute('x', Number(avatar.getAttribute('x')) + (end[0] - here[0]) * 50);
                    img.setAttribute('y', Number(avatar.getAttribute('y')) + (here[1] - end[1]) * 50);
                    avatar.parentNode.appendChild(img);
                });
            }
            /* A path of two cells may be a straight line over several */
            var cells = Math.max(path.length - 1, Math.abs(end[0] - path[0][0]), Math.abs(end[1] - path[0][1]));
            /* Each cell twice: reached, then held a moment before the next step */
            var frames = [];
            path.forEach(function (cell, i) {
                var at = 'translate(' + (cell[0] - end[0]) * 50 + 'px, ' + (end[1] - cell[1]) * 50 + 'px)';
                if (i > 0) {
                    frames.push({ transform: at, offset: (i - STEP_HOLD) / (path.length - 1) });
                }
                if (i < path.length - 1) {
                    frames.push({ transform: at, offset: i / (path.length - 1) });
                }
            });
            sprites.forEach(function (sprite) {
                sprite.animate(frames, { duration: STEP_MS * cells }).onfinish = function () {
                    if (gone) {
                        sprite.remove();
                    }
                };
            });
        });
    }

    /* Swaps in the moved page's board, position, minimap and top bar pills;
     * view.js then asks for the new cell's panel. keepSelection leaves the
     * observed cell's panel and its stored coordinates alone. False when
     * the page has to be reloaded instead. */
    /* The new top biome's name after a step ('' when it did not change),
     * set by applyMovedPage for hudApplyMove. */
    var movedBiome = '';

    /* After a step without a window: the name of the new top biome and what
     * the biomes changed (effects gained or ended), over the board, fading
     * out. The log keeps the whole story; leaving every biome shows only
     * the lines. Fixed over the view, in its upper third: the character
     * stays visible in the middle, and the board scrolling does not carry
     * it away. */
    function showBiomeBanner(name, lines) {
        var view = document.getElementById('game-map');
        if ((name === '' && lines.length === 0) || !view) {
            return;
        }
        var rect = view.getBoundingClientRect();
        $('.hud-biome-banner').remove();
        var banner = $('<div class="hud-biome-banner" role="status"></div>')
            .css({ left: rect.left + rect.width / 2, top: rect.top + rect.height / 3 });
        if (name !== '') {
            banner.append($('<div class="hud-biome-banner-name"></div>').text(name));
        }
        lines.forEach(function (line) {
            /* Rendered by the server (RuleMessageView): the admin's text is escaped there */
            banner.append($('<div class="hud-biome-banner-line"></div>').html(line));
        });
        /* Lines take longer to read than a name */
        var duration = lines.length ? 6000 : 3000;
        banner.css('animation-duration', duration + 'ms');
        $('body').append(banner);
        setTimeout(function () {
            banner.remove();
        }, duration);
    }

    function applyMovedPage(doc, keepSelection, paths) {
        var freshMap = doc.getElementById('game-map');
        var current = document.getElementById('game-map');
        if (!freshMap || !current) {
            document.location.reload();
            return false;
        }

        /* Already slid on the click: the response's board lands in place */
        var from = boardSlide ? null : $('#current-player-avatar').attr('data-coords');
        if (boardSlide) {
            boardSlide.anims.forEach(function (a) {
                a.cancel();
            });
        }
        boardSlide = null;
        var layers = $(current).find('.anim-layers').detach().get();
        var before = Array.prototype.slice.call(current.getElementsByTagName('image'));
        swapBoard(current, freshMap);
        current.setAttribute('data-map-hash', freshMap.getAttribute('data-map-hash') || '');
        applyAnimationQuality();
        fixWebkitAnimLayers();

        var biomeBefore = $('#hud-location .hud-biome').text();
        ['hud-location', 'hud-minimap'].forEach(function (id) {
            var fresh = doc.getElementById(id);
            var el = document.getElementById(id);
            if (fresh && el) {
                el.innerHTML = fresh.innerHTML;
            }
        });
        movedBiome = biomeBefore === $('#hud-location .hud-biome').text() ? '' : $('#hud-location .hud-biome').text().replace(/^\s*·\s*/, '');

        /* Top bar pills (A, Mvt…): only their container is redrawn,
         * the rest of the bar keeps its handlers. */
        refreshPills(doc);

        /* Sélection et actions de l'ancienne case : obsolètes, sauf quand
         * le joueur reste où il est (la perception a changé le damier) :
         * les coordonnées de la case ne bougent pas. */
        if (!keepSelection) {
            $('#ajax-data').empty();
            $('#hud-actions').empty();
            aooStore.remove('hudSelCoords');
        }
        window.clickedCases = [];

        /* Les gestionnaires du SVG sont morts avec l'ancien
         * balisage : re-liaison (js/view.js). */
        if (typeof window.bindMapView === 'function') {
            window.bindMapView(false);
        }

        fitMinimap();
        fitDamier();
        buildMapRulers();
        centerMap();
        /* Before the slide: the signs are placed from the cells' positions */
        redrawBlockedMarkers();
        slideIn(from && from.split(','), before, layers);
        walkSprites(paths || {}, before);
        renderIdleSelection();

        return true;
    }

    /*
     * Calques d'affichage de la carte (popover boussole, façon applis
     * de carto) : chaque bascule flippe son option joueur via
     * account.php. showBlockedTiles s'applique à chaud ; les calques
     * rendus côté serveur (indices de race, grille, masques)
     * rechargent la vue.
     */
    function initMapLayers() {
        $('#hud-layers-btn').on('click', function (e) {
            e.stopPropagation();
            var pop = document.getElementById('hud-layers-pop');
            pop.hidden = !pop.hidden;
            /* The popover grows upwards from its medallion: on a short
             * screen it keeps to the room under the top bar and scrolls */
            if (!pop.hidden) {
                var topbar = document.getElementById('hud-topbar');
                var ceiling = topbar ? topbar.getBoundingClientRect().bottom : 0;
                pop.style.maxHeight = Math.max(120, this.getBoundingClientRect().bottom - ceiling - 8) + 'px';
            }
        });

        $(document).on('click', function (e) {
            if (!$(e.target).closest('#hud-layers').length) {
                $('#hud-layers-pop').prop('hidden', true);
            }
        });

        $('#hud-layers-pop').on('click', '.hud-layer[data-option]', function () {
            var $layer = $(this);
            var option = $layer.data('option');
            var willBeOn = !$layer.hasClass('hud-layer--on');

            $.post('account.php', { option: option })
                .done(function () {
                    window.hudApplyBoardOption(option, willBeOn);
                });
        });
    }

    /*
     * WebKit (Safari, and every browser on iOS) applies no SVG mask to a
     * <foreignObject>, and leaves its composited content out of the board's
     * scaling: an animated layer (AnimatedLayersView) then covered the whole
     * board at twice the size of a cell. There, each layer becomes plain SVG
     * under the same mask: ONE rect filled with its texture as a pattern
     * (turned like the layer), so a frame repaints one element per layer,
     * not one per cell. A sliding texture stands still; GIF and WebP play.
     */
    var IS_WEBKIT = /iP(hone|ad|od)/.test(navigator.userAgent)
        || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1)
        || /^((?!chrome|chromium|crios|android|edg|fxios).)*safari/i.test(navigator.userAgent);

    function fixWebkitAnimLayers() {
        if (!IS_WEBKIT) {
            return;
        }
        var NS = 'http://www.w3.org/2000/svg';
        /* By tag name, not by selector: WebKit's selectors miss camelCase
         * SVG names such as foreignObject. Copied: the loop replaces them. */
        var layers = Array.prototype.slice.call(document.getElementsByTagName('foreignObject')).filter(function (fo) {
            return fo.hasAttribute('mask') && fo.closest('.anim-layers');
        });
        layers.forEach(function (fo) {
            try {
                convertWebkitAnimLayer(fo, NS);
            } catch (e) {
                /* One layer that will not convert keeps the others converting */
            }
        });
    }

    function convertWebkitAnimLayer(fo, NS) {
        var maskRef = fo.getAttribute('mask');
        var id = (maskRef.match(/#([^)]+)\)/) || [])[1];
        var mask = id ? document.getElementById(id) : null;
        var texture = fo.querySelector('.anim-layer-texture');
        var url = texture ? (texture.style.backgroundImage.match(/url\(["']?(.*?)["']?\)$/) || [])[1] : null;
        if (!mask || !url) {
            return;
        }
        var frame = fo.querySelector('.anim-layer-frame');
        var turn = frame ? (frame.style.transform.match(/rotate\((-?[\d.]+)deg\)/) || [])[1] : null;
        var box = fo.firstElementChild;
        var t = parseFloat(mask.firstElementChild ? mask.firstElementChild.getAttribute('width') : 50) || 50;

        /* Cells sit on the board grid, so a t x t pattern from the
         * layer's corner lands on them */
        var pattern = document.createElementNS(NS, 'pattern');
        pattern.setAttribute('id', 'webkit-' + id);
        pattern.setAttribute('patternUnits', 'userSpaceOnUse');
        pattern.setAttribute('width', t);
        pattern.setAttribute('height', t);
        var img = document.createElementNS(NS, 'image');
        img.setAttribute('href', url);
        img.setAttribute('width', t);
        img.setAttribute('height', t);
        if (turn) {
            img.setAttribute('transform', 'rotate(' + turn + ' ' + (t / 2) + ' ' + (t / 2) + ')');
        }
        pattern.appendChild(img);
        var defs = document.createElementNS(NS, 'defs');
        defs.appendChild(pattern);

        var rect = document.createElementNS(NS, 'rect');
        rect.setAttribute('width', fo.getAttribute('width'));
        rect.setAttribute('height', fo.getAttribute('height'));
        rect.setAttribute('fill', 'url(#webkit-' + id + ')');
        rect.setAttribute('mask', maskRef);
        rect.setAttribute('pointer-events', 'none');
        rect.setAttribute('opacity', box && box.style.opacity !== '' ? box.style.opacity : '1');

        fo.replaceWith(defs, rect);
    }

    /*
     * Animation quality of the board, per browser: positions per second
     * of the sliding layers and the weather mask ('smooth' = every frame,
     * 'off' = still). The server renders the default (12); each motion
     * carries its duration and its keyframe intervals (data-segments),
     * so the step count is rebuilt here from the chosen rate.
     */
    var ANIMATION_QUALITY_KEY = 'aoo-animation-quality';

    function applyAnimationQuality(quality) {
        if (quality === undefined) {
            try {
                quality = localStorage.getItem(ANIMATION_QUALITY_KEY);
            } catch (e) {
                quality = null;
            }
        }
        var $menus = $('.anim-quality');
        quality = quality || String($menus.data('default') || 12);

        /* Quality ladder: lit rate (the only one in the tab order), its hint */
        $menus.each(function () {
            var $rates = $(this).find('[data-quality]');
            var $chosen = $rates.filter('[data-quality="' + quality + '"]');
            $rates.attr({ 'aria-checked': 'false', tabindex: '-1' });
            $chosen.attr({ 'aria-checked': 'true', tabindex: '0' });
            $(this).find('.anim-quality-hint').text($chosen.data('hint') || '');
        });

        /* The ladder's water swatch follows the same rate as the board */
        Array.prototype.forEach.call(document.querySelectorAll('.anim-layer-move, .view-mask-scroll, .anim-quality-preview-move'), function (el) {
            el.style.animationPlayState = quality === 'off' ? 'paused' : '';
            if (quality === 'off') {
                return;
            }
            if (quality === 'smooth') {
                el.style.animationTimingFunction = 'linear';
                return;
            }
            var seconds = parseFloat(el.style.animationDuration || getComputedStyle(el).animationDuration) || 1;
            var segments = parseInt(el.dataset.segments, 10) || 1;
            el.style.animationTimingFunction = 'steps(' + Math.max(1, Math.round(seconds * Number(quality) / segments)) + ')';
        });

        /* An image that animates itself (GIF, animated WebP) cannot be
         * paused: off, its still version replaces it */
        Array.prototype.forEach.call(document.querySelectorAll('.anim-layer-self[data-still]'), function (el) {
            el.dataset.animated = el.dataset.animated || el.style.backgroundImage;
            el.style.backgroundImage = quality === 'off' ? 'url("' + el.dataset.still + '")' : el.dataset.animated;
        });
    }

    function chooseAnimationQuality(quality) {
        try {
            localStorage.setItem(ANIMATION_QUALITY_KEY, quality);
        } catch (e) { /* private mode: applies to this page only */ }
        applyAnimationQuality(quality);
    }

    $(document).on('click', '.anim-quality [data-quality]', function () {
        chooseAnimationQuality(this.dataset.quality);
    });

    /* Radio group keys: arrows move the choice along the ladder */
    $(document).on('keydown', '.anim-quality [data-quality]', function (e) {
        var step = { ArrowRight: 1, ArrowDown: 1, ArrowLeft: -1, ArrowUp: -1 }[e.key];
        if (!step) {
            return;
        }
        e.preventDefault();
        var $rates = $(this).closest('.anim-quality').find('[data-quality]');
        var next = $rates.get(($rates.index(this) + step + $rates.length) % $rates.length);
        chooseAnimationQuality(next.dataset.quality);
        next.focus();
    });

    /* Options d'affichage du plateau — liste partagée entre le popover
     * de calques et les options du panneau Profil (js/account.js). */
    var BOARD_OPTIONS = ['raceHint', 'raceHintMax', 'showBlockedTiles', 'hideGrid', 'noMask', 'hideBoardCoords', 'hideBuildingsLayer', 'hideStructureBorders', 'hideReachRadar'];

    /*
     * Applique côté client une option de plateau que le serveur vient
     * de basculer : synchronise le popover de calques (buildMapRulers
     * lit son état), applique à chaud ce qui peut l'être, recharge la
     * vue sinon (les panneaux persistent). Renvoie false pour une
     * option étrangère au plateau — l'appelant garde alors son
     * comportement. Exposée : le panneau Profil rafraîchit ainsi le
     * plateau exactement comme le popover.
     */
    window.hudApplyBoardOption = function (option, isOn) {
        if (BOARD_OPTIONS.indexOf(option) === -1) {
            return false;
        }

        $('.hud-layer[data-option="' + option + '"]').toggleClass('hud-layer--on', isOn);

        if (option === 'showBlockedTiles') {
            window.showBlockedTiles = isOn;
            if (isOn) {
                redrawBlockedMarkers();
            } else if (typeof window.clearBlockedTileMarkers === 'function') {
                window.clearBlockedTileMarkers('blocked-tile-marker');
            }
            return true;
        }
        /* Read when an action is armed (js/reach-radar.js) */
        if (option === 'hideReachRadar') {
            window.reachRadar.clear();
            return true;
        }
        /* Bordure graduée : dessinée côté client, bascule à chaud. */
        if (option === 'hideBoardCoords') {
            buildMapRulers();
            return true;
        }
        document.location.reload();
        return true;
    };

    /*
     * Pincement sur le plateau (mobile/tactile) : le geste pilote
     * damierZoom — SEUL le plateau zoome, la page ne bouge pas
     * (touch-action pan-x pan-y sur #game-map + preventDefault du
     * geste à deux doigts ; un pincement HORS du plateau garde le
     * zoom de page natif, accessibilité oblige). rAF-throttlé :
     * setDamierZoom recale masques et marqueurs à chaque pas.
     */
    function initPinchZoom() {
        var map = document.getElementById('game-map');
        if (map) {
            window.zoomGestures(map, function () { return damierZoom; }, setDamierZoom, DAMIER_ZOOM_STEP);
        }
    }

    /*
     * ===== Tirer pour rafraîchir (mobile) =====
     *
     * La page du HUD ne défile jamais (body overflow hidden) : le
     * geste natif du navigateur ne se déclenche plus (retours joueurs
     * juillet 2026). Réimplémenté à la main : tirer vers le bas d'un
     * doigt depuis une zone au repos recharge la page. Sont exclus le
     * plateau (un doigt y déplace la carte — panoramique), les
     * pincements et tout contenu déjà défilé (le geste y remonte le
     * contenu, il ne rafraîchit pas). Pas de preventDefault : rien ne
     * défile là où le geste est accepté, les listeners restent
     * passifs.
     */
    function initPullToRefresh() {
        var THRESHOLD = 80; /* px de tirage avant armement */
        var start = null;
        var armed = false;
        var $hint = null;

        function hint() {
            if (!$hint) {
                $hint = $('<div id="hud-ptr" aria-hidden="true"><span class="ra ra-cycle"></span></div>')
                    .appendTo('#hud');
            }
            return $hint;
        }

        function reset() {
            start = null;
            armed = false;
            if ($hint) {
                $hint.removeClass('hud-ptr--visible hud-ptr--armed');
            }
        }

        /* Un ancêtre a déjà défilé : le doigt remonte ce contenu. */
        function insideScrolledContent(el) {
            while (el && el !== document.body) {
                if (el.scrollTop > 0) {
                    return true;
                }
                el = el.parentElement;
            }
            return false;
        }

        /* e.touches direct pour les évènements synthétiques (tests). */
        function touchesOf(e) {
            return (e.originalEvent || e).touches || [];
        }

        $(document).on('touchstart.hudPtr', function (e) {
            start = null;
            var touches = touchesOf(e);
            if (!isMobileViewport()
                || touches.length !== 1
                || e.target.closest('#game-map')
                || insideScrolledContent(e.target)) {
                return;
            }
            start = { x: touches[0].clientX, y: touches[0].clientY };
            armed = false;
        });

        $(document).on('touchmove.hudPtr', function (e) {
            if (!start) {
                return;
            }
            var touches = touchesOf(e);
            if (touches.length !== 1) {
                reset();
                return;
            }
            var dy = touches[0].clientY - start.y;
            var dx = Math.abs(touches[0].clientX - start.x);
            /* geste franchement vertical et vers le bas uniquement */
            if (dy < 10 || dx > dy) {
                if (armed || ($hint && $hint.hasClass('hud-ptr--visible'))) {
                    armed = false;
                    hint().removeClass('hud-ptr--visible hud-ptr--armed');
                }
                return;
            }
            armed = dy >= THRESHOLD;
            hint().addClass('hud-ptr--visible')
                .toggleClass('hud-ptr--armed', armed);
        });

        $(document).on('touchend.hudPtr', function () {
            if (!start) {
                return;
            }
            var doReload = armed;
            reset();
            if (doReload) {
                document.location.reload();
            }
        });

        /* Annulation système (appel, changement d'app…) : jamais de
         * rechargement sur un geste interrompu. */
        $(document).on('touchcancel.hudPtr', reset);
    }

    function initDamierZoom() {
        $('<div id="hud-zoom">'
            + '<button id="hud-theater-btn" title="Mode théâtre : le plateau seul en scène" aria-label="Mode théâtre">⛶</button>'
            + '<button id="hud-zoom-in" title="Zoomer" aria-label="Zoomer">+</button>'
            + '<button id="hud-zoom-out" title="Dézoomer" aria-label="Dézoomer" disabled>-</button>'
            + '</div>').appendTo('#hud');

        $('#hud-zoom-in').on('click', function () {
            setDamierZoom(damierZoom * DAMIER_ZOOM_STEP);
        });
        $('#hud-zoom-out').on('click', function () {
            setDamierZoom(damierZoom / DAMIER_ZOOM_STEP);
        });
    }

    /*
     * Mode théâtre : le plateau seul en scène — rail, panneau latéral,
     * minimap et bandeaux masqués (CSS .hud--theater), sélection et
     * actions en nappes flottantes sur le plateau. Persisté par onglet
     * pour survivre aux rechargements qui restent (calques…).
     */
    function setTheaterMode(on) {
        $('#hud').toggleClass('hud--theater', on);
        $('#hud-theater-btn')
            .attr('title', on
                ? 'Quitter le mode théâtre'
                : 'Mode théâtre : le plateau seul en scène');
        aooStore.set('hudTheater', on ? '1' : '0');

        /* Le cadre du damier change de taille : tout se recale. */
        fitDamier();
        centerMap();
        buildMapRulers();
        redrawBlockedMarkers();
    }

    function initTheaterMode() {
        $('#hud-theater-btn').on('click', function () {
            setTheaterMode(!$('#hud').hasClass('hud--theater'));
        });

        /* Poignée du volet discussions (mdj / évènements) : au théâtre
         * on regarde aussi ce que les gens disent — ouvrable/fermable,
         * persisté par onglet comme le mode lui-même. Elle rejoint la
         * pile de médaillons du plateau, au-dessus du zoom. */
        $('<button id="hud-theater-chat-btn" title="Discussions" aria-label="Discussions">'
            + '<span class="ra ra-speech-bubbles"></span></button>').prependTo('#hud-zoom');

        $('#hud-theater-chat-btn').on('click', function () {
            var on = !$('#hud').hasClass('hud--theater-chat');
            $('#hud').toggleClass('hud--theater-chat', on);
            aooStore.set('hudTheaterChat', on ? '1' : '0');
        });

        if (aooStore.get('hudTheaterChat') === '1') {
            $('#hud').addClass('hud--theater-chat');
        }

        if (aooStore.get('hudTheater') === '1') {
            setTheaterMode(true);
        }

        /* Clic hors des nappes (mode théâtre OU normal) : la sélection
         * et ses actions se referment, la carte au repos (nom du lieu)
         * revient. Un clic sur une case relance une observation, la
         * nouvelle sélection remplace simplement l'ancienne. */
        $(document).on('click', function (e) {
            if (!$('#ajax-data').children('.hud-sel').length) {
                return;
            }
            if (!e.target.isConnected) {
                return;
            }
            /* #hud-dots / #hud-carousel: switching pane on a narrow screen must
             * not clear the selection just opened. */
            if ($(e.target).closest(
                '#ajax-data, #hud-actions, #hud-zoom, #hud-layers,'
                + ' #hud-side, #hud-theater-chat-btn, #hud-topbar,'
                + ' .aoo-dialog-bg, #hud-action-modal, .hud-panel, #hud-rail,'
                + ' #hud-dots, #hud-carousel, #hud-backdrop,'
                + ' .tutorial-tooltip, #tutorial-overlay, #tutorial-controls,'
                + ' #tutorial-spotlight-overlay, .tutorial-modal-overlay, .ui-autocomplete'
            ).length) {
                return;
            }
            $('#ajax-data').empty();
            $('#hud-actions').empty();
            aooStore.remove('hudSelCoords');
            renderIdleSelection();
        });
    }

    /*
     * Sélection persistée par onglet : la case observée est mémorisée
     * et re-observée après un rechargement — le panneau de sélection
     * rouvre là où on l'avait laissé.
     */
    function initSelectionMemory() {
        /* Le clic de case ne bulle pas (view.js return false) : la
         * mémorisation s'accroche à la requête observe.php elle-même. */
        $(document).ajaxSuccess(function (e, xhr, settings) {
            if (settings.url !== 'observe.php' || typeof settings.data !== 'string') {
                return;
            }

            /* Le paramètre est LU, pas découpé au premier « coords= » : la
               requête en porte un second depuis qu'on peut choisir l'entité
               d'une case, et tout prendre après « coords= » mémorisait
               « 3,0&entity=42 » — que le rechargement renvoyait tel quel,
               d'où « error coords numeric ». */
            var read = function (name) {
                var found = new RegExp('(?:^|&)' + name + '=([^&]*)').exec(settings.data);
                return found ? decodeURIComponent(found[1]) : '';
            };

            var coords = read('coords');

            if (!coords) {
                return;
            }

            aooStore.set('hudSelCoords', coords);

            /* L'entité regardée fait partie de ce qu'on avait sous les yeux :
               rouvrir la case sans elle ramènerait une autre carte. */
            var entity = read('entity');

            if (entity) {
                aooStore.set('hudSelEntity', entity);
            } else {
                aooStore.remove('hudSelEntity');
            }
        });

        /* « Fermer » sur la carte : la sélection est volontairement
         * refermée, ne pas la rouvrir au prochain chargement. */
        $(document).on('click', '.close-card', function () {
            aooStore.remove('hudSelCoords');
            aooStore.remove('hudSelEntity');
        });

        var payload = savedSelection();
        if (payload) {
            $.post('observe.php', payload, function (data) {
                $('#ajax-data').html(data);
            });
        }
    }

    /* The selection reopened at page load, or null. Not on mobile (the
     * drawer would open by itself), but in a narrow desktop window yes. */
    function savedSelection() {
        var saved = aooStore.get('hudSelCoords');
        if (!saved || isMobileDevice() || tutorialActive()) {
            return null;
        }
        var payload = { coords: saved };
        var savedEntity = aooStore.get('hudSelEntity');
        if (savedEntity) {
            payload.entity = savedEntity;
        }
        return payload;
    }

    /* js/view.js skips observing the player's own cell at load when this
     * selection is about to replace it. */
    window.hudRestoresSelection = function () {
        return savedSelection() !== null;
    };

    /*
     * Bordure graduée sur les QUATRE côtés d'une boîte p = [x, y, w, h]
     * (unités SVG) : bandes sombres de largeur G autour, numéros
     * parchemin par-dessus. colMids / rowMids : libellé -> centre de la
     * colonne / ligne. Partagée par le damier et la carte du monde
     * (load_map.php), qui l'appelle via window.hudDrawRulers.
     */
    function drawRulers(p, G, colMids, rowMids) {
        var NS = 'http://www.w3.org/2000/svg';
        var g = document.createElementNS(NS, 'g');

        function band(bx, by, bw, bh) {
            var r = document.createElementNS(NS, 'rect');
            r.setAttribute('x', bx);
            r.setAttribute('y', by);
            r.setAttribute('width', bw);
            r.setAttribute('height', bh);
            r.setAttribute('class', 'hud-svg-coord-band');
            g.appendChild(r);
        }

        band(p[0] - G, p[1] - G, p[2] + 2 * G, G);          /* haut  */
        band(p[0] - G, p[1] + p[3], p[2] + 2 * G, G);       /* bas   */
        band(p[0] - G, p[1], G, p[3]);                      /* gauche */
        band(p[0] + p[2], p[1], G, p[3]);                   /* droite */

        function coordLabel(tx, ty, str) {
            var t = document.createElementNS(NS, 'text');
            t.setAttribute('x', tx);
            t.setAttribute('y', ty);
            t.setAttribute('text-anchor', 'middle');
            t.setAttribute('class', 'hud-svg-coord');
            t.textContent = str;
            g.appendChild(t);
        }

        Object.keys(colMids).forEach(function (cx) {
            coordLabel(colMids[cx], p[1] - G / 2 + 4.5, cx);                 /* haut */
            coordLabel(colMids[cx], p[1] + p[3] + G / 2 + 4.5, cx);          /* bas  */
        });
        Object.keys(rowMids).forEach(function (cy) {
            coordLabel(p[0] - G / 2, rowMids[cy] + 4.5, cy);                 /* gauche */
            coordLabel(p[0] + p[2] + G / 2, rowMids[cy] + 4.5, cy);          /* droite */
        });

        return g;
    }
    window.hudDrawRulers = drawRulers;

    /* Largeur des bandes de la bordure, en unités du damier */
    var RULER_BAND = 16;

    /* Échelle d'affichage du damier : pixels écran par unité de son
     * viewBox courant (déjà élargi de la bordure, c'est bien l'échelle
     * à l'écran). Les cartes (load_map.php) s'y calent pour que leur
     * bordure ait la même taille. 0 hors du HUD : pas de bordure. */
    window.hudBoardScale = function () {
        var svg = document.getElementById('svg-view');
        if (!svg) {
            return 0;
        }
        var vb = (svg.getAttribute('viewBox') || '').split(/[ ,]+/).map(Number);
        var w = svg.getBoundingClientRect().width;
        return vb.length === 4 && vb[2] > 0 ? w / vb[2] : 0;
    };
    window.hudRulerBand = RULER_BAND;

    /*
     * Coordonnées en bordure du damier : des <text> SVG injectés dans
     * la planche elle-même, dans une marge ajoutée au viewBox — x en
     * haut, y à gauche. Partie intégrante du damier : elles se
     * déplacent, défilent et se redimensionnent avec lui.
     */
    function buildMapRulers() {
        var svg = document.getElementById('svg-view');
        /* Tilted (js/level-projection.js), the board is cut to the sight: no ruler margin */
        if (!svg || (window.levelProjection && window.levelProjection.isOn())) {
            return;
        }

        var oldG = svg.querySelector('#hud-svg-coords');
        if (oldG) {
            oldG.parentNode.removeChild(oldG);
        }
        if (svg.dataset.origViewbox) {
            svg.setAttribute('viewBox', svg.dataset.origViewbox);
        }

        /* Option d'affichage (popover calques) : bordure graduée
         * masquée — le nettoyage ci-dessus a déjà rendu la planche
         * nue, on recale juste les masques météo sur le viewBox
         * d'origine. */
        if ($('.hud-layer[data-option="hideBoardCoords"]').hasClass('hud-layer--on')) {
            fitWeatherMasks();
            return;
        }

        var cols = {};
        var rows = {};
        var xs = [];
        $(svg).find('.case').each(function () {
            var c = (this.getAttribute('data-coords') || '').split(',');
            var x = parseFloat(this.getAttribute('x'));
            var y = parseFloat(this.getAttribute('y'));
            if (c.length !== 2 || isNaN(x) || isNaN(y)) {
                return;
            }
            cols[c[0]] = x;
            rows[c[1]] = y;
            xs.push(x);
        });
        if (!xs.length) {
            return;
        }

        /* Taille de tuile : plus petit écart entre deux colonnes */
        var tile = 50;
        xs.sort(function (a, b) { return a - b; });
        for (var i = 1; i < xs.length; i++) {
            if (xs[i] - xs[i - 1] > 0) {
                tile = xs[i] - xs[i - 1];
                break;
            }
        }

        /* Bordure graduée sur les QUATRE côtés : bandes sombres dans
         * la marge du viewBox, numéros parchemin par-dessus. */
        var G = RULER_BAND;
        var vb = svg.dataset.origViewbox || svg.getAttribute('viewBox') || '0 0 650 650';
        svg.dataset.origViewbox = vb;
        var p = vb.split(/[ ,]+/).map(Number);
        svg.setAttribute('viewBox',
            (p[0] - G) + ' ' + (p[1] - G) + ' ' + (p[2] + 2 * G) + ' ' + (p[3] + 2 * G));

        var colMids = {};
        var rowMids = {};
        Object.keys(cols).forEach(function (cx) {
            colMids[cx] = cols[cx] + tile / 2;
        });
        Object.keys(rows).forEach(function (cy) {
            rowMids[cy] = rows[cy] + tile / 2;
        });

        var g = drawRulers(p, G, colMids, rowMids);
        g.setAttribute('id', 'hud-svg-coords');
        svg.appendChild(g);

        /* Le viewBox vient de changer : recaler les masques météo. */
        fitWeatherMasks();
    }

    /*
     * Panneau d'actions : observe.php injecte la carte (#ui-card,
     * .card-actions incluse) dans #ajax-data ; on déplace la
     * .card-actions vers #hud-actions. Déplacer les éléments (et non
     * les cloner) préserve les handlers directs posés par observe.js.
     *
     * Hors de #ui-card, les .action-name deviennent visibles (la règle
     * de main.css ne matche plus) : on force window.visible pour que le
     * premier clic exécute l'action au lieu de "révéler" les noms.
     *
     * Le tutoriel suit le même chemin : ses sélecteurs sont par classe
     * (button.close-card, .action[data-action=…], .building-status) et
     * retrouvent les nœuds déplacés — la carte héritée ne doit plus
     * réapparaître dans le bandeau.
     */
    function relocateCardActions() {
        var $actions = $('#ajax-data .card-actions');
        var $panel = $('#hud-actions');

        $panel.empty();

        if ($actions.length) {
            $panel.append($actions);
            /* Icônes seules dans la grille : le nom passe en aria-label,
             * montré par le bandeau (survol desktop, appui long mobile).
             * Pas de title : son info-bulle native doublait le bandeau. */
            $actions.find('.action').each(function () {
                var name = $(this).find('.action-name').text().trim();
                if (name) {
                    this.setAttribute('aria-label', name);
                }
            });
            /* Clic direct : on saute l'étape « révéler les noms »
             * d'observe.js (les noms sont déjà portés par les title). */
            window.visible = true;
            window.frameActions($actions[0]);
        }

        adaptPvFilter();
        composeSelection();
    }

    /*
     * Recompose la réponse d'observe.php en vue de sélection occupant
     * tout le bandeau (wireframe) : portrait + voile de blessures à
     * gauche, nom / statut / effets / description au centre, contenu
     * de la case et coordonnées à droite. L'habillage carte hérité
     * (.card-wrapper, cadre, fond de race) disparaît ; les nœuds sont
     * déplacés, jamais recréés. La coquille #ui-card est conservée car
     * « Fermer » (observe.js) la masque — le contenu de la case et les
     * coordonnées restent alors visibles. Doit passer APRÈS
     * relocateCardActions/adaptPvFilter (actions déjà sorties,
     * #red-filter déjà rapatrié dans .card-image).
     */
    /* La recomposition modifie les enfants directs de #ajax-data, ce
     * qui redéclenche l'observer ; sans ce drapeau, la seconde passe
     * revidait #hud-actions (panneau d'actions cassé). */
    var selfCompose = false;

    /* Zone de sélection au repos : sans case sélectionnée, le bandeau
     * présente le lieu (nom du plan — sa description et d'autres
     * données viendront s'y ajouter). view.js réécrit #ajax-data en
     * entier à la première observation, la carte au repos disparaît
     * d'elle-même. */
    function renderIdleSelection() {
        var $d = $('#ajax-data');
        if ($d.children().length || $d.text().trim()) {
            return;
        }

        var name = ($('#hud-location').text().split('—')[0] || '').trim();
        if (!name) {
            return; /* le message :empty::before du CSS reste en place */
        }

        var weather = $('#board-weather').text();

        selfCompose = true;
        $('<div class="hud-sel-idle"></div>')
            .append($('<div class="hud-sel-idle-name"></div>').text(name))
            .append(weather ? $('<div class="hud-sel-idle-weather"></div>').text('Météo : ' + weather) : '')
            .append('<div class="hud-sel-idle-hint">Cliquez sur une case pour l\'observer.</div>')
            .appendTo($d);
    }

    function composeSelection() {
        var $d = $('#ajax-data');
        if ($d.children('.hud-sel').length) {
            return;
        }

        var $card = $d.children('#ui-card');
        var $infos = $d.children('.case-infos');
        if (!$card.length && !$infos.length) {
            return; /* réponse brute (go.php, erreurs) : ne pas toucher */
        }

        selfCompose = true;

        var $sel = $('<div class="hud-sel"></div>');

        /* Bâtiment sélectionné (la pastille d'état n'existe que pour
         * eux) : son portrait n'est pas au canon 210×320 des
         * personnages — le CSS le laisse à ses proportions au lieu de
         * le recadrer en couverture. */
        if ($d.find('.building-status').length) {
            $sel.addClass('hud-sel--building');
        }

        if ($card.length) {
            var $w = $card.find('.card-wrapper');
            var $left = $('<div class="hud-sel-left"></div>')
                .append($w.children('.card-image'));

            /* Faction fusionnée dans la ligne de type :
             * « Nain (inactif) · ⚒ » */
            var $type = $w.children('.card-type');
            var $faction = $w.children('.card-faction');
            if ($type.length && $faction.length) {
                $type.append(' · ').append($faction);
            }

            /* Tête, sur une ligne : nom, pastille de race, puis
             * l'équipement porté (observe.php, personnage sélectionné)
             * calé à droite sur écrans larges (CSS). La plaque de parole
             * prend toute la largeur en dessous — plus de colonne dédiée
             * de la grille. */
            var $head = $('<div class="hud-sel-head"></div>').append(
                $w.children('.card-name'),
                $type,
                $faction.parent().hasClass('card-type') ? $() : $faction,
                $d.children('.equip-strip')
            );
            var $main = $('<div class="hud-sel-main"></div>').append(
                $head,
                /* What a glance at a monster tells */
                $d.children('.monster-signs'),
                /* Bâtiment : pastille d'état (Ouvert/Fermé + PV) sous la
                 * ligne de type — émise par observe.php à côté de la carte. */
                $d.find('.building-status'),
                $w.children('.card-text')
            );
            /* Couleurs de race (--race-bg/--race-fg posées sur
             * .card-wrapper par Ui::get_card) : le wrapper disparaît,
             * on reporte classe et variables sur la coquille #ui-card */
            if ($w.hasClass('race-colored')) {
                $card.addClass('race-colored').attr('style', $w.attr('style'));
            }

            $card.empty().append($left, $main);
            $sel.append($card);
        } else {
            $sel.addClass('hud-sel--nocard');
        }

        if ($infos.length) {
            $sel.append(
                $('<div class="hud-sel-tile"></div>')
                    .append('<div class="hud-sel-tile-title">Sur la case</div>')
                    .append($infos)
            );
        }

        /* Mobile (CSS hides it elsewhere): the tile contents and the
         * coordinates leave the pane — a card needs its whole height for
         * the portrait, the identity and the speech — and open in the
         * sheet from this button. Without a card the pane holds nothing
         * else, they stay in place. */
        if ($card.length && ($infos.length || $d.children('#case-coords').length)) {
            $('<button type="button" class="hud-sel-tile-btn"></button>')
                .attr('title', 'Ce qu\'il y a sur la case')
                .append('<span class="ra ra-aware"></span> Voir le sol')
                .on('click', function () {
                    var $selNow = $(this).closest('.hud-sel');
                    /* observe.php emits .case-infos only when the tile
                     * holds something: an empty floor gets a line, not a
                     * sheet with the coordinates alone. */
                    if (!$selNow.children('.hud-sel-tile').length) {
                        $('<div class="hud-sel-tile"></div>')
                            .append('<div class="hud-sel-tile-title">Sur la case</div>')
                            .append('<p class="hud-sel-tile-empty">Il n\'y a rien ici.</p>')
                            .insertBefore($selNow.children('#case-coords'));
                    }
                    hudSheetShowNodes($selNow.children('.hud-sel-tile, #case-coords'), $selNow);
                })
                .appendTo($main);
        }

        /* Dialogue porté par un bâtiment OUVERT (observe.php n'émet
         * .view-dialog que dans ce cas) : cellule dédiée de la zone de
         * sélection — le dialogue prend la place, l'état reste en
         * pastille compacte dans .hud-sel-main. */
        var $dialog = $d.children('.view-dialog');
        if ($dialog.length) {
            $sel.addClass('hud-sel--dialog').append($dialog);
        }

        $sel.append($d.children('#case-coords'));

        $d.prepend($sel);
    }

    /*
     * The lost-PV veil arrives from the server as a percentage, placed INSIDE
     * the portrait, so it follows the figure whatever its size. Only its
     * class and its colour are left to apply.
     *
     * The fallback still reads a pixel height, for cards served before this
     * change, relative to a 225 px portrait.
     */
    function adaptPvFilter() {
        var $filter = $('#ajax-data #red-filter');
        if (!$filter.length) {
            return;
        }

        var styleAttr = $filter.attr('style') || '';
        var lostPct = parseFloat($filter.attr('data-lost')) || 0;
        /* La teinte vient du serveur (races.wound_color — bronze pour une
           structure) : la conserver, --hud-blood n'est que le repli CSS. */
        var colorMatch = styleAttr.match(/background:\s*([^;]+)/);

        /* No longer MOVED: the server put it inside the portrait, which is
           what makes it follow a figure of any proportions. The fallback
           still brings it back. */
        $filter.removeAttr('style')
            .addClass('hud-pv-lost')
            .css('height', lostPct + '%');

        if (!$filter.closest('.card-portrait-box').length) {
            $filter.appendTo($('#ajax-data .card-image'));
        }

        if (colorMatch) {
            $filter.css('background', colorMatch[1].trim());
        }
    }

    /*
     * Routeur de panneaux (Phase 2) : charge les sous-pages en
     * fragments dans les panneaux glissants (.hud-panel), sans navigation.
     *
     * Les liens gardent leurs URLs plein-page (repli sans JS,
     * clic-molette intact) ; panelUrl() les réécrit vers les endpoints
     * fragments load_*.php. Pendant le tutoriel, aucune interception :
     * ses steps ciblent les vraies pages (inventory.php…).
     */
    function tutorialActive() {
        return sessionStorage.getItem('tutorial_active') === 'true';
    }

    /* Réécrit une URL plein-page vers son fragment ; null = pas de
     * version panneau (laisser la navigation normale). */
    function panelUrl(href) {
        if (/^inventory\.php/.test(href)) {
            return href.replace(/^inventory\.php/, 'load_inventory.php');
        }
        /* Fiche perso : vue de base, réputation et récompenses.
         * Ids négatifs = PNJ : la fiche se charge pareil. */
        if (/^infos\.php\?targetId=-?\d+(&reputation|&rewards)?$/.test(href)) {
            return href.replace(/^infos\.php/, 'load_infos.php');
        }
        /* Marchands et instructeurs : toutes les sous-pages
         * (dialogue, offres, demandes, échanges, banque, inventaire,
         * disciplines de l'école de guerre). */
        if (/^merchant\.php\?/.test(href)) {
            return href.replace(/^merchant\.php/, 'load_merchant.php');
        }
        if (/^warschool\.php\?/.test(href)) {
            return href.replace(/^warschool\.php/, 'load_warschool.php');
        }
        /* Améliorations et Sorts, y compris les modes « oublier »
         * (?spells&forget / &forget_p — leur lien éjectait vers la
         * page héritée) ; ?caracTables reste un export plein-page. */
        if (/^upgrades\.php(\?spells(&forget(_p)?)?)?$/.test(href)) {
            return href.replace(/^upgrades\.php/, 'load_upgrades.php');
        }
        /* Profil : racine et sous-pages (mot de passe, mail, galeries
         * de portraits/avatars, histoire) ; mdj reste plein-page (le
         * HUD a son formulaire dans le panneau latéral). */
        if (href === 'account.php'
            || /^account\.php\?(changePsw|changeMail|portraits|avatars|story)$/.test(href)) {
            return href.replace(/^account\.php/, 'load_account.php');
        }
        /* Forum : accueil (catégories), listes de sujets, fils,
         * derniers messages, répondre, éditer et nouveau sujet en
         * fragments ; la recherche reste plein-page. */
        if (href === 'forum.php' || /^forum\.php\?(forum=|topic=|lastPosts|reply=|edit=|newTopic=)/.test(href)) {
            return href.replace(/^forum\.php/, 'load_forum.php');
        }
        /* Map: world, territory and layers all open in the panel,
         * the minimap links included. */
        if (href === 'map.php' || /^map\.php\?(world|local(=1)?)$/.test(href)) {
            return href.replace(/^map\.php/, 'load_map.php');
        }
        /* Pages de lecture : classements (onglets compris), factions,
         * évènements (onglets compris), personnages secondaires. */
        if (/^classements\.php/.test(href)) {
            return href.replace(/^classements\.php/, 'load_classements.php');
        }
        if (/^faction\.php\?faction=/.test(href)) {
            return href.replace(/^faction\.php/, 'load_faction.php');
        }
        /* Contenants (coffres, édifices) : l'écran deux volets. */
        if (/^container\.php\?targetId=\d+$/.test(href)) {
            return href.replace(/^container\.php/, 'load_container.php');
        }
        if (/^notebook\.php(\?chapter=\w+(&page=\d+)?)?$/.test(href)) {
            return href.replace(/^notebook\.php/, 'load_notebook.php');
        }
        if (/^cooking\.php\?targetId=\d+$/.test(href)) {
            return href.replace(/^cooking\.php/, 'load_cooking.php');
        }
        if (/^give\.php\?targetId=-?\d+(&exchangeId=\d+)?$/.test(href)) {
            return href.replace(/^give\.php/, 'load_give.php');
        }
        if (/^logs\.php/.test(href)) {
            return href.replace(/^logs\.php/, 'load_logs.php');
        }
        if (href === 'pnjs.php') {
            return 'load_pnjs.php';
        }
        return null;
    }

    function panelTitle(href) {
        if (href.indexOf('craft') !== -1) {
            return 'Artisanat';
        }
        /* Sous-pages du profil et du forum : AVANT les tests
         * génériques « account » / « forum ». */
        if (href.indexOf('changePsw') !== -1) {
            return 'Mot de passe';
        }
        if (href.indexOf('changeMail') !== -1) {
            return 'Email';
        }
        if (href.indexOf('portraits') !== -1) {
            return 'Portrait';
        }
        if (href.indexOf('avatars') !== -1) {
            return 'Avatar';
        }
        if (href.indexOf('story') !== -1) {
            return 'Histoire';
        }
        if (href.indexOf('reply=') !== -1) {
            return 'Répondre';
        }
        if (href.indexOf('edit=') !== -1) {
            return 'Éditer';
        }
        if (href.indexOf('newTopic=Missives') !== -1) {
            return 'Nouvelle missive';
        }
        if (href.indexOf('newTopic=') !== -1) {
            return 'Nouveau sujet';
        }
        if (href.indexOf('bank') !== -1) {
            return 'Banque';
        }
        if (href.indexOf('inventory') !== -1) {
            return 'Inventaire';
        }
        /* AVANT le test « reputation » : l'onglet
         * classements.php?reputation est un classement. */
        if (href.indexOf('classements') !== -1) {
            return 'Classements';
        }
        if (href.indexOf('reputation') !== -1) {
            return 'Réputation';
        }
        if (href.indexOf('rewards') !== -1) {
            return 'Récompenses';
        }
        if (href.indexOf('merchant') !== -1) {
            return 'Marchand';
        }
        if (href.indexOf('warschool') !== -1) {
            return 'École de guerre';
        }
        if (href.indexOf('infos') !== -1) {
            return 'Personnage';
        }
        if (href.indexOf('spells') !== -1) {
            return 'Sorts & Techniques';
        }
        if (href.indexOf('upgrades') !== -1) {
            return 'Améliorations';
        }
        if (href.indexOf('account') !== -1) {
            return 'Profil';
        }
        if (href === 'forum.php' || href.indexOf('lastPosts') !== -1) {
            return 'Forum';
        }
        if (href.indexOf('faction') !== -1) {
            return 'Faction';
        }
        if (href.indexOf('container') !== -1) {
            return 'Contenant';
        }
        if (href.indexOf('logs') !== -1) {
            return 'Évènements';
        }
        if (href.indexOf('pnjs') !== -1) {
            return 'Personnages';
        }
        if (href.indexOf('forum') !== -1 || href.indexOf('topic') !== -1) {
            return 'Missives';
        }
        if (href.indexOf('map') !== -1) {
            return 'Carte';
        }
        return '';
    }

    /*
     * Panneaux : chaque URL de fragment est un panneau (Inventaire,
     * Artisanat, Banque, Caractéristiques, fiche…). UN SEUL panneau à
     * la fois — ouvrir une autre entrée remplace le contenu courant
     * (décision UX : deux panneaux côte à côte étaient pénibles).
     * L'état est persisté en sessionStorage pour survivre aux
     * rechargements (déplacement, action). La mécanique reste en
     * liste/slots pour pouvoir rouvrir la question plus tard.
     */
    var openPanels = []; /* du plus ancien au plus récent : {url, title} */

    /* Pile de retour : les panneaux REMPLACÉS (Inventaire → Artisanat,
     * liste de missives → fil…) — la flèche du bandeau du panneau
     * rouvre le précédent. Vidée quand le panneau est fermé
     * volontairement ; persistée comme openPanels. */
    var panelHistory = [];
    var PANEL_HISTORY_MAX = 10;

    function maxPanels() {
        return 1;
    }

    /* Pastille orange du bouton Forum (bandeau haut + clone du
     * tiroir) : recomptée côté serveur — Forum::put_view vient
     * d'invalider le cache, la lecture se reflète sans rechargement. */
    function refreshForumBadge() {
        $.get('check_forum.php').done(function (data) {
            var n = data && typeof data.n === 'number' ? data.n : 0;
            var $badges = $('[id="forum-unread-badge"]');

            if (n < 1) {
                $badges.remove();
                return;
            }
            if ($badges.length) {
                $badges.text(n);
                return;
            }
            $('#hud-topbar a[href="forum.php"] > button, #hud-rail a.hud-quick-clone[href="forum.php"] > button')
                .append('<span id="forum-unread-badge" class="cartouche bulle">' + n + '</span>');
        });
    }

    /* Legacy fragments carry page chrome the panel head already
     * provides: a first heading repeating the panel title is dropped,
     * and a row of link-buttons containing the current page is a tab
     * row (css/hud.css .hud-tabs-row), its current tab marked. */
    function tidyPanelContent($content, url, title) {
        var norm = function (text) {
            return text.trim().toLowerCase().replace(/s$/, '');
        };
        var $heading = $content.find('h1').first();

        if (title && $heading.length && norm($heading.text()) === norm(title)) {
            $heading.remove();
        }

        $content.find('div').each(function () {
            var $links = $(this).children('a[href]').filter(function () {
                return $(this).children('button').length > 0;
            });
            var $current = $links.filter(function () {
                return panelUrl($(this).attr('href')) === url;
            });

            if ($links.length >= 2 && $current.length) {
                $(this).addClass('hud-tabs-row');
                $current.addClass('hud-tab--current').attr('aria-current', 'page');
            }
        });
    }

    function loadPanelContent(slot, url) {
        var $content = $('#hud-panel-' + slot + ' .hud-panel-content');
        $content.html('Chargement…');
        $.get(url)
            .done(function (data) {
                /* Les scripts du fragment (marché, contrats…) lisent
                 * leurs paramètres (targetId…) via aooViewParam :
                 * l'URL de la page ne les porte pas. */
                window.hudPanelQuery = url.indexOf('?') !== -1
                    ? url.slice(url.indexOf('?') + 1)
                    : '';
                $content.html(data);
                applyAnimationQuality();
                tidyPanelContent($content, url, openPanels[slot] ? openPanels[slot].title : '');

                /* Le fragment peut imposer son titre — la fiche d'une
                   STRUCTURE arrive par la même URL infos que celle d'un
                   personnage, seul le contenu sait lequel des deux. */
                var titleOverride = $content.find('[data-panel-title]').first().attr('data-panel-title');
                if (titleOverride && openPanels[slot]) {
                    openPanels[slot].title = titleOverride;
                    syncPanels();
                }

                /* Ouvrir un fil le marque « vu » côté serveur
                 * (Forum::put_view au rendu) : pastilles missives ET
                 * forum se rafraîchissent tout de suite, pas au poll
                 * de 60 s ni au prochain rechargement. */
                if (/^load_forum\.php\?topic=/.test(url)) {
                    if (typeof window.refreshMailBadges === 'function') {
                        window.refreshMailBadges();
                    }
                    refreshForumBadge();
                }
            })
            .fail(function () {
                $content.html('<p class="hud-feed-empty">Impossible de charger cette page.</p>');
            });
    }

    /* Projette openPanels sur les slots DOM et persiste l'état. */
    function syncPanels() {
        $('.hud-panel').each(function () {
            var entry = openPanels[$(this).data('slot')];
            $(this).toggleClass('hud-panel--open', !!entry)
                .attr('aria-hidden', entry ? 'false' : 'true');
            if (entry) {
                $(this).find('.hud-panel-title').text(entry.title || '');
            }
            $(this).find('.hud-panel-back').toggle(panelHistory.length > 0);
        });
        $('#hud').toggleClass('hud--panel-open', openPanels.length > 0);
        /* Mobile sheet starts right under the status bar, whose height
         * follows its content (css/hud.css --hud-panel-top). */
        var topbar = document.getElementById('hud-topbar');
        if (topbar) {
            document.documentElement.style.setProperty('--hud-panel-top', topbar.getBoundingClientRect().bottom + 'px');
        }
        aooStore.set('hudPanels', JSON.stringify(openPanels));
        aooStore.set('hudPanelHistory', JSON.stringify(panelHistory));
        syncPanelHistoryEntry();
    }

    /* Browser Back: one history entry stands for "a panel is open".
     * Opening pushes it, closing by hand pops it, so Back never lands
     * on a stale entry; Back itself pops it and the popstate handler
     * goes to the previous panel or closes the open one. */
    function syncPanelHistoryEntry() {
        var onPanelEntry = !!(history.state && history.state.hudPanel);
        if (openPanels.length && !onPanelEntry) {
            history.pushState({ hudPanel: true }, '');
        } else if (!openPanels.length && onPanelEntry) {
            history.back();
        }
    }

    $(window).off('popstate.hudPanel').on('popstate.hudPanel', function () {
        if (!openPanels.length) {
            return;
        }
        if (panelHistory.length) {
            goBackPanel();
        } else {
            closePanelAt(openPanels.length - 1);
        }
    });

    function reloadAllPanels() {
        openPanels.forEach(function (entry, slot) {
            loadPanelContent(slot, entry.url);
        });
    }

    /* Panneaux qui affichent un message du jour — les seuls à
     * recharger après une publication. reloadAllPanels() emporterait
     * aussi un brouillon de réponse du forum ou un filtre
     * d'inventaire : trop brutal pour un effet de bord. */
    var MDJ_PANEL_URL = /^(load_infos|load_account)\.php/;

    /*
     * Le message du jour vit à trois endroits : le flux du panneau
     * latéral, la carte de sélection (observe.php) et la fiche de
     * personnage. Publier le sien n'en rafraîchissait qu'un — les deux
     * autres gardaient l'ancien texte jusqu'au rechargement de la page
     * (retour testeur sur la fenêtre de message du jour).
     */
    function propagateMdj() {
        refreshSelection();
        openPanels.forEach(function (entry, slot) {
            if (MDJ_PANEL_URL.test(entry.url)) {
                loadPanelContent(slot, entry.url);
            }
        });
    }

    function openPanel(url, title, fromHistory) {
        var idx = openPanels.findIndex(function (p) { return p.url === url; });

        if (idx !== -1) {
            /* Déjà ouvert : rafraîchir son contenu */
            openPanels[idx].title = title || openPanels[idx].title;
            syncPanels();
            loadPanelContent(idx, url);
            return;
        }

        /* Slot plein : le plus ancien laisse sa place — et alimente la
         * pile de retour (sauf si on est justement en train d'y
         * revenir). Point de passage unique : TOUT remplacement de
         * panneau devient « retournable », quel que soit le flux. */
        var shifted = false;
        while (openPanels.length >= maxPanels()) {
            var replaced = openPanels.shift();
            if (!fromHistory) {
                panelHistory.push(replaced);
                if (panelHistory.length > PANEL_HISTORY_MAX) {
                    panelHistory.shift();
                }
            }
            shifted = true;
        }

        openPanels.push({ url: url, title: title || '' });
        syncPanels();

        if (shifted) {
            reloadAllPanels();
        } else {
            loadPanelContent(openPanels.length - 1, url);
        }
    }

    function closePanelAt(idx) {
        if (idx < 0 || idx >= openPanels.length) {
            return;
        }
        openPanels.splice(idx, 1);
        /* Fermeture volontaire : la pile de retour meurt avec le
         * panneau — rouvrir plus tard repart d'un historique neuf. */
        panelHistory = [];
        syncPanels();
        reloadAllPanels();
    }

    /* Purge un panneau de l'état VIVANT et persisté — la bascule de
     * personnage (js/pnjs.js) ferme le menu des pnj avant de recharger.
     * Ne purger que sessionStorage laissait une course : tout
     * syncPanels() entre la purge et l'unload (resize mobile quand la
     * barre d'adresse bouge, poll…) réécrivait l'état depuis la mémoire
     * et le panneau se rouvrait sur le nouveau personnage. */
    window.hudForgetPanel = function (urlFragment) {
        var keep = function (p) { return ((p && p.url) || '').indexOf(urlFragment) === -1; };
        openPanels = openPanels.filter(keep);
        panelHistory = panelHistory.filter(keep);
        syncPanels();
    };

    /* Flèche du bandeau du panneau : rouvre le panneau remplacé. */
    function goBackPanel() {
        var prev = panelHistory.pop();
        if (prev) {
            openPanel(prev.url, prev.title, true);
        }
    }

    /* Deuxième clic sur la même entrée = fermeture. */
    function togglePanel(url, title) {
        var idx = openPanels.findIndex(function (p) { return p.url === url; });
        if (idx !== -1) {
            closePanelAt(idx);
        } else {
            openPanel(url, title);
        }
    }

    /* Exposé aux scripts hérités injectés dans les panneaux : ouvrir
     * un panneau sans quitter le plateau (bouton Artisanat par ligne
     * de l'inventaire, liens d'objets de l'artisanat — js/inventory.js
     * et CraftView). */
    window.hudOpenPanel = openPanel;

    /* Idem pour la pastille du Forum : « Tout marquer comme lu »
     * (ForumHomeView) doit la recompter sans rechargement. */
    window.hudRefreshForumBadge = refreshForumBadge;

    /* Après une action DANS un panneau (équiper, oublier un sort…) :
     * recharge le contenu du panneau et les valeurs vivantes du
     * bandeau (pilules, prochain tour, observation, évènements) sans
     * recharger la page — le document.location.reload() des scripts
     * hérités fermait le panneau (retour joueurs juillet 2026). */
    window.hudReloadPanels = reloadAllPanels;
    window.hudRefreshAfterAction = refreshAfterAction;
    window.hudRefreshTopBar = refreshTopBar;

    /* Navigation générique pour les scripts hérités qui naviguent en
     * JS (options de dialogue marchand/instructeur…) : panneau si
     * l'URL a un fragment, navigation pleine page sinon. */
    window.hudNavigate = function (url) {
        var fragment = panelUrl(url);
        if (fragment) {
            openPanel(fragment, panelTitle(url));
            return;
        }
        document.location = url;
    };

    /*
     * ===== Mobile (<1024px) — Phase 3 =====
     *
     * The bottom band becomes a 2-position scroll-snap carousel
     * (discussions · selection + actions). The existing blocks are moved
     * ONCE into #hud-carousel; on desktop this container and the
     * selection pane are display:contents, so the grid is strictly
     * unchanged — the move is done at every viewport to avoid any resize
     * handling.
     */
    function isMobileViewport() {
        return window.matchMedia('(max-width: 1023px)').matches;
    }

    /*
     * Écran étroit ≠ appareil tactile. Un PC en fenêtre non maximisée
     * passe sous 1024px : il doit prendre la MISE EN PAGE mobile
     * (carrousel, tiroir) mais garder les affordances souris. Les
     * gestes — pincement, et donc le dimensionnement naturel du damier
     * qui les accompagne — n'ont de sens qu'avec un pointeur grossier.
     * Sans cette distinction, le damier n'était jamais calé sur son
     * cadre en fenêtre étroite : il débordait en hauteur et défilait
     * (retour testeur « sur pc en pas plein écran, le damier est
     * scrollable / masqué »).
     */
    function isTouchDevice() {
        return window.matchMedia('(pointer: coarse)').matches;
    }

    /* Vraie mobilité : écran étroit ET tactile. Réservé aux
     * comportements gestuels ; la mise en page, elle, ne regarde que
     * la largeur (isMobileViewport). */
    function isMobileDevice() {
        return isMobileViewport() && isTouchDevice();
    }

    /* Scrolls the bottom carousel to a position (0 discussions,
     * 1 selection + actions). */
    function scrollCarouselTo(index, smooth) {
        var el = document.getElementById('hud-carousel');
        if (el) {
            el.scrollTo({
                left: index * el.clientWidth,
                behavior: smooth ? 'smooth' : 'auto'
            });
        }
    }

    function initMobile() {

        /* Raccourcis du bandeau haut (console admin, classements,
         * forum, menu principal, déconnexion) : le CSS mobile masque
         * .hud-quick, ils étaient inatteignables — clones en fin de
         * tiroir, après un séparateur. Le rail desktop les ignore
         * (CSS ≥1024px sur .hud-quick-clone). */
        var $quick = $('#hud-topbar .hud-quick').children('a, button');
        if ($quick.length) {
            $('<span class="hud-rail-sep hud-quick-clone"></span>').appendTo('#hud-rail #menu');
            $quick.each(function () {
                /* A bare button (sudo, back to one's character) gets a
                 * link around it: same drawer entry, same label, its
                 * delegated handler still answers. */
                var $entry = this.tagName === 'A'
                    ? $(this).clone()
                    : $('<a></a>').attr({ title: this.title, 'data-label': this.dataset.label || null })
                        .append($(this).clone());
                $entry.addClass('hud-quick-clone').appendTo('#hud-rail #menu');
            });
        }

        /* Libellés du tiroir : certains boutons du menu hérité sont
         * icône seule (le nom vit dans le title du lien) — sans copie,
         * le tiroir mélangeait entrées nommées et pictogrammes muets.
         * Le texte ajouté reste invisible en rail desktop (font-size:0).
         * data-label prime quand le title porte plus que le nom (Forum
         * et son dernier message). */
        $('#hud-rail #menu > a[title]').each(function () {
            var $btn = $(this).children('button').first();
            /* A count badge (missives, forum) is not a name. */
            var ownText = $btn.clone().find('.cartouche, .bulle').remove().end().text().trim();
            if ($btn.length && !ownText) {
                $btn.append(document.createTextNode(' ' + (this.dataset.label || this.title)));
            }
        });

        /* Panes: discussions (the whole side panel: Général/Événements tabs
         * + message of the day), then selection AND actions in one pane — the
         * observed tile above, its actions pinned at the bottom
         * (#hud-sel-pane). A separate Actions pane cost a page change on
         * every gesture. The minimap lives in the drawer's Carte panel.
         * On desktop #hud-carousel and #hud-sel-pane are display:contents:
         * each block keeps its grid cell. */
        var $carousel = $('<div id="hud-carousel"></div>').insertAfter('#hud-main');
        var $selPane = $('<div id="hud-sel-pane"></div>').append($('#ajax-data'), $('#hud-actions'));
        $carousel.append($('#hud-side'), $selPane);

        /* Pane bar: one named segment per position (10px dots were
         * unplayable by finger and silent about what they hid), synced to the
         * scroll. The Discussions segment carries the unread events count. */
        var labels = ['Discussions', 'Sélection & actions'];
        var $dots = $('#hud-dots');
        labels.forEach(function (label, i) {
            $('<button class="hud-seg" data-index="' + i + '"></button>')
                .text(label)
                .append('<span class="hud-seg-badge" style="display:none;"></span>')
                .appendTo($dots);
        });

        function syncDots() {
            var el = $carousel[0];
            var index = Math.round(el.scrollLeft / Math.max(1, el.clientWidth));
            $('.hud-seg').removeClass('hud-seg--active')
                .filter('[data-index="' + index + '"]').addClass('hud-seg--active');
        }

        $carousel.on('scroll', syncDots);

        /* Folding the bottom band gives its height to the board: tapping
         * the active segment folds it down to the action strip, tapping
         * a segment unfolds it on that pane. Remembered per character. */
        var FOLD_KEY = 'hudSheetFolded';

        function setFolded(folded) {
            $('#hud').toggleClass('hud--sheet-folded', folded);
            aooStore.setLocal(FOLD_KEY, folded ? '1' : '');
            /* the board frame changed size without a window resize */
            $(window).trigger('resize');
        }

        $dots.on('click', '.hud-seg', function () {
            var index = $(this).data('index');
            if ($('#hud').hasClass('hud--sheet-folded')) {
                setFolded(false);
                scrollCarouselTo(index, false);
            } else if ($(this).hasClass('hud-seg--active')) {
                setFolded(true);
            } else {
                scrollCarouselTo(index, true);
            }
        });

        if (isMobileViewport() && aooStore.getLocal(FOLD_KEY) === '1') {
            $('#hud').addClass('hud--sheet-folded');
        }

        /* Fullscreen hides the browser bars (Android; iOS Safari has no
         * Fullscreen API for pages, the entry is then absent). */
        if (isMobileDevice() && document.fullscreenEnabled) {
            var $fs = $('<a id="hud-fullscreen" title="Plein écran"><button><span class="ra ra-sunbeams"></span> Plein écran</button></a>');
            /* with the menu entries, before the top-bar shortcuts */
            var $sep = $('#hud-rail #menu > .hud-rail-sep.hud-quick-clone');
            if ($sep.length) {
                $fs.insertBefore($sep);
            } else {
                $fs.appendTo('#hud-rail #menu');
            }
            $fs.on('click', function (e) {
                e.preventDefault();
                if (document.fullscreenElement) {
                    document.exitFullscreen();
                } else {
                    document.documentElement.requestFullscreen();
                }
            });
            $(document).on('fullscreenchange', function () {
                var on = !!document.fullscreenElement;
                $fs.attr('title', on ? 'Quitter le plein écran' : 'Plein écran')
                    .find('button').contents().last()
                    .replaceWith(on ? ' Quitter le plein écran' : ' Plein écran');
            });
        }

        /* Position par défaut : sélection (milieu), sans animation */
        if (isMobileViewport()) {
            $carousel[0].scrollLeft = $carousel[0].clientWidth;
        }
        syncDots();

        /* Tiroir de navigation (hamburger) */
        $('#hud-burger').on('click', function () {
            $('#hud').toggleClass('hud--drawer-open');
        });

        /* Fond : referme le tiroir */
        $('#hud-backdrop').on('click', function () {
            $('#hud').removeClass('hud--drawer-open');
        });

        /* Le tiroir se referme après un clic de navigation */
        $('#hud-rail').on('click', 'a', function () {
            $('#hud').removeClass('hud--drawer-open');
        });
    }

    $(document).ready(function () {

        loadFeed('mdj');
        loadFeed('events');

        /* Artisanat, Banque et Sorts, émis en fin de rail par
         * HudLayoutView, prennent leur place : possessions après
         * Inventaire, Sorts après Caractéristiques. */
        $('#show-craft, #show-bank').insertAfter('#show-inventory');
        $('#show-spells').insertAfter('#show-caracs');

        /* « Vue » (retour au damier) n'a plus de sens dans le HUD :
         * on est toujours sur le damier, les sous-pages sont des
         * panneaux. */
        $('#show-damier').remove();

        /* « Évènements » quitte le rail : le flux vit dans l'onglet
         * Événements du panneau latéral (et logs.php via son bouton
         * livre) — son icône peinte passe à Sorts & Techniques. */
        $('#hud-rail a[href^="logs.php"]').remove();

        /* Profil rejoint les boutons hors jeu du bandeau haut
         * (TopBarView). */
        $('#hud-rail #menu > a[href="account.php"]:not(.hud-quick-clone)').remove();

        /* Séparateurs de groupes du rail : le personnage (caracs,
         * sorts, possessions) / le monde (évènements, carte,
         * missives) / la faction. Posés après le repositionnement. */
        $('<span class="hud-rail-sep"></span>').insertAfter('#show-bank');
        $('<span class="hud-rail-sep"></span>').insertBefore('#show-faction');

        /* Rail : Inventaire, Artisanat, Banque, Sorts,
         * Missives, Carte… — plus AUCUN gestionnaire dédié : leurs
         * hrefs pleine-page ont tous un fragment (panelUrl), le
         * routeur global de liens (plus bas) les ouvre en panneau.
         * Seul Caractéristiques garde le sien (ancre href="#",
         * bascule flyout pendant le tutoriel). */

        /* Rail : Caractéristiques en panneau.
         * On débranche le toggle flyout de MenuView et on route vers le
         * panneau ; le flyout #load-caracs est vidé pour ne jamais
         * dupliquer #mvt-counter / #action-counter dans le DOM. Pendant
         * le tutoriel le bouton est inerte : les pilules du bandeau
         * portent déjà les caracs, et ses étapes les ciblent —
         * l'ancien volet ne doit plus jamais réapparaître. */
        $('#show-caracs').off('click');

        $(document).on('click', '#show-caracs', function (e) {
            e.preventDefault();

            if (tutorialActive()) {
                return;
            }

            $('#load-caracs').hide().empty();
            /* Directement la page d'amélioration (dépense d'XP) :
             * l'ancien volet de lecture seule faisait doublon avec
             * les pilules du bandeau haut (retour testeur). */
            togglePanel('load_upgrades.php', 'Caractéristiques');
        });

        /* Rail : Évènements → onglet Événements du panneau latéral
         * (la page complète logs.php reste accessible via « Tout voir »). */
        $(document).on('click', '#hud-rail a[href^="logs.php"]', function (e) {
            if (tutorialActive()) {
                return;
            }
            e.preventDefault();
            $('.hud-tab[data-tab="events"]').trigger('click');
        });

        /* Panneaux persistés : rouvrir après un rechargement de page
         * (déplacement, action…) — pile de retour comprise. */
        if (!tutorialActive()) {
            try {
                var saved = JSON.parse(aooStore.get('hudPanels') || '[]');
                openPanels = saved.slice(0, maxPanels());
            } catch (err) {
                openPanels = [];
            }
            try {
                panelHistory = JSON.parse(aooStore.get('hudPanelHistory') || '[]');
            } catch (err) {
                panelHistory = [];
            }
            if (openPanels.length) {
                syncPanels();
                reloadAllPanels();
            }
        }

        /* ===== Routeur global de liens =====
         * UN SEUL délégué : tout lien dont l'URL a un équivalent
         * fragment (panelUrl) s'ouvre en panneau, où qu'il soit —
         * rail, bandeau haut (chip, avatar, raccourcis), tiroir
         * mobile, bandeau de sélection, flux, contenu de panneau.
         * Dans un panneau, « Retour » (index.php) referme le panneau.
         * Le reste (wiki, formulaires, récompenses, déconnexion…)
         * navigue normalement. */
        /* Le routeur travaille AUSSI pendant le tutoriel : ses étapes
         * suivent la présentation du HUD (l'inventaire s'ouvre en
         * panneau, pas en pleine page). C'est l'overlay du tutoriel qui
         * décide quels clics passent, pas le routeur. */
        $(document).on('click', 'a[href]', function (e) {
            var href = $(this).attr('href');

            /* « Retour » est le lien NU vers index.php ; une URL avec
             * paramètres (?replay_tutorial, ?menu, ?logout…) est une vraie
             * destination — l'avaler laissait le bouton Tutoriel du Profil
             * sans effet. */
            if (href === 'index.php' && $(this).closest('.hud-panel-content').length) {
                e.preventDefault();
                closePanelAt($(this).closest('.hud-panel').data('slot'));
                return;
            }

            var fragment = panelUrl(href);
            if (fragment) {
                e.preventDefault();
                $('#hud').removeClass('hud--drawer-open');
                /* Depuis l'INTÉRIEUR d'un panneau (onglets du
                 * classement, liens du forum…), re-cliquer l'entrée
                 * déjà affichée recharge le contenu au lieu de fermer
                 * le panneau : le toggle ouvrir/fermer n'a de sens que
                 * pour les entrées extérieures (rail, bandeau, tiroir). */
                if ($(this).closest('.hud-panel-content').length) {
                    openPanel(fragment, panelTitle(href));
                } else {
                    togglePanel(fragment, panelTitle(href));
                }
            }
        });

        $('.hud-panel-close').on('click', function () {
            closePanelAt($(this).closest('.hud-panel').data('slot'));
        });

        $('.hud-panel-back').on('click', goBackPanel);

        /* « Agrandir » : étend le panneau sur toute la largeur
         * disponible, SANS changer de page (retours joueurs juillet
         * 2026) — lire ou répondre au forum tient mieux en grand.
         * État persisté comme les panneaux eux-mêmes. */
        $('.hud-panel-fullpage').on('click', function () {
            var wide = !$('#hud').hasClass('hud--panel-wide');
            $('#hud').toggleClass('hud--panel-wide', wide);
            aooStore.set('hudPanelWide', wide ? '1' : '');
            $(this).attr('title', wide ? 'Réduire le panneau' : 'Agrandir le panneau');
        });

        if (aooStore.get('hudPanelWide') === '1') {
            $('#hud').addClass('hud--panel-wide');
            $('.hud-panel-fullpage').attr('title', 'Réduire le panneau');
        }

        /* ===== Formulaires dans les panneaux =====
         * Un formulaire dont l'action a un équivalent fragment est
         * envoyé en AJAX vers ce fragment et sa réponse remplace le
         * contenu du panneau (mot de passe, mail…) — sinon l'envoi
         * naviguerait vers la page héritée. Les autres formulaires
         * (récompenses, recherche…) gardent l'envoi normal. */
        $(document).on('submit', '.hud-panel-content form', function (e) {
            if (tutorialActive()) {
                return;
            }
            var fragment = panelUrl($(this).attr('action') || '');
            if (!fragment) {
                return;
            }
            e.preventDefault();
            var $content = $(this).closest('.hud-panel-content');
            $.post(fragment, $(this).serialize())
                .done(function (data) {
                    $content.html(data);
                    applyAnimationQuality();
                })
                .fail(function () {
                    $content.html('<p class="hud-feed-empty">Impossible d\'envoyer le formulaire.</p>');
                });
        });

        $(document).on('keydown', function (e) {
            if (e.key === 'Escape' && openPanels.length) {
                closePanelAt(openPanels.length - 1);
            }
        });

        /* childList sans subtree : seul le remplacement du contenu de
         * #ajax-data (view.js .html()) déclenche — ni notre propre
         * déplacement (nœud profond), ni les mises à jour de .card-text
         * après une action. */
        var ajaxData = document.getElementById('ajax-data');
        if (ajaxData) {
            new MutationObserver(function () {
                /* Mutations issues de composeSelection : ignorer. */
                if (selfCompose) {
                    selfCompose = false;
                    return;
                }
                relocateCardActions();
                renderIdleSelection();
                /* Mobile : montrer le résultat de l'observation — le
                 * carrousel rejoint la position sélection. */
                if (isMobileViewport() && ajaxData.childNodes.length) {
                    scrollCarouselTo(1, true);
                }
            }).observe(ajaxData, { childList: true });
            relocateCardActions();
            renderIdleSelection();
        }

        /* Fermer depuis le panneau : observe.js (handler direct) cache
         * déjà #ui-card ; on vide aussi le panneau d'actions. (Le
         * bouton est masqué dans la grille, gardé par prudence.) */
        $('#hud-actions').on('click', '.close-card', function () {
            $('#hud-actions').empty();
        });

        /* Confirmation par bouton : premier clic ARME le bouton (il
         * s'élargit en pleine ligne avec son nom + annuler), second
         * clic exécute. Listener en phase capture : il précède le
         * handler direct d'observe.js et permet de le court-circuiter.
         * Épingle aussi window.visible — observe.js est ré-exécuté par
         * les résultats d'action et remettait son « révélateur de
         * noms » qui élargissait tous les boutons. */
        var actionsEl = document.getElementById('hud-actions');
        if (actionsEl) {
            actionsEl.addEventListener('click', function (e) {
                window.visible = true;

                var btn = e.target.closest('.action');
                if (!btn || !actionsEl.contains(btn)) {
                    disarmActions();
                    return;
                }

                /* Boutons de NAVIGATION (Marchander, Apprendre…) : un
                 * lien autour, pas de data-action — rien à confirmer,
                 * le routeur de panneaux prend le clic directement. */
                if (!btn.dataset.action && btn.closest('a[href]')) {
                    disarmActions();
                    return;
                }

                if (e.target.closest('.hud-action-cancel')) {
                    e.preventDefault();
                    e.stopPropagation();
                    disarmActions();
                    return;
                }

                /* Fermer ne se confirme pas : le clic file directement vers
                 * observe.js (qui cache #ui-card) — c'est aussi le chemin de
                 * l'auto_close_card du tutoriel, qui ne clique qu'une fois. */
                if (btn.classList.contains('close-card')) {
                    disarmActions();
                    return;
                }

                /* Impossible here, or not affordable: says why, nothing to confirm */
                if (btn.dataset.refusal !== undefined || btn.dataset.lacking !== undefined) {
                    e.preventDefault();
                    e.stopPropagation();
                    disarmActions();
                    showHint(btn, '');
                    return;
                }

                if (!btn.classList.contains('hud-action--armed')) {
                    e.preventDefault();
                    e.stopPropagation();
                    disarmActions();
                    btn.classList.add('hud-action--armed');
                    $(btn).append(
                        '<span class="hud-action-cancel" title="Annuler">'
                        + '<span class="ra ra-cancel"></span></span>'
                    );
                    /* Nom dans le bandeau bas, persistant tant qu'armé :
                     * nom en Goudy, consigne en dessous — le bandeau
                     * remplit l'espace vide du panneau au lieu d'une
                     * ligne grise noyée. */
                    var instruction = 'cliquez à nouveau pour confirmer';
                    showHint(btn, instruction);
                    window.reachRadar.show(btn, function (reach) {
                        showHint(btn, reach + ' · ' + instruction);
                    });
                    return;
                }

                /* Armé : on laisse filer le clic vers observe.js */
                disarmActions();
            }, true);

            /* A click or a right click anywhere else gives the action up.
             * Capture phase: the board's own handlers stop the event. */
            ['click', 'contextmenu'].forEach(function (type) {
                document.addEventListener(type, function (e) {
                    if (!actionsEl.contains(e.target)) {
                        disarmActions();
                    }
                }, true);
            });
        }

        /* The hint of an action button: its name, its cost (the [tooltip]
         * of the icon — on a narrow screen that pop-up is hidden, the
         * strip's scroll box clipped it), then the instruction. */
        function showHint(btn, tip) {
            var cost = $(btn).find('[tooltip]').attr('tooltip') || '';
            var why = btn.dataset.refusal || btn.dataset.lacking || '';
            var $tip = $('<span class="hud-action-hint-tip"></span>')
                .text([cost, why, tip].filter(Boolean).join(' · '));

            $('#hud-action-hint').remove();
            $('<div id="hud-action-hint"></div>')
                .append($('<span class="hud-action-hint-name"></span>').text(btn.getAttribute('aria-label') || btn.title || ''))
                .append($tip)
                .appendTo(hintHost());
            placeHint(btn);
        }

        /* Where the hint lives: on a narrow screen the selection pane,
         * as a later sibling of the card, so it paints over the speech
         * plaque whatever the strip's scroll box does; on desktop the
         * actions panel, its own positioned box. */
        function hintHost() {
            return isMobileViewport() ? '#hud-sel-pane' : '#hud-actions';
        }

        /* Narrow screen: the hint sits just above the action strip, over
         * the bottom of the card, next to the button that was pressed.
         * Wide screen: at the bottom of the panel, or at its top when the
         * button would cover it. */
        function placeHint(btn) {
            var strip = document.getElementById('hud-actions');
            var hint = document.getElementById('hud-action-hint');
            if (!strip || !hint) {
                return;
            }
            if (isMobileViewport()) {
                hint.style.bottom = (strip.offsetHeight + 8) + 'px';
                return;
            }
            followScroll();
            if (btn.getBoundingClientRect().bottom > hint.getBoundingClientRect().top) {
                hint.style.top = '8px';
                hint.style.bottom = 'auto';
            }
        }

        /* Wide screen: the hint is anchored to the panel's content, so it is
         * shifted by the scroll offset to stay in the visible frame. */
        function followScroll() {
            $('#hud-actions > #hud-action-hint')
                .css('transform', 'translateY(' + $('#hud-actions').scrollTop() + 'px)');
        }
        $('#hud-actions').on('scroll', followScroll);

        function disarmActions() {
            window.reachRadar.clear();
            $('#hud-actions .hud-action--armed')
                .removeClass('hud-action--armed')
                .find('.hud-action-cancel').remove();
            $('#hud-actions .hud-action-cancel').remove();
            $('#hud-action-hint').remove();
        }

        /* Survol desktop : nom et coût dans le bandeau, l'info-bulle
         * CSS étant coupée par le défilement du panneau. Une action
         * armée garde le sien. */
        $('#hud-actions').on('mouseenter', '.action', function () {
            if (!isMobileViewport() && !$('#hud-actions .hud-action--armed').length) {
                showHint(this, '');
            }
        }).on('mouseleave', '.action', function () {
            if (!isMobileViewport() && !$('#hud-actions .hud-action--armed').length) {
                $('#hud-action-hint').remove();
            }
        });

        /* Appui long mobile (contextmenu) : afficher le nom de
         * l'action en bandeau au lieu du menu contextuel. */
        var hintTimer = null;
        $('#hud-actions').on('contextmenu', '.action', function (e) {
            e.preventDefault();
            showHint(this, '');
            clearTimeout(hintTimer);
            hintTimer = setTimeout(function () {
                $('#hud-action-hint').remove();
            }, 1600);
        });

        $('.hud-tab').on('click', function () {
            var tab = $(this).data('tab');

            $('.hud-tab').removeClass('hud-tab--active');
            $(this).addClass('hud-tab--active');

            $('#hud-feed-mdj').toggle(tab === 'mdj');
            $('#hud-feed-events').toggle(tab === 'events');
            $('#hud-mdj-form').toggle(tab === 'mdj');

            if (tab === 'events') {
                markEventsSeen();
            }

            /* Onglet actif persisté par onglet navigateur : un
             * rechargement rouvre le flux qu'on lisait. */
            aooStore.set('hudFeedTab', tab);

            loadFeed(tab);
        });

        if (aooStore.get('hudFeedTab') === 'events') {
            $('.hud-tab[data-tab="events"]').trigger('click');
        }

        /* Saisie du message du jour façon chat : POST vers le endpoint
         * existant (account.php?mdj) puis rechargement du flux. */
        $('#hud-mdj-form').on('submit', function (e) {
            e.preventDefault();

            var text = $.trim($('#hud-mdj-input').val());
            if (!text) {
                return;
            }

            var $btn = $(this).find('button');
            $btn.prop('disabled', true);

            $.post('account.php?mdj', {
                'text': text,
                'author-id': $('#player-avatar').data('id'),
                'edit-id': $('#hud-mdj-form').data('editId') || 0
            })
                .done(function (data) {
                    if (String(data).indexOf('Changement de personnage') !== -1
                        || String(data).indexOf('Message introuvable') !== -1) {
                        alert('Erreur lors de la sauvegarde du message du jour, veuillez réessayer.');
                        return;
                    }
                    /* Message posté : champ vidé ET rendu — le clavier
                     * mobile se referme (blur). */
                    mdjEditMode(null);
                    $('#hud-mdj-input').trigger('blur');
                    loadFeed('mdj');
                    propagateMdj();
                })
                .fail(function () {
                    alert('Erreur lors de la sauvegarde du message du jour.');
                })
                .always(function () {
                    $btn.prop('disabled', false);
                });
        });

        /* Edit mode: the input refilled with one of the player's own
         * messages, the form remembering which entry to supersede.
         * Escape or an empty submit leaves it. */
        function mdjEditMode($item) {
            var $form = $('#hud-mdj-form');
            var $input = $('#hud-mdj-input');
            $('.hud-feed-item--editing').removeClass('hud-feed-item--editing');
            if ($item) {
                $form.data('editId', $item.data('logId')).addClass('hud-mdj-form--editing');
                $item.addClass('hud-feed-item--editing');
                $input.val($item.data('text')).attr('placeholder', 'Modifier le message… (Échap pour annuler)').trigger('focus');
            } else {
                $form.removeData('editId').removeClass('hud-mdj-form--editing');
                $input.val('').attr('placeholder', 'Votre message du jour…');
            }
        }

        $('#hud-feed-mdj').on('click', '.hud-mdj-edit', function () {
            mdjEditMode($(this).closest('.hud-feed-item--mdj'));
        });

        /* Enter sends, Shift+Enter breaks the line; on a touch keyboard
         * (no Shift) Enter breaks the line and the button sends. */
        $('#hud-mdj-input').on('keydown', function (e) {
            if (e.key === 'Escape' && $('#hud-mdj-form').data('editId')) {
                mdjEditMode(null);
            }
            if (e.key === 'Enter' && !e.shiftKey && !window.matchMedia('(pointer: coarse)').matches) {
                e.preventDefault();
                $('#hud-mdj-form').trigger('submit');
            }
        });

        $('#hud-feed-refresh').on('click', function () {
            /* Les DEUX flux, pas seulement l'onglet ouvert : le bouton
             * est unique et visuellement rattaché aux deux onglets —
             * basculer sur l'autre après un rafraîchissement y montrait
             * encore l'état d'avant. */
            loadFeed('mdj');
            loadFeed('events');

            /* Le message du jour affiché ailleurs doit suivre : sans
             * cela les personnages gardaient leur ancien message tant
             * que la page n'était pas rechargée (retours joueurs
             * juillet 2026) — re-observation de la sélection (bulle du
             * bandeau bas) et rechargement du panneau ouvert (fiche). */
            refreshSelection();
            reloadAllPanels();
        });

        fitMinimap();
        centerMap();
        initDamierZoom();
        initPinchZoom();
        initPullToRefresh();
        initTheaterMode();
        initItemSheet();
        initSelectionMemory();
        initMapLayers();
        applyAnimationQuality();
        fixWebkitAnimLayers();
        /* Chromium on Android drops, on some frames, what the board paints
         * over a composited sliding layer: there the layers are repainted
         * (AnimatedLayersView). */
        if (/Android.*Chrome\//.test(navigator.userAgent)) {
            document.documentElement.classList.add('chromium-android');
        }
        fitDamier();
        buildMapRulers();
        redrawBlockedMarkers();

        /* Réglages mémorisés du damier : zoom retrouvé après tout
         * rechargement, panoramique retrouvé hors déplacement. */
        initDamierMemory();
        initBoardPolling();
        var savedZoom = parseFloat(aooStore.get(DAMIER_ZOOM_KEY));
        if (savedZoom > 1) {
            setDamierZoom(savedZoom);
        }
        restorePan();
        $(window).on('resize', function () {
            fitMinimap();
            centerMap();
            fitDamier();
            buildMapRulers();
            redrawBlockedMarkers();
        });

        /* The frame also changes size while the window does not: panels
         * moved into the carousel by initMobile, a side panel filling up.
         * Only a change of the frame's own box refits, so the refit
         * cannot feed itself. */
        var damierFrame = document.getElementById('game-map');
        if (damierFrame && window.ResizeObserver) {
            var fittedBox = '';
            new ResizeObserver(function () {
                var box = damierFrame.clientWidth + 'x' + damierFrame.clientHeight;
                if (box === fittedBox) {
                    return;
                }
                fittedBox = box;
                fitDamier();
                buildMapRulers();
                redrawBlockedMarkers();
            }).observe(damierFrame);
        }

        /* La carte est re-rendue après un déplacement (view.js) : la
         * taille, les règles et les ⛔ se recalent après chaque vague
         * de mutations. Les mutations qui ne concernent QUE nos ⛔
         * sont ignorées — sans ce filtre, le redraw des marqueurs
         * redéclencherait l'observer en boucle (150 ms). Observé sur
         * #game-map (pérenne) : hudRefreshAfterMove remplace tout le
         * contenu, dont le nœud #view lui-même. */
        var viewEl = document.getElementById('game-map');
        if (viewEl) {
            var rulerTimer = null;
            new MutationObserver(function (muts) {
                var relevant = muts.some(function (m) {
                    var nodes = Array.prototype.slice.call(m.addedNodes)
                        .concat(Array.prototype.slice.call(m.removedNodes));
                    return nodes.some(function (n) {
                        var marker = n.classList && n.classList.contains('blocked-tile-marker');
                        var rulers = n.id === 'hud-svg-coords';
                        return !marker && !rulers;
                    });
                });
                if (!relevant) {
                    return;
                }
                clearTimeout(rulerTimer);
                rulerTimer = setTimeout(function () {
                    fitDamier();
                    buildMapRulers();
                    redrawBlockedMarkers();
                }, 150);
            }).observe(viewEl, { childList: true, subtree: true });
        }

        initMobile();

        /* La minimap n'a sa taille définitive qu'une fois déplacée
         * dans le carrousel (mobile, initMobile) : la première mesure
         * de fitMinimap est faite trop tôt et peut valoir zéro — or
         * les images du volet sont absolues dans leur wrapper, sans
         * mesure correcte il reste en 0×0 (carte invisible). Re-mesure
         * après le déplacement, puis à chaque changement de taille du
         * bloc (barre d'adresse mobile, rotation, resize). */
        fitMinimap();
        if (window.ResizeObserver) {
            var minimapBox = document.getElementById('hud-minimap');
            if (minimapBox) {
                new ResizeObserver(function () {
                    fitMinimap();
                }).observe(minimapBox);
            }
        }
    });

})();
