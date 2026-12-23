<?php
/**
 * The inventory for the new board (module BoardV2): the same lines as the
 * game's inventory panel (InventoryView::data), drawn by js/board/inventory.js.
 */

use App\Board\BoardRequest;
use App\View\Inventory\InventoryView;

define('SESSION_READ_ONLY', true);
require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');

BoardRequest::answer(static function (BoardRequest $request): array {
    $request->player->get_data(false);

    return InventoryView::data();
});
