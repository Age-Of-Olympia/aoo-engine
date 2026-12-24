<?php

namespace App\View\Forum;

use App\ReadModel\ForumHome;
use App\Factory\PlayerFactory;
use Classes\Forum;
use Classes\Str;
use Classes\Ui;
use App\View\InfosView;
use App\View\MenuView;

class ForumHomeView
{
    /** Rendu en fragment (panneau HUD) : pas d'enveloppe Ui/Infos/Menu. */
    public static bool $fragment = false;

    public static function renderHomeView(): void
    {
        $player = PlayerFactory::active();
        $player->get_data(false);

        if (!self::$fragment) {

            $ui = new Ui('Forum');
            InfosView::renderInfos($player);
            MenuView::renderMenu();
        }


        ob_start();


        echo '<h1>Forums</h1>';

        /* Pastilles orange : sujets non lus par forum, sommés sur la
         * catégorie — même couleur que la pastille du bouton Forum. */
        $unreadBadge = function (int $n): string {
            return $n > 0
                ? ' <span class="cartouche bulle-mini forum-unread-mini tx-bg-unread">' . $n . '</span>'
                : '';
        };

        echo '
<table border="0" align="center" width="500">
    ';

        foreach (ForumHome::of($player) as $category) {

            echo '
        <tr>
            <th width="50" height="50"></th>
            <th>' . $category['name'] . $unreadBadge($category['unread']) . '</th>
            <th width="1%">Sujets</th>
        </tr>
        ';

            foreach ($category['forums'] as $forum) {

                echo '
            <tr class="tr-cat">
                ';

                echo '
                <td class="forum" data-forum="' . $forum['name'] . '"><img src="' . $forum['image'] . '" width="50" height="50" /></td>
                ';

                echo '
                <td class="forum" data-forum="' . $forum['name'] . '">
                    ';

                echo '' . $forum['name'] . $unreadBadge($forum['unread']) . '';

                echo '
                </td>
                ';

                echo '
                <td class="forum" data-forum="' . $forum['name'] . '" align="center">
                    ';

                echo $forum['topics'];

                echo '
                </td>
                ';

                echo '
            </tr>
            ';
            }
        }


        echo '
</table>
';


        echo '<div><a href="forum.php?lastPosts"><button>Derniers messages</button></a> <a href="forum.php?search"><button>Recherche</button></a> <button id="forum-mark-all-read">Tout marquer comme lu</button></div>';


?>
        <script>
            $(document).ready(function(e) {

                $('.forum').click(function(e) {

                    var forum = $(this).data('forum');

                    /* HUD : le forum s'ouvre dans le panneau (le nom du
                     * forum en titre) ; habillage hérité : pleine page. */
                    if(window.hudOpenPanel){

                        window.hudOpenPanel('load_forum.php?forum=' + encodeURIComponent(forum), forum);
                        return;
                    }

                    document.location = 'forum.php?forum=' + forum;
                });

                /* Tout marquer comme lu : en panneau HUD on recharge
                 * l'accueil (les pastilles par forum sont recomptées au
                 * rendu) au lieu de suivre le redirect de l'API, qui
                 * renverrait sur la pleine page héritée. */
                $('#forum-mark-all-read').click(function(e) {

                    aooFetch('api/forum/markAllAsRead.php', null, 'POST')
                        .then(function(data) {

                            if(window.hudOpenPanel){

                                if(window.hudRefreshForumBadge){
                                    window.hudRefreshForumBadge();
                                }
                                if(window.refreshMailBadges){
                                    window.refreshMailBadges();
                                }
                                window.hudOpenPanel('load_forum.php', 'Forum');
                                return;
                            }

                            autoModal(data);
                        })
                        .catch(autoError());
                });
            });
        </script>
<?php

        echo Str::minify(ob_get_clean());
    }

}
