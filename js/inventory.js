$(document).ready(function(){


    var $actions = $('.preview-action');

    $actions
    .append('<button class="action" data-action="use" disabled="true">Utiliser</button><br />')
    .append('<button class="action" data-action="drop">Jeter</button><br />');

    /* Artisanat en sommeil (CRAFT_ENABLED côté PHP) : le bouton d'aperçu
     * ne s'ajoute que si une entrée craft est présente dans la page
     * (onglet hérité ou #show-craft du rail HUD) */
    if($('a[href^="inventory.php?craft"]').length){

        $actions.append('<button class="action" data-action="craft">Artisanat</button><br />');
    }

    /* Panneau HUD (boutons par ligne) : l'aperçu redevient une fiche de
     * lecture — ses boutons restent dans le DOM (les boutons de ligne
     * leur délèguent l'exécution et l'état) mais sont masqués. */
    if($('.item-case .row-action').length){

        $actions.hide();
    }


    /* Boutons par ligne (panneau HUD, Ui::print_inventory rowActions) :
     * sélectionner la ligne (inventUi.js pose window.* et l'état du
     * bouton Utiliser de l'aperçu), puis déléguer au bouton d'aperçu
     * correspondant — la logique d'état et de coût reste unique.
     * Liaison directe (pas de délégation document) : le script est
     * ré-exécuté à chaque chargement du panneau, une délégation
     * s'empilerait. */
    $('.item-case .row-action').click(function(e){

        e.stopPropagation();

        $(this).closest('.item-case').trigger('click');

        var $preview = $('.preview-action .action[data-action="'+ $(this).data('action') +'"]').first();

        /* .trigger() de jQuery ignore l'attribut disabled : ne pas
         * exécuter une action que l'aperçu interdit (Ae/A épuisés…). */
        if(!$preview.prop('disabled')){

            $preview.trigger('click');
        }

        return false;
    });


    /* Symétrique des correctifs marchands : « action » est une classe
     * partagée. Ce fragment se lie aux .action présents AU MOMENT de
     * son chargement — panneaux voisins compris. Un bouton Acheter du
     * marché (.market-action) ou un lien d'échange (data-url) déjà
     * ouvert héritait donc de ce handler et déclenchait, en plus de sa
     * transaction, une action d'inventaire sur l'objet courant. */
    $('.action').not('.market-action, [data-url]').click(function(e){


        var action = $(this).data('action');


        if(action == 'craft'){

            /* HUD : le panneau Artisanat pré-filtré sur l'objet, sans
             * quitter le plateau ; habillage hérité : pleine page. */
            if(window.hudOpenPanel){

                window.hudOpenPanel('load_inventory.php?craft&itemId='+ window.id, 'Artisanat');
                return false;
            }

            document.location = 'inventory.php?craft&itemId='+ window.id;
            return false;
        }

        /* Constructibles (nouveau système) : bâtir DEPUIS l'objet — retour
           au damier en mode choix de case (spotlight du tutoriel, voir
           js/build_picker.js) ; l'action générique `construire` reçoit
           l'objet via itemId (condition ItemPick). */
        if(action == 'use' && window.type == 'constructible'){

            var pending = {
                'action': window.buildAction,
                'itemId': window.id,
                'name': window.name,
                'footprint': window.buildFootprint || null,
                'ghostImg': window.buildGhostImg || null,
                'buildFor': 'self'
            };

            /* A chest's owner is its own step, before the cell: personal
               or the faction's — asked only of a faction member. The
               server revalidates (ChestSite). */
            var owner = (window.lockable && window.hasFaction)
                ? aooChoose('À qui sera ce coffre ?', [
                    { value: 'self', label: 'À moi' },
                    { value: 'faction', label: 'À ma faction' }
                ], 'self')
                : Promise.resolve('self');

            owner.then(function(buildFor){
                if(buildFor === null){
                    return;
                }
                pending.buildFor = buildFor;
                aooStore.set('pendingBuild', JSON.stringify(pending));

                /* Picking a cell needs the board: the HUD must not reopen the
                   inventory over it, now or after the placement reload. */
                if(typeof window.hudForgetPanel === 'function'){
                    window.hudForgetPanel('load_inventory.php');
                }

                document.location = 'index.php';
            });
            return false;
        }

        var isMarket = (action == "newAsk" || action == "newBid");
        /* Vente d'un exemplaire individualisé : la ligne cliquée EST
         * l'objet, il n'y a pas de quantité à demander — le serveur le
         * met en vente par son id d'instance et impose 1 de son côté.
         * Une demande d'achat porte un objet de catalogue, jamais un
         * individu : elle garde son prompt. */
        var sellsInstance = (action == 'newBid' && !!window.instanceId);
        /* Dépôt en banque d'un objet individualisé (usé, nommé, de
         * qualité) : la ligne cliquée EST l'exemplaire, il n'y a pas de
         * quantité à demander — le serveur le déplace par son id
         * d'instance. */
        var storesInstance = (action == 'store' && !!window.instanceId);
        var needsN = (action == 'drop' || action == "store" || isMarket)
            && !storesInstance && !sellsInstance;

        if(isMarket && window.name == 'or'){
            aooAlert('Impossible de vendre cet objet.');
            return false;
        }

        /* Quantité demandée en modale ; null = annulé (silencieux) */
        var askN = needsN
            ? aooPrompt('Combien?', window.n).then(function(value){
                if(value === null){
                    return null;
                }
                var n = parseInt(value);
                if(isNaN(n) || n < 1 || n > window.n){
                    aooAlert('Nombre invalide!');
                    return null;
                }
                return n;
            })
            : Promise.resolve((storesInstance || sellsInstance) ? 1 : 0);

        /* Libellé du bouton d'aperçu (« Équiper (1 Ae) »,
         * « Déséquiper »…) : sert au message de confirmation. */
        var label = $(this).text().trim();

        askN.then(function(n){

            if(n === null){
                return;
            }

            if(isMarket){

                aooPrompt('Pour quel prix? (à l\'unité)', window.price).then(function(price){

                    if(price === null){
                        return;
                    }
                    if(price == '' || price < 1){
                        aooAlert('Prix invalide!');
                        return;
                    }
                    /* Panneau HUD : les paramètres sont ceux du
                     * fragment, pas de la page (main.js). */
                    targetId = aooViewParam('targetId');
                    let url= 'api/exchanges/asks-bids.php?targetId='+targetId;
                    let payload = {
                        'action': 'create',
                        'type': action == 'newAsk' ? 'asks' : 'bids',
                        'item_id': window.id,
                        /* JAMAIS dans itemId : deux paramètres distincts,
                         * le serveur refuse l'ambigu (design des instances). */
                        'instance_id': sellsInstance ? window.instanceId : '',
                        'quantity': n,
                        'price': price
                    };
                    aooFetch(url,payload,null)
                    .then(autoModal)
                    .catch(autoError());
                });
                return;
            }

            /* Équiper / déséquiper / consommer : confirmation — le
             * clic direct sans validation causait des erreurs
             * (retours joueurs juillet 2026). Message composé du
             * libellé d'aperçu : « Équiper gladius en main1 (1 Ae) ? » */
            var askConfirm = Promise.resolve(true);

            if(action == 'use'){

                var verb = label.split(' ')[0];
                var cost = label.substring(verb.length).trim();

                var msg = verb + ' ' + window.name;
                if(verb == 'Équiper' && window.emplacement){
                    var emplacementLabel = window.emplacement == 'deuxmains'
                        ? 'main1 et main2'
                        : window.emplacement;
                    msg += ' en ' + emplacementLabel;
                }
                if(cost){
                    msg += ' ' + cost;
                }

                askConfirm = aooConfirm(msg + ' ?');
            }

            askConfirm.then(function(ok){

                if(!ok){
                    return;
                }

                if(action == 'store'){

                    aooGestureFetch('api/bank/flows.php', {
                        targetId: aooViewParam('targetId'),
                        action: storesInstance ? 'exemplar-deposit' : 'stack-deposit',
                        itemId: window.id,
                        instanceId: window.instanceId,
                        n: n
                    }, aooReload);
                    return;
                }

                /* Consommer et équiper passent par le MOTEUR D'ACTIONS :
                 * les actions génériques `consommer`/`equiper` reçoivent
                 * l'objet via itemId (+ instance précise pour l'équipement)
                 * — coûts, retrait et effets en conditions et outcomes,
                 * journalisés comme toute action. */
                if(action == 'use' && (window.useKind == 'consume' || window.useKind == 'equip')){

                    var genericAction = window.useKind == 'consume' ? 'consommer' : 'equiper';

                    var request = { action: genericAction, itemId: window.id, instanceId: window.instanceId || '', rowEquipped: window.rowEquipped ? '1' : '0' };

                    $.post('action.php', request, function(data){

                        if(window.hudShowActionResult){

                            /* « Refaire » consumes another one; equipping
                             * twice means nothing */
                            window.hudLastAction = genericAction == 'consommer' ? { url: 'action.php', data: request } : null;
                            window.hudShowActionResult(data, true);
                            /* le panneau d'inventaire se recharge sous la
                             * modale : le compte d'exemplaires est à jour */
                            if(window.hudReloadPanels){
                                window.hudReloadPanels();
                            }
                            return;
                        }

                        var text = $('<div></div>').html(data).text().trim();
                        aooAlert(text || 'Consommé.').then(aooReload);
                    });
                    return;
                }

                $.ajax({
                    type: "POST",
                    url: 'inventory.php',
                    data: {'action': action,'itemId': window.id,'instanceId': window.instanceId,'rowEquipped': window.rowEquipped ? '1' : '0','item': window.name,'n': n, 'price': window.price}, // serializes the form's elements.
                    success: function(data)
                    {
                        var contentData = $('<div></div>').html(data).find('#data');

                        if(!contentData.html()){

                            /* Jeter change aussi le damier (la bourse au
                             * sol) : aooReload le redessine en place. */
                            aooReload();
                            return;
                        }

                        /* HUD : le panneau se recharge sous l'alerte ;
                         * habillage hérité : message PUIS rechargement
                         * (l'alerte modale n'est pas bloquante). */
                        if(window.hudReloadPanels){

                            aooAlert(contentData.text());
                            aooReload();
                            return;
                        }

                        aooAlert(contentData.text()).then(aooReload);
                    }
                });
            });
        });

        return false;
    });
});
