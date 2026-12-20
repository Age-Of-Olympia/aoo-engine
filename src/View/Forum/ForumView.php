<?php

namespace App\View\Forum;

use App\Service\PlayerService;
use Classes\Db;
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

        foreach (self::rows($player, $forumJson, $playerService, $_GET['search'] ?? null) as $row) {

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
    /**
     * A forum's topics as rows, the pinned ones first, then by their last
     * post, newest first: title, author, how many posts, whether one has
     * read them all, the link to the first post not read (or the last),
     * and who wrote last and when. The missives are the reader's own.
     * `search`: only the topics whose title or a post holds it.
     *
     * @return list<array{id: string, title: string, unread: bool, pinned: bool, waiting: bool, author: string, posts: int,
     *     nextLink: string, lastLink: string, lastAuthor: string, lastDate: string, lastTime: string}>
     */
    public static function rows(object $player, object $forumJson, PlayerService $players, ?string $search = null): array
    {
        $topics = $forumJson->topics;
        $views = [];
        if ($forumJson->name == 'Missives') {
            [$topics, $views] = self::missives((int) $player->id);
        }
        $pinned = [];
        $others = [];
        foreach ($topics as $top) {
            $topJson = json()->decode('forum', 'topics/' . $top->name);
            if (!$topJson || ($search !== null && !self::matches($topJson, $search))) {
                continue;
            }
            $row = self::row($player, $forumJson, $topJson, (string) $top->name, $views[$top->name] ?? Forum::get_views($topJson), $players);
            $at = timestampNormalization($topJson->last->time);
            empty($topJson->pined) ? $others[] = [$at, $row] : $pinned[] = [$at, $row];
        }
        // Newest first; topics last written in the same second all stay
        $sorted = static function (array $rows): array {
            usort($rows, static fn (array $a, array $b): int => $b[0] <=> $a[0]);

            return array_column($rows, 1);
        };

        return [...$sorted($pinned), ...$sorted($others)];
    }

    /**
     * The reader's missives and when they read each, as the forum's topic
     * list and views read them.
     *
     * @return array{0: list<object>, 1: array<string, object>}
     */
    private static function missives(int $playerId): array
    {
        $topics = [];
        $views = [];
        $res = (new Db())->exe('SELECT name, viewed, last_post FROM players_forum_missives WHERE player_id = ?', $playerId);
        while ($row = $res->fetch_object()) {
            $topics[] = (object) ['name' => $row->name];
            // Read before last_post was kept: the whole missive counts as read
            $views[$row->name] = (object) [$playerId => ($row->viewed && $row->last_post == 0) ? -1 : $row->last_post];
        }

        return [$topics, $views];
    }

    private static function matches(object $topJson, string $search): bool
    {
        return strpos(strtolower($topJson->title), strtolower($search)) !== false || self::SearchInPosts($topJson->posts, $search);
    }

    /**
     * @return array{id: string, title: string, unread: bool, pinned: bool, waiting: bool, author: string, posts: int,
     *     nextLink: string, lastLink: string, lastAuthor: string, lastDate: string, lastTime: string}
     */
    private static function row(object $player, object $forumJson, object $topJson, string $id, mixed $views, PlayerService $players): array
    {
        $postTotal = count($topJson->posts);
        $lastPost = $topJson->last->time;
        $lastRead = self::GetLastReadedPost((int) $player->id, (int) $lastPost, $views);
        $unread = $lastRead < $lastPost;
        $nextLink = '';
        if ($unread && $lastRead > 0) {
            $next = self::GetNextPostData($lastRead, $topJson);
            $nextLink = "&page={$next['page']}#{$next['post']}";
        }
        $author = $players->GetPlayer($topJson->author);
        $author->get_data(false);
        $lastAuthor = $players->GetPlayer($topJson->last->author);
        $lastAuthor->get_data(false);
        $at = timestampNormalization($topJson->last->time);
        $date = date('d/m/Y', $at);
        $date = match ($date) {
            date('d/m/Y', time()) => 'Aujourd\'hui',
            date('d/m/Y', time() - 86400) => 'Hier',
            default => $date,
        };

        return [
            'id' => $id,
            'title' => (string) $topJson->title,
            'unread' => $unread,
            'pinned' => !empty($topJson->pined),
            'waiting' => $forumJson->category_id == 'RP' && !isset($topJson->approved),
            'author' => (string) $author->data->name,
            'posts' => $postTotal,
            'nextLink' => $nextLink,
            'lastLink' => '&page=' . Forum::get_pages($postTotal) . '#' . $lastPost,
            'lastAuthor' => (string) $lastAuthor->data->name,
            'lastDate' => $date,
            'lastTime' => date('H:i', $at),
        ];
    }

    public static function SearchInPosts($posts, $search)
    {
        $search = strtolower($search);
        foreach ($posts as $post) {
            $postJson = json()->decode('forum', 'posts/' . $post->name);
            if (empty($postJson->deleted) && strpos(strtolower($postJson->text), $search) !== false) {
                return true;
            }
        }
        return false;
    }

   
    public static function GetLastReadedPost(int $playerId,int $lastPost, $TopicView): int
    {
        if(is_array($TopicView) && array_is_list($TopicView))
        {
            return in_array($playerId, $TopicView) ? $lastPost : -1;
        }
        else
        {
            if(isset($TopicView->$playerId))
            {
               return $TopicView->$playerId < 0 ? $lastPost : $TopicView->$playerId;
            }
            return -1;
        }
    }
     public static function GetNextPostData(int $postId, $data): array
     {
        $posts = $data->posts;
        $index = array_search($postId, array_column($posts, 'name'));
        if ($index === false) {
            $index= 0; // Post not found, return first page as default
        } elseif(isset($posts[$index+1]))
        {
           $index++;
        }
        $nextPostId= $posts[$index]->name;
        return array('post'=>$nextPostId, 'page'=> (int)floor(($index) / Forum::$PostsPerPage) + 1);
     }
}