<?php
/**
 * The forum for the new board (module BoardV2), as the game's panel shows
 * it (load_forum.php): without a parameter its home, the forums by
 * category (ForumHomeView::data); with ?forum= a forum's topics
 * (ForumView::rows), the missives being the reader's own. Opening a topic
 * and writing stay the game's screens for now.
 */

use App\Factory\PlayerFactory;
use App\Module\Module;
use App\Module\Modules;
use App\Service\PlayerService;
use App\View\Forum\ForumHomeView;
use App\View\Forum\ForumView;
use Classes\Forum;

// Reads the session only: its lock is released at once (config.php)
define('SESSION_READ_ONLY', true);
require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');
chdir($_SERVER['DOCUMENT_ROOT']);

header('Content-Type: application/json; charset=utf-8');

$active = PlayerFactory::active();
$active->get_data(false);
if (!Modules::on(Module::BoardV2, (int) $active->id, (string) $active->getCoords()->plan)) {
    http_response_code(404);
    ExitError('Module désactivé');
}
if (!empty($_SESSION['banned'])) {
    http_response_code(403);
    ExitError('Accès refusé');
}

if (empty($_GET['forum'])) {
    echo json_encode(['categories' => ForumHomeView::data($active)], JSON_UNESCAPED_UNICODE);
    exit();
}

$players = new PlayerService($_SESSION['playerId']);
$player = $players->GetPlayer($_SESSION['playerId']);
$player->get_data(false);
$forumJson = json()->decode('forum', 'forums/' . $_GET['forum']);
// The missives are only one's own, never a character one plays as someone else
$missivesOfAnother = $forumJson && $forumJson->name == 'Missives' && $player->id > 0 && $player->id != $_SESSION['originalPlayerId'];
if (!$forumJson || !Forum::may_access($player, $forumJson) || $missivesOfAnother) {
    http_response_code(403);
    ExitError('Accès refusé');
}

echo json_encode([
    'name' => (string) $forumJson->name,
    'category' => (string) $forumJson->category_id,
    'topics' => ForumView::rows($player, $forumJson, $players, isset($_GET['search']) ? (string) $_GET['search'] : null),
], JSON_UNESCAPED_UNICODE);
