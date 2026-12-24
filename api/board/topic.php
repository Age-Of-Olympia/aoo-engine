<?php
/**
 * A forum topic or a missive for the new board (module BoardV2), as the
 * game's panel shows it (load_forum.php?topic=): one page of its posts
 * (TopicPosts::posts), the text as HtmlTree::ofPost, and what the reader
 * may do. Reading the page marks its posts seen, as the game's page does.
 * A missive's recipients stay the game's screen (load_forum.php?recipients=).
 */

use App\ReadModel\TopicPosts;
use App\Board\BoardRequest;
use App\Board\RequestRefused;
use App\Service\AdminAuthorizationService;
use App\Service\AdminMenuAccessService;
use App\Service\PlayerService;
use App\ReadModel\HtmlTree;
use Classes\Forum;

require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');

$players = new PlayerService($_SESSION['playerId']);
BoardRequest::answer(static function (BoardRequest $request) use ($players): array {
    $player = $request->player;
    $player->get_data(false);
    $name = (string) ($_GET['topic'] ?? '');
    $topJson = ctype_digit($name) ? json()->decode('forum', 'topics/' . $name) : null;
    $forumJson = $topJson ? json()->decode('forum', 'forums/' . $topJson->forum_id) : null;
    if (!$topJson || !$forumJson || !empty($_SESSION['banned']) || !Forum::may_read_topic($player, $forumJson, $topJson)) {
        throw new RequestRefused(403, 'Accès refusé');
    }
    $paging = TopicPosts::paging($topJson, $_GET['page'] ?? null);
    if ($paging === null) {
        throw new RequestRefused(400, 'error page');
    }
    [$page, $pages, $first] = $paging;

    $canModerate = (new AdminMenuAccessService())->viewerAllows('forum.moderate');
    [$posts, $last] = TopicPosts::posts(array_slice($topJson->posts, $first, Forum::$PostsPerPage, true), $topJson, $forumJson, $player, $players, $canModerate);
    Forum::put_view($topJson, $last);
    $closed = !empty($topJson->closed);

    return [
        'name' => (string) $topJson->name,
        'title' => (string) $topJson->title,
        'forum' => (string) $topJson->forum_id,
        'category' => (string) $forumJson->category_id,
        'missive' => $topJson->forum_id == 'Missives',
        'rename' => $canModerate,
        'closed' => $closed,
        // A closed topic takes replies from the admins only, and says so
        'reply' => !$closed ? 'Répondre' : (AdminAuthorizationService::isAdmin() ? 'Répondre (admin only)' : null),
        'total' => count($topJson->posts),
        'page' => $page,
        'pages' => $pages,
        'posts' => array_map(
            static fn (array $post): array => ['text' => HtmlTree::ofPost($post['html'])] + array_diff_key($post, ['html' => true]),
            array_values($posts)
        ),
    ];
}, $players->GetPlayer($_SESSION['playerId']));
