<?php

namespace App\View\Forum;

use Classes\Forum;
use Classes\Db;
use Classes\Ui;
use Classes\bbcode;
use Classes\Str;
use App\Service\AdminMenuAccessService;
use App\Service\FactionService;
use App\Service\PlayerService;
use App\Service\RaceService;
use App\Service\ReputationService;
use App\Service\ReputationSettingsService;
use App\View\InfosView;
use App\View\MatriculeView;
use App\View\MenuView;
use App\View\Forum\CookieView;


class TopicView
{
    /**
     * Mode fragment (panneaux glissants du HUD, via load_forum.php) :
     * ni enveloppe Ui, ni Infos/Menu — même dégraissage que hideMenu,
     * plus un titre compact (le fil doit rester identifiable dans le
     * panneau « Missives »).
     */
    public static bool $fragment = false;

    public static function renderTopic(): void
    {
        $playerService = new PlayerService($_SESSION['playerId']);
        $topJson = json()->decode('forum', 'topics/' . $_GET['topic']);


        if (!$topJson) {

            exit('error top');
        }


        if (!self::$fragment) {

            $ui = new Ui(htmlentities($topJson->title), true);
        }


        ob_start();


        $player = $playerService->GetPlayer($_SESSION['playerId']);
        $player->get_data(false);

        $canModerate = (new AdminMenuAccessService())->viewerAllows('forum.moderate');
        $renameLink = $canModerate ? ' <a href="#" class="forum-rename" data-topic="' . $topJson->name . '" data-title="' . htmlentities($topJson->title) . '" style="font-size: 50%;">Renommer</a>' : '';

        if (!self::$fragment) {

            echo '<div id="elebata"><a href="#"><img src="img/ui/forum/up.webp" /></a><br /><a href="#last"><img src="img/ui/forum/down.webp" /></a></div>';
        }


        if (!isset($_GET['hideMenu']) && !self::$fragment) {

            InfosView::renderInfos($player);
            MenuView::renderMenu();
        }


        $postTotal = count($topJson->posts);
        $paging = self::paging($topJson, $_GET['page'] ?? null);
        if ($paging === null) {

            exit('error page');
        }
        [$page, $pagesN, $postMin] = $paging;

        $forumJson = json()->decode('forum', 'forums/' . $topJson->forum_id);

        Forum::check_access($player, $forumJson);

        if (!isset($_GET['hideMenu']) && !self::$fragment) {

            echo '<h1>' . htmlentities($topJson->title) . $renameLink . '</h1>';
        }

        /* Fragment : titre compact, le fil doit rester identifiable. Le
         * panneau prend son titre ici : une missive ou un sujet du forum,
         * ce que l'adresse ?topic= ne dit pas. */
        if (self::$fragment) {

            echo '<div hidden data-panel-title="' . ($topJson->forum_id == 'Missives' ? 'Missives' : 'Forum') . '"></div>';
            echo '<h2 class="hud-panel-topic-title">' . htmlentities($topJson->title) . $renameLink . '</h2>';
        }

        if ($topJson->forum_id == 'Missives') {

           MissiveView::renderMissive($topJson, $player, $playerService);
        }
        $lastRenderedPost = 0;

        


        if (!isset($_GET['hideMenu'])) {

            echo '
    <div>
        <a href="forum.php">Forum (' . $forumJson->category_id . ')</a> >
        <a href="forum.php?forum=' . $topJson->forum_id . '">' . $topJson->forum_id . '</a> >
        <a href="forum.php?topic=' . htmlentities($topJson->name) . '">' . htmlentities($topJson->title) . '</a>
    </div>';
        }


        echo '
<table border="0" align="center" class="marbre box-shadow" cellspacing="0" style="width: 100%">
    ';


        $lastRenderedPost = self::renderPostRows(
            array_slice($topJson->posts, $postMin, Forum::$PostsPerPage, true),
            $topJson, $forumJson, $player, $playerService, $canModerate
        );


        echo '
</table>
';


        echo '<div id="last"></div>';

        $topicClosed = isset($topJson->closed) && $topJson->closed;
        if (!$topicClosed || \App\Service\AdminAuthorizationService::isAdmin()) {


            if (!isset($_GET['hideMenu'])) {

                $replyTitle = 'Répondre';
                if ($topicClosed) {
                    $replyTitle .= ' (admin only)';
                }
                echo '<div>
        <button class="reply" data-topic="' . htmlentities($_GET['topic']) . '">' . $replyTitle . '
        </button>
        </div>';
            }
        } else {

            echo '<input type="hidden" class="reply" data-topic="' . htmlentities($_GET['topic']) . '" />';
        }

        if ($topicClosed) {
            echo '<div>Sujet fermé.</div>';
        }


        $hideMenu = (!isset($_GET['hideMenu'])) ? '' : '&hideMenu=1';


        echo $postTotal . ' posts: <a href="forum.php?topic=' . htmlentities($_GET['topic']) . $hideMenu . '&page=' . $pagesN . '#last">dernier</a><br />';


        for ($i = 1; $i <= $pagesN; $i++) {
            $preText = "";
            $postText = "";
            if ($i == $page) {
                $preText = '<u><b>';
                $postText = '</b></u>';
            }

            echo '<a href="forum.php?topic=' . htmlentities($_GET['topic']) . $hideMenu . '&page=' . $i . '">' . $preText . 'page ' . $i . $postText . '</a> ';
        }

        Forum::put_view($topJson,$lastRenderedPost);

        echo Str::minify(ob_get_clean());

?>
        <script>
            window.topicName = <?php echo $topJson->name ?>;
            window.pageN = <?php echo $page ?>;
        </script>
        <script src="js/forum_topic.js?v=20261216"></script>
<?php
    }

    /**
     * The page asked of a topic (the first when none), how many pages it
     * has, and the index of the page's first post; null for a page it
     * does not have.
     *
     * @return ?array{0: int, 1: int, 2: int}
     */
    public static function paging(object $topJson, mixed $asked): ?array
    {
        $pages = Forum::get_pages(count($topJson->posts));
        if (empty($asked)) {
            return [1, $pages, 0];
        }
        if (!is_numeric($asked) || $asked < 1 || $asked > $pages) {
            return null;
        }

        return [(int) $asked, $pages, ((int) $asked - 1) * Forum::$PostsPerPage];
    }

    /** Posts shown under a reply or edit form. */
    private const HISTORY_SIZE = 5;

    /**
     * The posts before index $before, newest first and read-only: what the
     * player answers to, right under the form.
     */
    public static function renderHistory(object $topJson, object $forumJson, \Classes\Player $player, int $before): void
    {
        if ($before <= 0) {
            return;
        }

        echo '<section class="forum-history"><h3>Messages précédents</h3>';
        self::renderHistoryChunk($topJson, $forumJson, $player, $before);
        echo '</section>'
            . '<script src="js/forum_history.js?v=20261016"></script>';
    }

    /**
     * load_forum.php?history=<topic>&before=<index>: the next older chunk,
     * swapped in for the button that asked for it.
     */
    public static function renderOlderPosts(): void
    {
        $topicName = (string) ($_GET['history'] ?? '');
        $topJson = ctype_digit($topicName) ? json()->decode('forum', 'topics/' . $topicName) : null;
        if (!$topJson) {
            exit('error top');
        }

        $forumJson = json()->decode('forum', 'forums/' . $topJson->forum_id);
        $player = \App\Factory\PlayerFactory::active();
        $player->get_data();
        Forum::check_topic_access($player, $forumJson, $topJson);

        $before = min((int) ($_GET['before'] ?? 0), count($topJson->posts));
        self::renderHistoryChunk($topJson, $forumJson, $player, $before);
    }

    private static function renderHistoryChunk(object $topJson, object $forumJson, \Classes\Player $player, int $before): void
    {
        $from = max(0, $before - self::HISTORY_SIZE);
        $posts = array_reverse(array_slice($topJson->posts, $from, $before - $from, true), true);

        echo '<table border="0" align="center" class="marbre box-shadow" cellspacing="0" style="width: 100%">';
        self::renderPostRows(
            $posts,
            $topJson,
            $forumJson,
            $player,
            new PlayerService($player->id),
            (new AdminMenuAccessService())->viewerAllows('forum.moderate'),
            true
        );
        echo '</table>';

        if ($from > 0) {
            echo '<button type="button" class="forum-history-more"'
                . ' data-url="load_forum.php?history=' . $topJson->name . '&amp;before=' . $from . '">'
                . 'Messages plus anciens (' . $from . ')</button>';
        }
    }

    /**
     * The posts as data, keyed by their index in the topic, and the name of
     * the last one looked at (what the reader has now seen). A post hidden
     * by the moderation is left out for whoever may not moderate. Read-only
     * (under a reply) drops the gift, edit, moderation and cookies.
     *
     * @param array<int, object> $posts post refs keyed by their index in the topic
     * @return array{0: array<int, array<string, mixed>>, 1: int|string}
     */
    public static function posts(
        array $posts,
        object $topJson,
        object $forumJson,
        \Classes\Player $player,
        PlayerService $playerService,
        bool $canModerate,
        bool $readOnly = false
    ): array {
        $services = [new RaceService(), new FactionService(), new ReputationService()];
        $cookies = !$readOnly && ($topJson->forum_id != 'Missives' || (new ReputationSettingsService())->missiveCookies());
        $rows = [];
        $last = 0;
        foreach ($posts as $postN => $post) {
            $postJson = json()->decode('forum', 'posts/' . $post->name);
            $last = $postJson->name;
            if (!$canModerate && !empty($postJson->deleted->hidden)) {
                continue;
            }
            $rows[$postN] = self::post($postN, $postJson, $topJson, $forumJson, $player, $playerService, $canModerate, $readOnly, $services)
                + ['cookies' => $cookies ? CookieView::data($postJson, $player) : null];
        }

        return [$rows, $last];
    }

    /**
     * @param array{0: RaceService, 1: FactionService, 2: ReputationService} $services
     * @return array<string, mixed>
     */
    private static function post(int $postN, object $postJson, object $topJson, object $forumJson, \Classes\Player $player, PlayerService $playerService, bool $canModerate, bool $readOnly, array $services): array
    {
        [$races, $factions, $reputation] = $services;
        $author = $playerService->GetPlayer($postJson->author);
        $author->get_data(false);
        // A faction's own forum shows the author's secret faction, when it is one of its factions
        $secret = isset($forumJson->factions) && in_array($author->data->secretFaction, $forumJson->factions);
        $factionId = $secret ? $author->data->secretFaction : $author->data->faction;
        $factionJson = $factions->getFactionData($factionId);
        $at = timestampNormalization($postJson->name);
        $date = date('d/m/Y', $at);
        $date = match ($date) {
            date('d/m/Y', time()) => 'Aujourd\'hui',
            date('d/m/Y', time() - 86400) => 'Hier',
            default => $date,
        };
        $text = $postJson->text;
        if ($forumJson->category_id == 'RP' && !isset($topJson->approved) && !\App\Service\AdminAuthorizationService::isAdmin()) {
            $text = '[i]Texte dans une langue qui vous est inconnue.[/i]

                        hrp: ce texte est en attente de l\'approbation d\'un modérateur.';
        }
        if (!empty($postJson->deleted)) {
            $text = $canModerate
                ? "[i]" . (empty($postJson->deleted->hidden) ? 'Supprimé' : 'Masqué') . " par la modération le " . date('d/m/Y H:i', $postJson->deleted->time) . " :[/i]\n\n" . $text
                : '[i]Message supprimé par la modération.[/i]';
        }
        $rewards = [];
        foreach ($postJson->rewards ?? [] as $reward) {
            $giver = $playerService->GetPlayer($reward->player_id);
            $giver->get_data(false);
            $rewards[] = ['image' => (string) $reward->img, 'title' => $giver->data->name . ' (' . $reward->pr . 'Pr)'];
        }
        $own = $postJson->author == $_SESSION['playerId'];

        return [
            'name' => (string) $postJson->name,
            'number' => $postN + 1,
            'page' => intdiv($postN, Forum::$PostsPerPage) + 1,
            'author' => [
                'id' => (int) $author->id,
                'name' => (string) $author->data->name,
                'mini' => (string) $author->data->mini,
                'matricule' => MatriculeView::label($author),
                'race' => (string) $races->getRaceData($author->data->race)->name,
                'npc' => $author->id < 0,
                'reputation' => $reputation->title(ReputationService::fromStored((int) $author->data->pr)),
                'rank' => (int) $author->data->rank,
                'faction' => [
                    'id' => (string) $factionId,
                    'name' => (string) $factionJson->name,
                    'icon' => (string) $factionJson->raFont,
                    'role' => (string) $factionJson->role[$secret ? $author->data->secretFactionRole : $author->data->factionRole]->name,
                ],
            ],
            'date' => $date,
            'time' => date('H:i', $at),
            'deleted' => !empty($postJson->deleted),
            'html' => '<div style="padding: 10px;">' . (new bbcode())->render(htmlentities($text)) . '</div>',
            'rewards' => $rewards,
            // What the reader may do: give a reward to another's post, edit their own (or anyone's, as super admin), moderate
            'gift' => !$readOnly && !$own,
            'edit' => !$readOnly && ($own ? !isset($_GET['hideMenu']) : \App\Service\AdminAuthorizationService::isSuperAdmin()),
            'moderation' => $canModerate && !$readOnly
                ? (empty($postJson->deleted) ? ['delete' => 'Supprimer', 'hide' => 'Masquer'] : ['restore' => 'Restaurer'])
                : [],
        ];
    }

    /**
     * Echoes posts as rows of the topic table and returns the name of the
     * last one rendered. Read-only drops the gift, edit, moderation and
     * cookie controls, whose scripts only the topic page loads.
     *
     * @param array<int, object> $posts post refs keyed by their index in the topic
     */
    public static function renderPostRows(
        array $posts,
        object $topJson,
        object $forumJson,
        \Classes\Player $player,
        PlayerService $playerService,
        bool $canModerate,
        bool $readOnly = false
    ): int|string {
        [$rows, $lastRenderedPost] = self::posts($posts, $topJson, $forumJson, $player, $playerService, $canModerate, $readOnly);

        foreach ($rows as $postN => $row) {

            $author = $row['author'];
            $faction = $author['faction'];
            // Deleted or hidden: greyed out, spotted without reading the text
            $greyed = $row['deleted'] ? ' style="opacity: .45; filter: grayscale(1);"' : '';

            echo '
        <tr class="tr-topic2 box-shadow"' . $greyed . '>
            ';

            echo '
            <td
                width="50"
                >
                ';

            echo '<a href="infos.php?targetId=' . $author['id'] . '"><img class="box-shadow" src="' . $author['mini'] . '" width="50" /></a>';

            echo '
            </td>
            ';

            echo '
            <td
                align="left"
                valign="top"

                style="position: relative"
                >
                ';

            echo '<div><a href="infos.php?targetId=' . $author['id'] . '">' . $author['name'] . '</a>, mat.' . $author['matricule'] . '</div>';

            echo '<div class="post-author-meta" style="font-size: 88%;"><i>' . $author['race'] . ($author['npc'] ? ' - PNJ' : '') . ' - <a href="infos.php?targetId=' . $author['id'] . '&reputation">' . $author['reputation'] . '</a> Rang ' . $author['rank'] . '</i></div>';

            echo '<div class="post-author-meta" style="font-size: 88%;"><a href="faction.php?faction=' . $faction['id'] . '">' . $faction['name'] . '</a> <span style="font-size: 1.3em" class="ra ' . $faction['icon'] . '"></span> (<i>' . $faction['role'] . '</i>)</div>';

            echo '
                <div
                    id="' . $row['name'] . '"
                    class="post-date"

                    style="position: absolute; right: 0; top: 0; text-align: right"
                    >
                        <a href="forum.php?topic=' . htmlentities((string) $topJson->name) . '&page=' . $row['page'] . '#' . $row['name'] . '">#' . $row['number'] . '</a>
                        <br />
                        <span class="tx-grey" style="font-size: 75%;"><span>' . $row['date'] . '</span><br /><span>' . $row['time'] . '</span></span>
                    </div>';

            echo '
            </td>
            ';

            echo '
        </tr>
        ';

            echo '
        <tr class="tr-topic1"' . $greyed . '>
            ';

            echo '
            <td
                data-post="' . $row['name'] . '"

                colspan="2"

                align="left"
                valign="top"
                >
                ';

            echo $row['html'];
            echo '
                <div class="post-rewards-container">';

                echo '
                    <div class="post-rewards">

                        ';

            foreach ($row['rewards'] as $reward) {
                echo '<img src="' . $reward['image'] . '" title="' . $reward['title'] . '" /><span>&nbsp;</span>';
            }

            if ($row['gift']) {

                echo '
                        <img
                            data-post="' . $row['name'] . '"
                            class="give-reward"
                            src="img/ui/forum/gift.webp"
                        />
                        <span
                            class="give-reward-span"
                        >';
                if ($row['edit']) {
                    echo '<a href="forum.php?edit=' . $row['name'] . '">Edit</a>';
                }
                echo '</span>';
            } elseif ($row['edit']) {

                echo '
                    <span class="give-reward-span">

                        <a href="forum.php?edit=' . $row['name'] . '">Edit</a>
                    </span>';
            }

            foreach ($row['moderation'] as $action => $label) {
                echo ' <span class="give-reward-span"><a href="#" class="forum-moderate" data-action="' . $action . '" data-post="' . $row['name'] . '">' . $label . '</a></span>';
            }

            echo '
                </div>';
                 if ($row['cookies'] !== null) {
                     CookieView::render($row['name'], $row['cookies']);
                }

        echo '  </div>
                ';

            echo '
            </td>
            ';

            echo '
        </tr>
        ';

        }

        return $lastRenderedPost;
    }

}
