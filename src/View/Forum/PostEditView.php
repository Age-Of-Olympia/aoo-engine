<?php

namespace App\View\Forum;

use App\Service\ForumDraftService;
use App\Service\PlayerService;
use Classes\Forum;
use Classes\Json;
use Classes\Player;
use Classes\Str;
use Classes\Ui;
use App\View\InfosView;
use App\View\MenuView;

class PostEditView
{
    /** Rendu en fragment (panneau HUD) : pas d'enveloppe Ui/Infos/Menu. */
    public static bool $fragment = false;

    public static function renderPostEdit(): void
    {
        $playerService = new PlayerService($_SESSION['playerId']);
        $player = $playerService->GetPlayer($_SESSION['playerId']);
        $player->get_data(false);
        $postJson = json()->decode('forum', 'posts/' . $_GET['edit']);


        if (!$postJson) {

            exit('error post');
        }


        $topJson = json()->decode('forum', 'topics/' . $postJson->top_id);

        $forumJson = json()->decode('forum', 'forums/' . $topJson->forum_id);

        Forum::check_access($player, $forumJson);

        if (!\App\Service\AdminAuthorizationService::isAdmin() && ($postJson->author != $player->id || !empty($topJson->closed))) {

            exit('cannot edit this post');
        }

        if (!empty($_POST['text'])) {

            $postJson->text = $_POST['text'];

            $postJson->last_update_date = time();

            if ($topJson->forum_id != 'Missives') {
                Forum::put_keywords($postJson->name, $_POST['text'], deleteBefore: true);
            }


            $data = Json::encode($postJson);

            Json::write_json('datas/private/forum/posts/' . $postJson->name . '.json', $data);

            (new ForumDraftService())->clear((int) $player->id, ForumDraftService::editKey($postJson->name));


            echo $postJson->name;


            exit();
        }


        if (!self::$fragment) {

            $ui = new Ui('Éditer un message');
        }


        ob_start();


        if (!self::$fragment) {

            InfosView::renderInfos($player);
            MenuView::renderMenu();
        }

        echo '<h1>' . htmlspecialchars($topJson->title) . '</h1>';





        echo '<h2>Éditer</h2>';


        echo '
<div id="forum-textarea" ' . (new ForumDraftService())->dataAttributes((int) $player->id, ForumDraftService::editKey($postJson->name)) . '>
';

        include('scripts/forum/tools.php');
        echo '<div id="currentSessionId" style="display:none;">' . $_SESSION['playerId'] . '</div>';
        echo '
<textarea
    class="box-shadow tr-topic1"
    style="width: 100%;"

    rows="20"
    ';

        echo Str::minify(ob_get_clean());

        echo '>' . htmlspecialchars($postJson->text) . '</textarea>';

        ob_start();

        echo '
</div>
';


        echo '
<div class="forum-bottom-textarea">
    <a href="#bottom" id="upload">Image</a>
    <a href="#" id="delete">Effacer</a>
    <a href="#bottom" id="add-rows">Agrandir</a>
</div>
';


        echo '<div><button class="submit" data-post="' . $postJson->name . '">Envoyer</button></div>';


        include('scripts/forum/upload_module.php');


        $postIndex = (int) array_search($postJson->name, array_column($topJson->posts, 'name'));
        $pagesN = Forum::get_pages($postIndex + 1);

        TopicView::renderHistory($topJson, $forumJson, $player, $postIndex);

        echo Str::minify(ob_get_clean());

?>
        <script src="js/autosave.js?v=20261118b"></script>
        <script>
            window.topId = <?php echo $postJson->top_id ?>;
            window.pagesN = <?php echo $pagesN ?>;
        </script>
        <script src="js/forum_edit.js?v=20261102"></script>
<?php
    }
}
