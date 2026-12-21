<?php
/**
 * Crafting for the new board (module BoardV2), as the game's panel shows
 * it (load_inventory.php?craft): without ?item the items one carries that
 * a recipe uses (their inventory lines, InventoryRows), with ?item= what
 * that item makes and how it is made (CraftView::recipes), each item with
 * its sheet as data (Item::sheet). Making goes through api/board/act.php.
 */

use App\Factory\PlayerFactory;
use App\Module\Module;
use App\Module\Modules;
use App\View\Inventory\CraftView;
use App\View\Inventory\InventoryRows;
use Classes\Item;

// Reads the session only: its lock is released at once (config.php)
define('SESSION_READ_ONLY', true);
require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');
chdir($_SERVER['DOCUMENT_ROOT']);

header('Content-Type: application/json; charset=utf-8');

$player = PlayerFactory::active();
$player->get_data();
if (!Modules::on(Module::BoardV2, (int) $player->id, (string) $player->getCoords()->plan)) {
    http_response_code(404);
    ExitError('Module désactivé');
}

if (empty($_GET['item'])) {
    echo json_encode(['rows' => InventoryRows::rows(CraftView::ingredients($player)), 'notice' => CraftView::ADVANCED_NOTICE], JSON_UNESCAPED_UNICODE);
    exit();
}

// The item's read model goes as its sheet: what a click on its picture shows
$sheet = static fn (array $item): array => ['sheet' => Item::sheet($item['data'])] + array_diff_key($item, ['data' => true]);
$data = CraftView::recipes($player, (int) $_GET['item']);
echo json_encode([
    'item' => $sheet($data['item']),
    'own' => $data['own'] === null ? null : ['ingredients' => array_map($sheet, $data['own']['ingredients'])] + $data['own'],
    'recipes' => array_map(static fn (array $recipe): array => [
        'result' => $sheet($recipe['result']),
        'ingredients' => array_map($sheet, $recipe['ingredients']),
    ] + $recipe, $data['recipes']),
    'notice' => CraftView::ADVANCED_NOTICE,
], JSON_UNESCAPED_UNICODE);
