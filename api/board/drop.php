<?php
/**
 * Drops an item from the new board's inventory (module BoardV2), as
 * inventory.php does for the game's page: a stack to the cell's purse, an
 * exemplar to the ground. The body is JSON {itemId, instanceId, n}; the
 * answer {refusal}, null when dropped.
 */

use App\Action\Condition\ItemPickCondition;
use App\Board\BoardRequest;
use App\Board\RequestRefused;
use App\Service\InventoryService;
use Classes\Item;

require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');

BoardRequest::answer(static function (BoardRequest $request): array {
    $request->mustPost();
    $request->player->get_data();
    $item = new Item($request->int('itemId'));
    if ($item->row === null) {
        throw RequestRefused::invalid();
    }
    $item->get_data();
    InventoryService::dropItem($request->player, $item, $request->int('n'), ItemPickCondition::numericId($request->get('instanceId')));

    return ['refusal' => null];
});
