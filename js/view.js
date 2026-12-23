$(document).ready(function(){


    window.clickedCases = [];

    // Caracs panel persistence: cookie so MenuView can inline the
    // panel server-side on the next page render. That eliminates the
    // post-reload pop-in / layout shift the previous AJAX restore had.
    function setCaracsCookie(open) {
        document.cookie = 'caracs_panel_open=' + (open ? '1' : '0') + '; path=/; SameSite=Lax';
    }

    $(document).on('click', '#show-caracs', function() {
        // Wait for the MenuView click handler to toggle visibility.
        setTimeout(function() {
            setCaracsCookie($('#load-caracs').is(':visible'));
        }, 100);
    });

    /**
     * Programmatic close: hide the panel and clear the cookie so it
     * stays closed across reloads. Tutorial steps call this when they
     * need the panel out of the way.
     */
    window.closeCaracsPanel = function() {
        $('#load-caracs').hide();
        setCaracsCookie(false);
    };

    /**
     * Programmatic open: AJAX-load the panel content and show it,
     * then mark the cookie so the server inlines it on the next
     * reload. No fadeIn — this is for tutorial-driven setup, not
     * user click feedback.
     */
    window.openCaracsPanel = function() {
        var $panel = $('#load-caracs');
        if ($panel.is(':visible') && $panel.children().length) {
            setCaracsCookie(true);
            return;
        }
        $.ajax({
            type: 'POST',
            url: 'load_caracs.php',
            success: function(data) {
                $panel.html(data).show();
                setCaracsCookie(true);
            }
        });
    };

    // Player display option: ⛔ on every blocked tile across the
    // whole map. Driven by window.showBlockedTiles (set server-side
    // in MainView from the showBlockedTiles player option, gated to
    // false during a tutorial session so the tutorial's own scoped
    // markers stay solo). Uses the shared helper from blocked-tiles.js.
    //
    // Markers are appended inside #svg-container (which is already
    // position:relative) so they ride along with the map when #view
    // scrolls horizontally — no scroll listener / recompute needed.
    if (window.showBlockedTiles && typeof window.drawBlockedTileMarkers === 'function') {
        var $svgContainer = $('#svg-container');
        var redrawBlockedTiles = function() {
            window.drawBlockedTileMarkers(null, 'blocked-tile-marker', $svgContainer);
        };
        redrawBlockedTiles();
        window.addEventListener('resize', redrawBlockedTiles);
    }

    // Right-click coordinate tool (admins only — players get no popup,
    // their right-click stays dedicated to the line-of-fire tool)
    $(document).on('contextmenu', '.case', function(e) {

        if(!window.isAdmin) {
            return;
        }

        e.preventDefault();

        var coords = $(this).data('coords');

        if(!coords) {
            return;
        }

        /* Coordonnées complètes x,y,z,plan : copiables telles quelles
         * dans la console (ex. « tp <joueur> 0,1,0,gaia »). Repli sur
         * x,y si le SVG en cache précède l'attribut data-coords-full. */
        var coordsFull = $(this).data('coords-full') || coords;

        var html = '<button id="admin-coords-close" title="Fermer">✕</button><div id="case-coords"><button OnClick="copyToClipboard(this);">'+ coordsFull +'</button>' +
            '<br><button onclick="teleport(\'' + coords + '\')">TP</button></div>';

        $('#admin-coords').html(html);

        /* La boîte se pose à l'endroit du clic (bornée aux bords de
         * l'écran), plus au coin fixe de la page. */
        var box = document.getElementById('admin-coords');
        box.style.right = 'auto';
        box.style.bottom = 'auto';
        var bx = Math.min(e.clientX + 10, window.innerWidth - box.offsetWidth - 12);
        var by = Math.min(e.clientY + 10, window.innerHeight - box.offsetHeight - 12);
        box.style.left = Math.max(6, bx) + 'px';
        box.style.top = Math.max(6, by) + 'px';

        // Bind close button
        $('#admin-coords-close').off('click').on('click', function(e) {
            e.stopPropagation();
            $('#admin-coords').html('');
        });
    });



    /**
     * Rafraîchit le sprite d'UNE entité du damier en place (bascule
     * blessé/réparé d'un bâtiment) : le plateau est un SVG inline chargé
     * avec la page, patcher les deux nœuds <image> (avatar + ombre)
     * évite de re-télécharger tout le plateau. Appelé par la réponse
     * d'action.php quand la cible est une structure.
     */
    window.aooUpdateBoardSprite = function(id, href){
        /* nœuds émis par View.php : id="players{id}" et son ombre */
        ['', '-shadow'].forEach(function(suffix){
            var node = document.getElementById('players' + String(id) + suffix);
            if(node && node.tagName.toLowerCase() === 'image'){
                node.setAttribute('href', href);
                node.setAttribute('xlink:href', href);
            }
        });
    };

    /**
     * Map bindings live on the SVG's own nodes (.case tiles, #go-rect),
     * so they die whenever the map markup is replaced. Exposed as
     * window.bindMapView so the HUD can rebind after an AJAX view swap
     * (js/hud.js hudRefreshAfterMove) — legacy full reloads simply call
     * it once at ready.
     */
    /**
     * Ligne de tir sur le damier : demandée EXPLICITEMENT par clic
     * droit (desktop) ou appui long (mobile) sur une case — un clic
     * gauche en dessinait trop. api/map/line_of_fire.php renvoie la
     * case du tireur, la case visée et les cases bloquantes. On trace
     * une vraie ligne de centre à centre, terminée par une flèche de
     * direction — verte tant que la trajectoire est libre, rouge à
     * partir du premier obstacle, un point sur chaque case bloquante.
     * Redemander la même case efface (bascule) ; un clic gauche efface
     * aussi.
     */
    var lofShownFor = null;         /* data-coords de la case tracée */
    var lofSuppressClickUntil = 0;  /* l'appui long ne doit pas cliquer */

    /* Génération du damier actuellement à l'écran.
     *
     * Le tracé se demande en DEUX allers-retours (observe.php, puis
     * api/map/line_of_fire.php) : entre le clic droit et le dessin, le
     * joueur a largement le temps de se déplacer. Le damier est alors
     * remplacé — ce qui efface bien les marques — puis la réponse en vol
     * arrive et redessine l'ANCIENNE trajectoire sur le NOUVEAU damier,
     * que plus rien ne viendra effacer.
     *
     * Chaque effacement et chaque reconstruction du damier incrémentent ce
     * compteur ; une réponse née sous une autre génération est jetée. */
    var lofGeneration = 0;

    function removeLofMarks(){
        $('.lof-mark').remove();
    }

    /* Efface ET invalide : toute réponse encore en vol sera jetée.
       Utilisé par le clic gauche, la bascule du clic droit, et la
       reconstruction du damier (bindMapView). */
    window.clearLineOfFire = function(){
        lofShownFor = null;
        lofGeneration++;
        removeLofMarks();
    };

    /* Charge le panneau d'observation d'une case.
     *
     * C'est LUI qui porte les boutons d'action, et donc la cible réelle
     * (data-target-id). Extrait du clic gauche pour que le clic droit
     * sélectionne lui aussi : sans ça, on pouvait tracer une ligne de tir
     * vers un personnage et frapper celui d'avant.
     *
     * options.force : refait la requête au lieu de resservir le cache —
     * c'est ce que faisait le clic gauche après avoir retiré le marqueur
     * de réinitialisation.
     * options.done  : rappelé une fois le panneau en place.
     */
    function openObservation(coords, options){
        options = options || {};

        /* La case et l'entité regardée font DEUX panneaux différents : sans
           l'entité dans la clé, choisir une enclume puis recliquer la case
           resservait l'enclume, ou l'inverse. */
        var entity = options.entity || 0;
        var cacheKey = entity ? coords + '#' + entity : coords;
        var payload = {'coords': coords};

        if(entity){ payload.entity = entity; }

        if(!options.force && window.clickedCases[cacheKey]){
            /* The HUD remembers the observed tile from the observe.php
               request (js/hud.js): a card served from this cache must be
               remembered too, or the refresh after an action re-observes
               the tile seen before. */
            aooStore.set('hudSelCoords', coords);
            if(entity){ aooStore.set('hudSelEntity', entity); }
            else{ aooStore.remove('hudSelEntity'); }
            $('#ajax-data').html(window.clickedCases[cacheKey]);
            if(options.done){ options.done(); }
            return;
        }

        $.ajax({
            type: "POST",
            url: 'observe.php',
            data: payload,
            success: function(data){
                $('#ajax-data').html(data);
                window.clickedCases[cacheKey] = data;
                if(options.done){ options.done(); }
            }
        });
    }

    /* « aussi ici : … » — rouvrir le panneau SUR cette entité, pour pouvoir
       agir dessus. Délégué depuis un fichier statique et non depuis le
       fragment : le fragment est réinjecté à chaque panneau, un handler posé
       dedans s'empilerait. */
    $(document).on('click.aooOther', 'a.case-other', function(e){
        e.preventDefault();

        var $link = $(this);
        var coords = $link.attr('data-observe-coords');
        var entity = parseInt($link.attr('data-observe-entity'), 10);

        if(!coords || !entity){ return; }

        openObservation(coords, {force: true, entity: entity});
    });

    function requestLineOfFire($case, passWall){
        passWall = !!passWall;
        var coords = $case.attr('data-coords');
        if(!coords){
            return;
        }
        var traceKey = coords + (passWall ? '|pass-wall' : '|blocked-by-wall');
        if(lofShownFor === traceKey){
            window.clearLineOfFire();
            return;
        }
        var parts = coords.split(',');
        var asked = lofGeneration;
        $.getJSON('api/map/line_of_fire.php', {x: parts[0], y: parts[1], passWall: passWall ? 1 : 0}, function(data){
            /* Le damier a changé pendant le vol de la requête (déplacement,
               rafraîchissement) : ce tracé ne parle plus de ce qu'on voit. */
            if(asked !== lofGeneration){
                return;
            }
            /* tiles vide : case adjacente au joueur. */
            if(!data || !data.tiles || !data.tiles.length){
                window.clearLineOfFire();
                return;
            }
            window.showLineOfFire(data.from, data.to, data.blocker, data.blockers, data.characters, data.obstacles, data.passWall);
            lofShownFor = traceKey;
        });
    }

    window.showLineOfFire = function(from, to, blocker, blockers, characters, obstacles, passWall){

        /* On efface les marques précédentes SANS invalider la génération :
           celle-ci ne change qu'avec le damier ou sur effacement voulu.
           L'invalider ici ferait perdre au dernier tracé demandé une course
           contre un tracé plus ancien mais arrivé avant lui. */
        removeLofMarks();
        lofShownFor = null;

        /* Centre (pixels SVG) d'une case logique — null si hors damier. */
        function tileCenter(tile){
            var $case = $('.case[data-coords="'+ tile[0] +','+ tile[1] +'"]').first();
            if(!$case.length){
                return null;
            }
            return {
                x: parseFloat($case.attr('x')) + 25,
                y: parseFloat($case.attr('y')) + 25
            };
        }

        var svg = $('.case').first().closest('svg');
        var a = tileCenter(from);
        var b = tileCenter(to);
        if(!svg.length || !a || !b){
            return;
        }

        function segment(p1, p2, color){
            var line = document.createElementNS('http://www.w3.org/2000/svg', 'line');
            line.setAttribute('class', 'lof-mark');
            line.setAttribute('x1', p1.x);
            line.setAttribute('y1', p1.y);
            line.setAttribute('x2', p2.x);
            line.setAttribute('y2', p2.y);
            line.setAttribute('stroke', color);
            line.setAttribute('stroke-width', '4');
            line.setAttribute('stroke-linecap', 'round');
            line.setAttribute('stroke-dasharray', '9 7');
            line.setAttribute('pointer-events', 'none');
            svg[0].appendChild(line);
        }

        /* Pointe de flèche à l'arrivée : la direction du tir se lit
           d'un coup d'œil, même quand le trajet sort de l'écran. */
        function arrowHead(p1, p2, color){
            var ang = Math.atan2(p2.y - p1.y, p2.x - p1.x);
            var len = 14, half = 6;
            var bx = p2.x - len * Math.cos(ang);
            var by = p2.y - len * Math.sin(ang);
            var head = document.createElementNS('http://www.w3.org/2000/svg', 'polygon');
            head.setAttribute('class', 'lof-mark');
            head.setAttribute('points',
                p2.x + ',' + p2.y + ' '
                + (bx + half * Math.sin(ang)) + ',' + (by - half * Math.cos(ang)) + ' '
                + (bx - half * Math.sin(ang)) + ',' + (by + half * Math.cos(ang)));
            head.setAttribute('fill', color);
            head.setAttribute('pointer-events', 'none');
            svg[0].appendChild(head);
        }

        function projectOnLine(center){
            var dx = b.x - a.x;
            var dy = b.y - a.y;
            var t = ((center.x - a.x) * dx + (center.y - a.y) * dy) / (dx * dx + dy * dy);
            t = Math.max(0, Math.min(1, t));
            return {x: a.x + t * dx, y: a.y + t * dy};
        }

        function point(center, color, label){
            var dot = document.createElementNS('http://www.w3.org/2000/svg', 'circle');
            dot.setAttribute('class', 'lof-mark');
            dot.setAttribute('cx', center.x);
            dot.setAttribute('cy', center.y);
            dot.setAttribute('r', '6');
            dot.setAttribute('fill', color);
            dot.setAttribute('pointer-events', 'none');
            svg[0].appendChild(dot);

            if(label){
                var text = document.createElementNS('http://www.w3.org/2000/svg', 'text');
                text.setAttribute('class', 'lof-mark');
                text.setAttribute('x', center.x);
                text.setAttribute('y', center.y - 9);
                text.setAttribute('text-anchor', 'middle');
                text.setAttribute('fill', color);
                text.setAttribute('stroke', 'rgba(255,255,255,0.9)');
                text.setAttribute('stroke-width', '2');
                text.setAttribute('paint-order', 'stroke');
                text.setAttribute('font-size', '12');
                text.setAttribute('font-weight', 'bold');
                text.setAttribute('pointer-events', 'none');
                text.textContent = label;
                svg[0].appendChild(text);
            }
        }

        var blockerCenter = blocker ? tileCenter(blocker) : null;
        var green = 'rgba(60, 170, 60, 0.85)';
        var orange = 'rgba(235, 145, 20, 0.95)';
        var red = 'rgba(205, 40, 40, 0.9)';
        var events = [];
        var redTiles = {};
        (blockers || []).forEach(function(tile){
            redTiles[tile[0] + ',' + tile[1]] = true;
        });
        (characters || []).forEach(function(tile){
            if(redTiles[tile[0] + ',' + tile[1]]){ return; }
            var center = tileCenter(tile);
            if(center){ events.push({point: projectOnLine(center), color: orange, label: '-2'}); }
        });
        var markedObstacleTiles = {};
        (obstacles || []).forEach(function(tile){
            var center = tileCenter(tile);
            var key = tile[0] + ',' + tile[1];
            if(center && passWall && !markedObstacleTiles[key]){
                events.push({point: projectOnLine(center), color: red, label: '-5'});
                markedObstacleTiles[key] = true;
            }
        });
        (blockers || []).forEach(function(tile){
            var center = tileCenter(tile);
            var key = tile[0] + ',' + tile[1];
            if(center && !markedObstacleTiles[key]){
                events.push({point: projectOnLine(center), color: red, label: passWall ? '-5' : ''});
                markedObstacleTiles[key] = true;
            }
        });
        if(blockerCenter){
            var hasBlockerMarker = (blockers || []).some(function(tile){
                return tile[0] === blocker[0] && tile[1] === blocker[1];
            });
            var blockerKey = blocker[0] + ',' + blocker[1];
            if(!hasBlockerMarker && !markedObstacleTiles[blockerKey]){
                events.push({point: projectOnLine(blockerCenter), color: red, label: passWall ? '-5' : ''});
            }
        }
        events.sort(function(left, right){
            var leftDistance = Math.hypot(left.point.x - a.x, left.point.y - a.y);
            var rightDistance = Math.hypot(right.point.x - a.x, right.point.y - a.y);
            return leftDistance - rightDistance;
        });

        var cursor = a;
        var currentColor = green;
        events.forEach(function(event){
            segment(cursor, event.point, currentColor);
            currentColor = event.color;
            point(event.point, event.color, event.label);
            cursor = event.point;
        });
        segment(cursor, b, currentColor);
        arrowHead(a, b, currentColor);

        /* Keep rendering characters and obstacle penalties along the full
           corridor, including after a blocking obstacle. */
    };

    window.bindMapView = function(pageLoad, observed){

    /* Damier neuf (chargement, ou remplacement après un déplacement par
       hudRefreshAfterMove) : les marques sont parties avec l'ancien
       balisage, mais l'état, lui, survivait — `lofShownFor` gardait une
       case d'avant le pas, et la prochaine demande sur cette même case
       l'effaçait au lieu de la tracer. On repart propre, et toute réponse
       née avant ce damier est désormais périmée. */
    window.clearLineOfFire();

    /* Ligne de tir à la demande : clic droit, ou appui long tactile
       (500 ms sans bouger). L'appui long ne doit pas déclencher le
       clic d'observation qui suivrait au relâcher — fenêtre de
       suppression courte. */
    /* Le clic droit SÉLECTIONNE aussi : ce qu'on trace est ce qu'on frappe.
     *
     * L'observation d'abord, le tracé ensuite — l'injection du panneau dans
     * #ajax-data efface le tracé si elle vient après. */
    $('.case').off('contextmenu.lof').on('contextmenu.lof', function(e){
        e.preventDefault();
        var $case = $(this);
        var coords = $case.attr('data-coords');
        if(!coords){
            return;
        }
        openObservation(coords, {done: function(){
            /* The action buttons are rendered into #ajax-data after the
               observation; they are not children of the map cell. */
            var passWall = $('#ajax-data .action[data-pass-wall="1"]').length > 0;
            requestLineOfFire($case, passWall);
        }});
    });

    var lofPressTimer = null;
    $('.case').off('touchstart.lof touchend.lof touchmove.lof touchcancel.lof')
        .on('touchstart.lof', function(){
            var $case = $(this);
            clearTimeout(lofPressTimer);
            lofPressTimer = setTimeout(function(){
                lofSuppressClickUntil = Date.now() + 800;
                requestLineOfFire($case);
            }, 500);
        })
        .on('touchend.lof touchmove.lof touchcancel.lof', function(){
            clearTimeout(lofPressTimer);
        });

    $('.case').off('click').on('click', function(e){

        if(Date.now() < lofSuppressClickUntil){
            /* Relâcher d'un appui long : le tracé vient d'être demandé,
               ne pas ouvrir l'observation ni l'effacer. */
            return false;
        }

        window.clearLineOfFire();

        // Block clicks if tutorial overlay is in blocking mode
        if ($('#tutorial-overlay').hasClass('blocking')) {
            return false;
        }

        $('#destroy-rect').hide();
        $('#destroy-img').hide();

        $('#go-rect').hide();
        $('#go-img').hide();


        var coords = $(this).data('coords');

        var i = $(this).attr('x');
        var j = $(this).attr('y');


        var $case = $('[x="'+ i +'"][y="'+ j +'"]');

        let [x, y] = coords.split(',');


        /* Bouton Aller : proposé si la case est adjacente ET si le serveur
           ne refusera pas le pas.
           On lisait ici les calques dessinés pour deviner qu'un joueur
           occupait la case — un troisième prédicat, muet sur les
           ressources et les cases interdites, qui laissait offrir un
           « Aller » que `go.php` refusait ensuite par une alerte. Le
           verdict est maintenant porté par la case elle-même.

           Reste la case du joueur, qui porte elle aussi la classe `go` (le
           voisinage est un 3×3 centré) : personne ne se bloque soi-même,
           donc le serveur ne la marque pas — on l'écarte ici. */
        var isOwnTile = coords === $('#current-player-avatar').attr('data-coords');
        var blocked = $(this).attr('data-blocked') !== undefined || isOwnTile;

        if($case.hasClass('go') && !blocked){

            /* An empty cell up high: the button sits on the cell the jump lands
               on, where the shrunk level below draws it (LowerLevelView); it
               still moves to the empty cell picked */
            var size = Number($case.attr('width')) || 50;
            var at = {'x': Number(i), 'y': Number(j), 'width': size, 'height': size};
            var $lower = $('#svg-view g.lower-level');
            var landing = ($lower.data('landings') || {})[x +','+ y];
            if(landing){
                var center = String($lower.attr('data-center')).split(',').map(Number);
                var scale = landing[1];
                at = {
                    'x': center[0] + scale * (at.x - center[0]),
                    'y': center[1] + scale * (at.y - center[1]),
                    'width': size * scale,
                    'height': size * scale
                };
            }

            $('#go-rect')
                .show()
                .attr(at)
                .data('coords', x +','+ y);

            // The arrow keeps its place above the button, at the button's size
            var ratio = at.width / size;
            $('#go-img').show().attr({'x': at.x, 'y': at.y - 20 * ratio, 'width': at.width, 'height': at.height});
        }


        /* Marqueur de réinitialisation posé sur la case : on le retire et on
           RECHARGE, au lieu de resservir le panneau mis en cache. */
        if($('.clicked-cases-reseter[data-coords="'+ coords +'"]')[0] != null){

            $('.clicked-cases-reseter[data-coords="'+ coords +'"]').remove();

            openObservation(coords, {force: true});

            return false;
        }

        openObservation(coords);

        return false;
    });


    $('#go-rect').off('click').on('click', function(e){

        var coords = $(this).data('coords');

        /* Validate coords before sending */
        if (!coords || typeof coords !== 'string' || !coords.includes(',')) {
            console.error('Invalid coords for movement:', coords);
            alert('Erreur: coordonnées invalides');
            document.location.reload();
            return false;
        }

        /* The HUD's MVT pill reads "left/max": at 0 the server would only
           refuse, so refuse here without the round trip. */
        var mvtLeft = parseInt($('#hud-pill-mvt .hud-pill-value').text(), 10);
        if (mvtLeft === 0) {
            aooAlert('Pas assez de Mouvements.');
            return false;
        }

        $('#go-rect').off('click');

        /* In the HUD, the step's response carries the board, the feed and
           the observation. */
        var hudResponse = typeof window.hudApplyMove === 'function';

        /* HUD: the board slides at once, no gear. Elsewhere, the gear. */
        if (hudResponse) {
            $('#go-rect, #go-img').hide();
            window.hudSlideBoard(coords);
        } else {
            $('#go-img').attr('href', 'img/ui/view/gear.webp');
        }

        $.ajax({
            type: "POST",
            url: 'go.php',
            data: {
                'coords': coords,
                'hud': hudResponse ? 1 : 0,
                'feedLogId': $('#hud-feed-events [data-log-id]').attr('data-log-id') || 0
            },
            success: function(data)
            {
                if (data && typeof data === 'object') {

                    window.hudApplyMove(data, function () {
                        if (window.tutorialUI && window.tutorialUI.isActive) {
                            window.tutorialUI.onMoved(coords);
                        }
                    });

                    return false;
                }

                /* Not the step's board (a refusal, a confirmation, a death):
                   the board slides back where it was. */
                if (hudResponse) {
                    window.hudSlideBack();
                    $('#go-rect, #go-img').show();
                }

                if(data.trim() != ''){


                    $('#ajax-data').html(data);

                    return false;
                }

                // Notify tutorial system about successful movement
                if (window.tutorialUI && window.tutorialUI.isActive) {
                    console.log('[View] Notifying tutorial about movement to:', coords);

                    /* Reload once the server validated the move: an earlier
                       reload aborts the request, the move goes uncounted and
                       the aborted call flashes an error. */
                    window.notifyTutorial('movement', {
                        action: 'move',  // Required for validation
                        coords: coords,
                        timestamp: Date.now()
                    }, true).finally(function() {
                        document.location.reload();
                    });
                } else if (typeof window.hudRefreshAfterMove === 'function') {
                    // HUD: the view refreshes over AJAX (js/hud.js) —
                    // zoom and scroll of the damier are untouched.
                    window.hudRefreshAfterMove();
                } else {
                    // Old-school layout: reload the page
                    document.location.reload();
                }
            },
            error: function()
            {
                if (hudResponse) {
                    window.hudSlideBack();
                    $('#go-rect, #go-img').show();
                }
                $('#go-img').attr('href', 'img/ui/view/arrow.webp');
                window.bindMapView(false, true);
            }
        });
    });

    /* Arriver sur une case, c'est la regarder.
       Sinon on marche sans savoir ce qu'il y a sous ses pieds : depuis que
       marcher ne ramasse plus rien, une fleur ou une bourse ne se signalent
       QUE dans ce panneau, et il fallait penser à cliquer sa propre case.

       Ici plutôt que dans le déplacement : bindMapView est rappelé aussi bien
       au chargement de la page qu'après l'échange AJAX du damier (js/hud.js),
       les deux façons d'arriver quelque part. Un seul endroit les couvre.

       force : après un déplacement en AJAX, la page n'a pas été rechargée et
       window.clickedCases garde le panneau d'AVANT pour cette case. */
    var ownCoords = $('#current-player-avatar').attr('data-coords');

    /* Le tutoriel conduit ses propres panneaux, à son rythme : lui en ouvrir
       un dans le dos ferait valider des étapes que le joueur n'a pas faites.
       At page load tutorialUI only turns active after resume.php answers:
       the server's flag is the one that holds at this point. */
    /* On page load the HUD may reopen the saved selection instead: that
       panel would replace this one, so asking for both costs a request. */
    var hudRestores = pageLoad && window.hudRestoresSelection && window.hudRestoresSelection();

    /* observed: the step was refused, the player has not moved and the
       panel on screen still holds (go.php, the go-rect error handler) */
    /* Old-school layout: the panel is a floating card, not a side panel —
       it only opens on a click. */
    if (ownCoords && document.getElementById('hud') && !hudRestores && !observed && !window.TUTORIAL_IN_PROGRESS
        && !(window.tutorialUI && window.tutorialUI.isActive)) {

        openObservation(ownCoords, {force: true});
    }

    }; // end window.bindMapView

    window.bindMapView(true);
});
