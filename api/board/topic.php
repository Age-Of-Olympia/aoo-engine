<?php
/**
 * A forum topic or a missive for the new board (module BoardV2), as the
 * game's panel shows it (load_forum.php?topic=): one page of its posts
 * (TopicView::posts), the text as HtmlTree::ofPost, and what the reader
 * may do. Reading the page marks its posts seen, as the game's page does.
 * A missive's recipients stay the game's screen (load_forum.php?recipients=).
 */

use App\Module\Module;
use App\Module\Modules;
use App\Service\AdminAuthorizationService;
use App\Service\AdminMenuAccessService;
use App\Service\PlayerService;
use App\View\Forum\TopicView;
use App\View\HtmlTree;
use Classes\Forum;

require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');
chdir($_SERVER['DOCUMENT_ROOT']);

header('Content-Type: application/json; charset=utf-8');

$players = new PlayerService($_SESSION['playerId']);
$player = $players->GetPlayer($_SESSION['playerId']);
$player->get_data(false);
if (!Modules::on(Module::BoardV2, (int) $player->id, (string) $player->getCoords()->plan)) {
    http_response_code(404);
    ExitError('Module désactivé');
}

$name = (string) ($_GET['topic'] ?? '');
$topJson = ctype_digit($name) ? json()->decode('forum', 'topics/' . $name) : null;
$forumJson = $topJson ? json()->decode('forum', 'forums/' . $topJson->forum_id) : null;
if (!$topJson || !$forumJson || !empty($_SESSION['banned']) || !Forum::may_read_topic($player, $forumJson, $topJson)) {
    http_response_code(403);
    ExitError('Accès refusé');
}
$paging = TopicView::paging($topJson, $_GET['page'] ?? null);
if ($paging === null) {
    http_response_code(400);
    ExitError('error page');
}
[$page, $pages, $first] = $paging;

$canModerate = (new AdminMenuAccessService())->viewerAllows('forum.moderate');
[$posts, $last] = TopicView::posts(array_slice($topJson->posts, $first, Forum::$PostsPerPage, true), $topJson, $forumJson, $player, $players, $canModerate);
Forum::put_view($topJson, $last);
$closed = !empty($topJson->closed);

echo json_encode([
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
], JSON_UNESCAPED_UNICODE);
