<?php
/**
 * The character's own counters for the new board (module BoardV2): the
 * same as the current board's top bar (CharacterCounters).
 */

use App\Module\Module;
use App\Module\Modules;
use App\Service\Player\CharacterCounters;
use App\View\Hud\MinimapView;
use App\View\Hud\TopBarView;
use App\Tutorial\TutorialHelper;
use Classes\Player;

// Reads the session only: its lock is released at once (config.php)
define('SESSION_READ_ONLY', true);
require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');
// The game's paths are relative to the site root (img/…), and PHP runs a script from its own folder
chdir($_SERVER['DOCUMENT_ROOT']);

header('Content-Type: application/json; charset=utf-8');

$player = new Player(TutorialHelper::getActivePlayerId());
$player->get_data(false);
if (!Modules::on(Module::BoardV2, (int) $player->id, (string) $player->getCoords()->plan)) {
    http_response_code(404);
    ExitError('Module désactivé');
}

echo json_encode([
    'id' => (int) $player->id,
    'name' => (string) $player->data->name,
    'avatar' => (string) $player->data->avatar,
    'counters' => CharacterCounters::of($player),
    'place' => TopBarView::place($player),
    'minimap' => MinimapView::data($player),
], JSON_UNESCAPED_UNICODE);
