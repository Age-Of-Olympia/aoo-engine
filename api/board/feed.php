<?php
/**
 * A side panel feed for the new board (module BoardV2), as data: the
 * messages of the day (?feed=mdj) or the events seen (?feed=events), as
 * load_chat.php and load_events.php show them on the game's page
 * (FeedRenderer).
 */

use App\Module\Module;
use App\Module\Modules;
use App\Tutorial\TutorialHelper;
use App\View\Hud\FeedRenderer;
use Classes\Player;

// Reads the session only: its lock is released at once (config.php)
define('SESSION_READ_ONLY', true);
require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');
chdir($_SERVER['DOCUMENT_ROOT']);

header('Content-Type: application/json; charset=utf-8');

$player = new Player(TutorialHelper::getActivePlayerId());
$player->get_data(false);
if (!Modules::on(Module::BoardV2, (int) $player->id, (string) $player->getCoords()->plan)) {
    http_response_code(404);
    ExitError('Module désactivé');
}

echo json_encode(match ($_GET['feed'] ?? '') {
    'mdj' => FeedRenderer::mdjData($player),
    'events' => FeedRenderer::eventsData($player),
    default => (function (): never {
        http_response_code(400);
        ExitError('Invalid request');
    })(),
}, JSON_UNESCAPED_UNICODE);
