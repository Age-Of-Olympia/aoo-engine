<?php
/**
 * The forum for the new board (module BoardV2), as the game's panel shows
 * it (load_forum.php): without a parameter its home, the forums by
 * category (ForumHomeView::data); with ?forum= a forum's topics
 * (ForumView::rows), the missives being the reader's own. Opening a topic
 * and writing stay the game's screens for now.
 */

use App\Board\BoardRequest;
use App\Board\RequestRefused;
use App\Factory\PlayerFactory;
use App\Service\PlayerService;
use App\View\Forum\ForumHomeView;
use App\View\Forum\ForumView;
use Classes\Forum;

define('SESSION_READ_ONLY', true);
require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');

BoardRequest::answer(static function (BoardRequest $request): array {
    $request->player->get_data(false);
    if (!empty($_SESSION['banned'])) {
        throw new RequestRefused(403, 'Accès refusé');
    }

    if (empty($_GET['forum'])) {
        return ['categories' => ForumHomeView::data($request->player)];
    }

    $players = new PlayerService($_SESSION['playerId']);
    $player = $players->GetPlayer($_SESSION['playerId']);
    $player->get_data(false);
    $forumJson = json()->decode('forum', 'forums/' . $_GET['forum']);
    // The missives are only one's own, never a character one plays as someone else
    $missivesOfAnother = $forumJson && $forumJson->name == 'Missives' && $player->id > 0 && $player->id != $_SESSION['originalPlayerId'];
    if (!$forumJson || !Forum::may_access($player, $forumJson) || $missivesOfAnother) {
        throw new RequestRefused(403, 'Accès refusé');
    }

    return [
        'name' => (string) $forumJson->name,
        'category' => (string) $forumJson->category_id,
        'topics' => ForumView::rows($player, $forumJson, $players, isset($_GET['search']) ? (string) $_GET['search'] : null),
    ];
}, PlayerFactory::active());
