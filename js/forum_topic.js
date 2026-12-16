$(document).ready(function(e){

    $('.reply').click(function(e){

        /* HUD : le formulaire de réponse s'ouvre dans le panneau
         * (le fil reste dans la pile de retour) ; habillage hérité :
         * pleine page. */
        if(window.hudOpenPanel){

            window.hudOpenPanel('load_forum.php?reply='+ $(this).data('topic'), 'Répondre');
            return;
        }

        document.location = 'forum.php?reply='+ $(this).data('topic');
    });


    $('.post-rewards img:not(.give-reward)').click(function(e){


        $('.post-rewards span:not(.give-reward-span)').html('');

        $(this).next('span').html($(this).attr('title'));
    });

    $('.give-reward').click(function(e){


        var $this = $(this);


        $.ajax({
            type: "POST",
            url: 'forum.php?rewards',
            data: {
                'post': $this.data('post')
            }, // serializes the form's elements.
            success: function(data)
            {
                htmlContent = $('<div>').html(data).find('#data').html();
                // alert(htmlContent);
                $this.next('span').html(htmlContent);
            }
        });
    });

    /* Handler délégué NAMESPACÉ : le script est ré-exécuté à chaque
     * chargement du fil en panneau HUD (load_forum.php) — sans le
     * .off, chaque ouverture empilerait un handler de plus (cookies
     * donnés en double). */
    $(document).off('click.forumCookie').on('click.forumCookie', 'img.give-cookie:not(.disable)', function() {
        var $this = $(this);
    
        if( !$this.hasClass("disable")) {
            let url= 'api/forum/cookie.php';
            let payload = {
            'post-name': String($this.data('post-name'))
            };
            aooFetch(url,payload,null)
            .then(data=>{
                if(data.error) return aooAlert(data.error);
                $this.addClass("disable");
                $this.siblings("span").attr('tooltip', data.message);
                $this.siblings("span").text(parseInt($this.siblings("span").text())+1);
            }
            )
            .catch(autoError());      
        }
    });

    $('.forum-moderate').click(function(e){

        e.preventDefault();

        var payload = {action: $(this).data('action'), name: String($(this).data('post'))};
        var confirms = {
            'delete': 'Supprimer ce message ? Les joueurs verront « Message supprimé par la modération ». Restaurable.',
            'hide': 'Masquer ce message ? Il disparaît pour les joueurs, sans trace. Restaurable.'
        };
        var asked = confirms[payload.action] ? aooConfirm(confirms[payload.action]) : Promise.resolve(true);

        asked.then(function(ok){
            if(ok) aooGestureFetch('api/forum/moderate.php', payload, aooReload);
        });
    });

    $('.forum-rename').click(function(e){

        e.preventDefault();

        var topic = String($(this).data('topic'));

        aooPrompt('Nouveau titre du sujet :', $(this).data('title')).then(function(title){
            if(title && title.trim()) aooGestureFetch('api/forum/moderate.php', {action: 'rename', name: topic, title: title.trim()}, aooReload);
        });
    });
});
