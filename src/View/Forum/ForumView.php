<?php

namespace App\View\Forum;

use App\ReadModel\ForumTopics;
use App\Service\PlayerService;
use Classes\Forum;
use Classes\Str;
use Classes\Ui;
use App\View\InfosView;
use App\View\MenuView;

class ForumView
{
    /**
     * Mode fragment (panneaux glissants du HUD, via load_forum.php) :
     * ni enveloppe Ui, ni Infos/Menu — le contenu seul, le panneau
     * fournit titre et cadre.
     */
    public static bool $fragment = false;

    public static function renderForum(): void
    {
        $playerService = new PlayerService($_SESSION['playerId']);
        $player = $playerService->GetPlayer($_SESSION['playerId']);
        $player->get_data(false);
        $forumJson = json()->decode('forum', 'forums/' . $_GET['forum']);


        if (!$forumJson) {

            exit('error forum');
        }


        if (!self::$fragment) {

            $ui = new Ui($forumJson->name);
        }


        ob_start();




        if (!self::$fragment) {

            InfosView::renderInfos($player);
            MenuView::renderMenu();

            echo '<h1>' . $forumJson->name . '</h1>';
        }


        Forum::check_access($player, $forumJson);


        echo '
<div style="position: relative; text-align: left;">

    <a href="forum.php">Forum (' . $forumJson->category_id . ')</a> >
    <a href="forum.php?forum=' . $forumJson->name . '">' . $forumJson->name . '</a>

    <a href="forum.php?newTopic=' . urlencode($_GET['forum']) . '" style="position: absolute; right: 0px; top: -10px;"><button class="newTopic" ><span class="ra ra-quill-ink"></span> Nouveau sujet</button></a>
</div>';


        echo '
<table border="1" align="center" class="marbre">
    ';

        echo '
    <tr>
        <th>Sujet</th>
        <th width="1%">Réponses</th>
        <th width="100px">Dernière</th>
    </tr>
    ';

        if ($forumJson->name == 'Missives' && $player->id > 0 && ($player->id != $_SESSION['originalPlayerId'])) {
            exit('Accès refusé');
        }

        foreach (ForumTopics::rows($player, $forumJson, $playerService, $_GET['search'] ?? null) as $row) {

            $topicID = htmlentities($row['id']);
            $pageLink = $row['unread'] ? $row['nextLink'] : $row['lastLink'];
            $topName = htmlentities($row['title']);
            $extra = '';

            if ($row['unread']) {
                $topName = '<span class="ra ra-quill-ink"></span><b>' . htmlentities($row['title']) . '</b>';
            }
            if ($row['waiting']) {
                $extra .= ' <i><font color="red">(en attente de traduction)</font></i>';
            }
            if ($row['pinned']) {
                $topName = '<i class="ra ra-gavel"></i>' . $topName;
            }

            echo <<<HTML
            <tr class="tr-forum">
                <td align="left">
                    <a href="forum.php?topic={$topicID}{$pageLink}">
                        <div>{$topName}</div>
                        {$extra}
                        <i>Par {$row['author']}</i>
                    </a>
                </td>
            HTML;
            // The cells follow each other without a space between them, as they always did
            echo <<<HTML
                <td align="center">
                    <a href="forum.php?topic={$topicID}{$pageLink}">
                        {$row['posts']}
                    </a>
                </td>
                HTML;
            echo <<<HTML
                    <td align="right" style="font-size: 88%;">
                        <a href="forum.php?topic={$topicID}{$row['lastLink']}">
                            <span>Par  {$row['lastAuthor']}</span>
                            <div>
                                {$row['lastDate']}<br />
                                à {$row['lastTime']}
                            </div>
                        </a>
                    </td> 
                </tr>
            HTML;
        }

        echo '
</table>
';


        echo '<div><a href="forum.php?newTopic=' . urlencode($_GET['forum']) . '"><button class="newTopic" ><span class="ra ra-quill-ink"></span> Nouveau sujet</button></a></div>';

        echo Str::minify(ob_get_clean());
    }

   

}