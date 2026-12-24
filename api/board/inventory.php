<?php
/**
 * The inventory for the new board (module BoardV2): the same lines as the
 * game's inventory panel (Inventory::of), drawn by js/board/inventory.js.
 */

use App\ReadModel\Inventory;
use App\Board\BoardRequest;

define('SESSION_READ_ONLY', true);
require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');

BoardRequest::answer(static function (BoardRequest $request): array {
    $request->player->get_data(false);

    return Inventory::of();
});
