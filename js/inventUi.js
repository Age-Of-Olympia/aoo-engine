$(document).ready(function(){


    var $previewImg = $(".preview-img img");

    // first img preload
    // preload($previewImg.data("src"), $previewImg);

    $(".item-case").click(function(e){


        var $item = $(this);

        window.id =  $item.data("id");
        /* Instance PRÉCISE cliquée (ligne individualisée) — null sur une
           ligne de pile, pour ne pas laisser fuiter la sélection
           précédente. */
        window.instanceId = $item.data("instance-id") || null;
        /* LA ligne cliquée est-elle portée ? C'est elle qui décide du
           sens de la bascule côté serveur (rowEquipped) : un arc abîmé
           porté ne doit pas transformer « équiper » le lot neuf en
           déséquipement. */
        window.rowEquipped = String($item.data("equiped")) === "1";
        /* Ce que « Utiliser » ferait, décidé par le serveur
           (InventoryService::useKind) : equip | consume | vide. */
        window.useKind = $item.data("use-kind") || '';
        window.name =  $item.data("name");
        window.type =  $item.data("type");
        window.emplacement =  $item.data("emplacement");
        window.n =     $item.data("n");
        let text =  $item.data("text");
        window.price = $item.data("price");
        window.buildAction = $item.data("build-action");
        /* A lockable type (chest): its owner is asked before the build
           picker (inventory.js). */
        window.lockable = String($item.data("lockable")) === "1";
        /* Cut-out of the built form (offsets JSON) and its sprite — the
           avatar, or the initials-frame data URI — for the picker's ghost. */
        window.buildFootprint = $item.data("fp") || null;
        window.buildGhostImg = $item.attr("data-fp-img") || null;
        let infos = $item.data("infos");
        let img =   $item.data("img");
        let bankable = $item.data("bankable") ;

        $('.action[data-action="store"]').prop('disabled', !bankable);

        /* « Déséquiper » seulement si LA ligne cliquée est portée — le
           test hérité par objet catalogue (.emplacement[data-id])
           affichait Déséquiper sur le lot neuf dès qu'un exemplaire
           abîmé du même objet était porté. */
        if(window.rowEquipped){

            $('.action[data-action="use"]')
            .html('Déséquiper')
            .prop('disabled', false);
        }
        else{

            if(window.type == 'constructible'){

                /* Bâtir depuis l'objet : un bouton par objet possédé. */
                $('.action[data-action="use"]')
                .html('Construire (1 A)')
                .prop('disabled', (window.aLeft <= 0));
            }
            else if(window.useKind == 'equip' && window.type == 'equipement' && !window.freeEmp
                && window.emplacement != 'munition' && window.emplacement != 'doigt'){

                $('.action[data-action="use"]')
                .html('<font color="red">Équiper (Max.)</font>')
                .prop('disabled', (window.aeLeft <= 0));
            }
            else if(window.useKind == 'equip'){

                $('.action[data-action="use"]')
                .html((window.type == 'equipement' ? 'Équiper' : 'Utiliser') + ' (1 Ae)')
                .prop('disabled', (window.aeLeft <= 0));
            }
            else if(window.useKind == 'consume'){

                $('.action[data-action="use"]')
                .html('Utiliser (1 Ac)')
                .prop('disabled', (window.acLeft <= 0));
            }
            else{

                /* Aucun usage réel (décision serveur, data-use-kind vide) :
                   plus jamais de « Utiliser » qui ne fait rien. */
                $('.action[data-action="use"]')
                .html('Sans usage')
                .prop('disabled', true);
            }
        }

        $(".preview-n").text('x'+ n);
        /* État d'une instance (durabilité / brisé) : rempli seulement
           quand la ligne en porte un, vidé sinon. */
        $(".preview-text").text(text)
            .append($('<div class="preview-state"></div>').text($item.data("state") || ''));

        preload(img, $previewImg);
    });


    $('#item-search').click(function(){


        $(this).css({'opacity':'1'}).removeClass('desaturate')


        if($(this).val() == 'chercher'){

            $(this).val('');
        }
    })
    .on('blur', function(){

        $(this).addClass('desaturate').css({'opacity':'0.5'});
    })
    .on('keyup input', function(){

        var $input = $(this);
        var $scope = $input.closest('.inventory-container');

        if(!$scope.length){

            $scope = $(document);
        }

        var typed = $input.val();

        /* Champ vide ou valeur d'amorce : tout réafficher. */
        var words = (typed === 'chercher') ? [] : normalizeSearch(typed).split(' ').filter(Boolean);

        $scope.find('.item-case').each(function(){

            var rowName = normalizeSearch(String($(this).attr('data-name') || '').replace(/<[^>]*>/g, ' '));
            var matches = words.every(function(word){

                return rowName.indexOf(word) !== -1;
            });

            $(this).prop('hidden', !matches);
        });
    });

    /* Minuscules, sans accents, espaces simplifiés. */
    function normalizeSearch(text){

        return String(text)
            .normalize('NFD')
            .replace(/[\u0300-\u036f]/g, '')
            .toLowerCase()
            .replace(/\s+/g, ' ')
            .trim();
    }
});
