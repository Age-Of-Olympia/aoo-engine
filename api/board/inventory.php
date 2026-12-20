<?php
/**
 * The inventory for the new board (module BoardV2): the same lines as the
 * game's inventory panel (InventoryView::data), drawn by js/board/inventory.js.
 */

use App\Module\Module;
use App\Module\Modules;
use App\Tutorial\TutorialHelper;
use App\View\Inventory\InventoryView;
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

echo json_encode(InventoryView::data(), JSON_UNESCAPED_UNICODE);
