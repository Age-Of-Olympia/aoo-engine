<?php
/**
 * Drops an item from the new board's inventory (module BoardV2), as
 * inventory.php does for the game's page: a stack to the cell's purse, an
 * exemplar to the ground. The body is JSON {itemId, instanceId, n}; the
 * answer {refusal}, null when dropped.
 */

use App\Action\Condition\ItemPickCondition;
use App\Exception\RefusalException;
use App\Module\Module;
use App\Module\Modules;
use App\Service\InventoryService;
use App\Tutorial\TutorialHelper;
use Classes\Item;
use Classes\Player;

require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');
chdir($_SERVER['DOCUMENT_ROOT']);

header('Content-Type: application/json; charset=utf-8');

// JSON only: a cross-site form cannot post it without a preflight
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !str_starts_with((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) {
    http_response_code(400);
    ExitError('Invalid request');
}

$player = new Player(TutorialHelper::getActivePlayerId());
$player->get_data();
if (!Modules::on(Module::BoardV2, (int) $player->id, (string) $player->getCoords()->plan)) {
    http_response_code(404);
    ExitError('Module désactivé');
}

$body = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($body) || !is_int($body['itemId'] ?? null) || !is_int($body['n'] ?? null)) {
    http_response_code(400);
    ExitError('Invalid request');
}

$item = new Item($body['itemId']);
$item->get_data();
try {
    InventoryService::dropItem($player, $item, $body['n'], ItemPickCondition::numericId($body['instanceId'] ?? null));
    echo json_encode(['refusal' => null]);
} catch (RefusalException $e) {
    echo json_encode(['refusal' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
