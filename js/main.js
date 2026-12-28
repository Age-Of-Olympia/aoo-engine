



// copy to clipboard
function copyToClipboard(element) {
    var $temp = $("<input>");
    $("body").append($temp);
    $temp.val($(element).text()).select();
    document.execCommand("copy");
    $temp.remove();
    $(element).text('Copié!');
}


// load data on element
function load_data(data, element){

    if(!$(element)[0]){

        alert(data);

        return false;
    }

    $(element).html(data);
}

/* Live countdown rendered by the Faith ranking, including when the ranking
 * arrives later as a HUD panel fragment. */
(function () {
    var selector = '[data-faith-reward-countdown]';

    function initializeCountdown(element) {
        if (element.dataset.countdownInitialized) {
            return;
        }
        element.dataset.countdownInitialized = '1';

        var output = element.querySelector('[data-countdown-value]');
        var deadline = Number(element.dataset.deadline) * 1000;
        var timer = null;
        if (!output || !Number.isFinite(deadline)) {
            return;
        }

        function update() {
            var remaining = Math.max(0, deadline - Date.now());
            var seconds = Math.floor(remaining / 1000);
            var days = Math.floor(seconds / 86400);
            var hours = Math.floor((seconds % 86400) / 3600);
            var minutes = Math.floor((seconds % 3600) / 60);
            var rest = seconds % 60;
            var time = (days > 0 ? days + ' j ' : '')
                + String(hours).padStart(2, '0') + ' h '
                + String(minutes).padStart(2, '0') + ' min '
                + String(rest).padStart(2, '0') + ' s';
            output.textContent = time;

            if (remaining <= 0) {
                if (timer !== null) {
                    window.clearInterval(timer);
                }
            }
        }

        timer = window.setInterval(update, 1000);
        update();
    }

    function initializeWithin(node) {
        if (node.nodeType !== Node.ELEMENT_NODE) {
            return;
        }
        if (node.matches(selector)) {
            initializeCountdown(node);
        }
        node.querySelectorAll(selector).forEach(initializeCountdown);
    }

    function start() {
        initializeWithin(document.documentElement);
        new MutationObserver(function (records) {
            records.forEach(function (record) {
                record.addedNodes.forEach(initializeWithin);
            });
        }).observe(document.body, { childList: true, subtree: true });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();

/* Query counter (footer "N req"): the page's own SQL count, plus the
 * Server-Timing "db" entry of every XHR and fetch made since, plus the
 * requests that reached the network (a cached file has no transferSize).
 * Hovering lists the queries per request and the SQL time. A move or an
 * action starts the count over: it shows what that one gesture cost. */
document.addEventListener('DOMContentLoaded', function () {
    var counter = document.getElementById('query-counter');
    if (!counter || !window.PerformanceObserver) {
        return;
    }
    var queries = Number(counter.dataset.queries) || 0;
    var ms = Number(counter.dataset.ms) || 0;
    var http = 1;
    var lines = ['page : ' + queries + ' req'];

    function render() {
        counter.textContent = queries + ' req · ' + http + ' http';
        counter.title = Math.round(ms) + ' ms de SQL\n' + lines.join('\n');
    }

    var gestures = { 'go.php': 'Déplacement', 'action.php': 'Action' };
    $(document).ajaxSend(function (e, xhr, settings) {
        var gesture = gestures[String(settings.url).split('?')[0]];
        if (gesture) {
            queries = 0;
            ms = 0;
            http = 0;
            lines = [gesture];
            render();
        }
    });

    new PerformanceObserver(function (list) {
        list.getEntries().forEach(function (entry) {
            if (entry.transferSize > 0) {
                http++;
            }
            (entry.serverTiming || []).forEach(function (timing) {
                if (timing.name !== 'db') {
                    return;
                }
                var n = Number(timing.description) || 0;
                queries += n;
                ms += timing.duration;
                lines.push(entry.name.replace(location.origin + '/', '').split('?')[0] + ' : ' + n + ' req');
            });
        });
        render();
    }).observe({ type: 'resource', buffered: true });

    render();
});

/* Reopen a HUD panel on the fragment URL — or reload the page when
 * no panel host exists (full-page fallback). One copy of the dance
 * every gesture script used to carry inline. */
function aooPanelOrReload(url, title) {
    if (window.hudOpenPanel) {
        window.hudOpenPanel(url, title);
    } else {
        document.location.reload();
    }
}

function aooFetch(url,  payload = null, method = null,autoProcess = true) {
    const headers = { 'Content-Type': 'application/json' }
    const config = {
        method: method?method:payload ? 'POST' : 'GET',
        headers: {
            ...headers,
            //todo: add token
        },
    }
    if (payload) {
        config.body = JSON.stringify(payload)
    }

    return window
        .fetch(url, config)
        .then((response) => {
            if (response.ok) {
                if (autoProcess) {
                    return response.json()
                } else {
                    return Promise.resolve(response);
                }
            } else {
                const errorMessage = response.text()
                return Promise.reject(new Error(errorMessage))
            }
        })
}

/* Redirection demandée par le serveur : dans le HUD, une URL qui a un
 * équivalent fragment s'ouvre dans le panneau courant (hudNavigate) —
 * document.location éjectait le joueur du plateau vers la page héritée
 * après un achat/une vente (retours de playtest juillet 2026).
 * hudNavigate retombe lui-même sur document.location quand l'URL n'a
 * pas de fragment, et le repli ci-dessous couvre l'habillage hérité :
 * le comportement hors HUD est inchangé. */
function aooGoto(url) {

    if (window.hudNavigate) {

        window.hudNavigate(url);

        /* La redirection suit une action qui a changé les valeurs
         * vivantes du bandeau (or après un achat, sacoche après une
         * vente) : sans rechargement de page, il faut les recompter. */
        if (window.hudRefreshAfterAction) {

            window.hudRefreshAfterAction();
        }
        return;
    }

    document.location = url;
}

/* The endpoint's result message, shown as a modal when there is one;
 * resolves either way so the continuation can chain after it. */
function aooResultMessage(data) {
    var message = data && data.result && data.result.message ? data.result.message : '';
    return message ? aooAlert(message) : Promise.resolve();
}

/* One gesture call: a refusal (HTTP 200 + {error}) is SAID — a silent
 * reload looked like nothing happened — a network failure goes through
 * autoError, and the continuation runs only on success. One copy of
 * the branch every gesture script used to carry inline. */
function aooGestureFetch(url, payload, onSuccess) {
    return aooFetch(url, payload, null)
        .then(function (data) {
            if (data && data.error) {
                aooAlert(data.error);
                return;
            }
            if (onSuccess) {
                onSuccess(data);
            }
        })
        .catch(autoError());
}

function autoModal(data) {
    if (data.error) {
        aooAlert(data.error);
    }
    else if (data.result) {
        if (data.result.message && data.result.redirect) {
            /* Message PUIS redirection : l'alerte modale n'est pas bloquante */
            aooAlert(data.result.message).then(function () {
                aooGoto(data.result.redirect);
            });
            return;
        }
        if (data.result.message)
            aooAlert(data.result.message);
        if (data.result.redirect)
            aooGoto(data.result.redirect);
    }
}

/* NB : le paramètre s'appelait « alert » et masquait window.alert —
 * l'appeler levait TypeError et le reload n'arrivait jamais. */
function autoError(log=true,showAlert=true,reload=true) {
    return function (error) {
        if (log) {
            console.error('Error:', error);
        }
        if (showAlert) {
            aooAlert('Une erreur est survenue, veuillez réessayer.').then(function () {
                if (reload) {
                    location.reload();
                }
            });
            return;
        }
        if (reload) {
            location.reload();
        }
    }
}

/* Paramètre d'URL de la vue courante : dans un panneau HUD, l'URL de
 * la page (index.php) ne porte pas les paramètres du fragment — le
 * routeur (js/hud.js) les expose dans window.hudPanelQuery. Les
 * scripts partagés (marché, contrats…) doivent lire targetId ici
 * plutôt que dans window.location.search. */
function aooViewParam(name) {

    if (window.hudPanelQuery) {

        var value = new URLSearchParams(window.hudPanelQuery).get(name);
        if (value !== null) {
            return value;
        }
    }

    return new URLSearchParams(window.location.search).get(name);
}

/* Recharge la vue après une action (achat, apprentissage, échange,
 * équipement…) : dans le HUD, recharge le panneau ouvert et les
 * valeurs vivantes du bandeau sans toucher à la page — un reload
 * fermait le panneau (retours joueurs juillet 2026) ; dans
 * l'habillage hérité, reload classique. Point unique : tous les
 * scripts d'action doivent passer par ici plutôt que par
 * document.location.reload(). */
/* Reloads the open panel AND redraws the board: for a gesture that changes
 * what the board shows (a lock turning shuts a door and swaps its sprite). */
function aooPanelAndBoard(url, title) {
    aooPanelOrReload(url, title);
    if (window.hudRefreshAfterAction) {
        window.hudRefreshAfterAction();
    }
}

function aooReload() {

    if (window.hudReloadPanels) {

        window.hudReloadPanels();
        if (window.hudRefreshAfterAction) {
            window.hudRefreshAfterAction();
        }
        return;
    }

    document.location.reload();
}

// preload img
function preload(img, element){


    let $target = element;

    // filler
    $target.animate(

            {opacity:0},

            100,

            function(){

                // Créer un nouvel objet Image
                let mainImage = new Image();

                mainImage.src = img;

                mainImage.onload = function() {

                    $target.attr("src", this.src).animate({opacity:1}, 300);
                };

                // En cas d'erreur de chargement
                mainImage.onerror = function() {

                    alert('error preloading img: '+ img);

                    $target.attr("src", img);
                };
            }
    );
}

$(document).ready(function(){


    // ctrl enter to submit (not the mdj box: hud.js handles its Enter)
    $('textarea').not('#hud-mdj-input').keydown( function(e) {
        if ((e.ctrlKey || e.metaKey) && (e.keyCode == 13 || e.keyCode == 10)) {

            $('form').submit();

            $('.submit').click();
        }
    });


    // close card & dialog
    function close_all(){

        if($('#console-wrapper').is(':visible')){
            $('#console-wrapper').hide();
            document.location.reload();
            return false;
        }

        // In the HUD, #ui-card is the selection's own card
        if(!document.getElementById('hud')){
            $('#ui-card').hide();
        }
        $('#ui-dialog').hide();
        $('#console-wrapper').hide();
        $('#input-line').val('');
    }


    // special listener for escape key
    document.body.addEventListener('keydown', function(e) {


        if (e.key == "Escape") {
            close_all();
        }

    });

    //bind console keys
    bind_console_keys(document.body);

    // check mail
    const baseTitle = $(document).prop('title');

    /* Unread missives per character (current one on the rail, the others
     * on the avatar), favicon and tab title. */
    var renderMails = function (data) {
        let avatar = $('#player-avatar');
        let currentPlayerId = parseInt(avatar.attr('data-id'));

        let otherCharactersNewMails = 0;
        let currentCharacterNewMails = 0;
        for (const playerid in data) {
            if (playerid == currentPlayerId) {
                currentCharacterNewMails = data[playerid];
            } else {
                otherCharactersNewMails += data[playerid];
            }
        }
        let totalNewMails = otherCharactersNewMails + currentCharacterNewMails;

        let popupOtherCharacter = $('#other-characters-mails');
        if (!popupOtherCharacter.length)
            popupOtherCharacter = $('<div id="other-characters-mails" class="cartouche bulle blink tx-mail-other" style="pointer-events: none; display:none;"></div>').appendTo(avatar);

        let popupCurrentCharacter = $('#current-characters-mails');
        if (!popupCurrentCharacter.length)
            popupCurrentCharacter = $('<div id="current-characters-mails" class="cartouche bulle blink" style="pointer-events: none; display:none;"></div>').appendTo('#missive-btn');

        popupCurrentCharacter.text(currentCharacterNewMails);
        popupCurrentCharacter.toggle(currentCharacterNewMails > 0);

        popupOtherCharacter.text(otherCharactersNewMails);
        popupOtherCharacter.toggle(otherCharactersNewMails > 0);

        /* Mobile (HUD) : le rail vit dans le tiroir fermé — écho
         * du badge missives sur le bouton burger. */
        let burgerBadge = $('#hud-burger-mails');
        if (!burgerBadge.length && $('#hud-burger').length)
            burgerBadge = $('<span id="hud-burger-mails" class="cartouche bulle blink" style="pointer-events: none; display:none;"></span>').appendTo('#hud-burger');

        burgerBadge.text(currentCharacterNewMails);
        burgerBadge.toggle(currentCharacterNewMails > 0);

        // change favicon
        $("link[rel*='icon']").attr("href", totalNewMails > 0 ? "img/ui/favicons/favicon_alert.png" : "img/ui/favicons/favicon.png");

        // change title
        var newTitle = baseTitle;
        if (totalNewMails > 0) {
            newTitle = '(' + totalNewMails + ') ' + newTitle;
        }
        $(document).prop('title', newTitle);
    };

    var checkMailFunction = function () {

        aooFetch('check_mail.php')
            .then(renderMails)
            .catch((error) => {
                console.error('Error:', error);
            });

        /* Ré-armement à tir unique : un appel manuel (lecture de
         * missive en panneau) ne doit pas empiler une seconde chaîne
         * de polls parallèle. */
        clearTimeout(window.checkMailTimer);
        window.checkMailTimer = setTimeout(checkMailFunction, 60000);

    }

    /* Exposée : lire une missive en panneau HUD (sans rechargement)
     * doit rafraîchir les badges sans attendre le poll de 60 s. */
    window.refreshMailBadges = checkMailFunction;

    /* The page already carries the counts (data-new-mails): show them
     * and poll from the next minute on, instead of asking right away. */
    var initialMails = $('#player-avatar').attr('data-new-mails');
    if (initialMails) {
        renderMails(JSON.parse(initialMails));
        window.checkMailTimer = setTimeout(checkMailFunction, 60000);
    } else if ($('#player-avatar')[0] != null) {
        setTimeout(checkMailFunction, 1);
    }


    window.addEventListener('wheel', function(event) {
        if (document.body.scrollHeight <= window.innerHeight && event.deltaY !== 0) {
            // Si le contenu du corps ne déborde pas verticalement
            event.preventDefault();
            window.scrollBy(event.deltaY, 0);
        }
    });
});

