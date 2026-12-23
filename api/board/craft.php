<?php
/**
 * Crafting for the new board (module BoardV2), as the game's panel shows
 * it (load_inventory.php?craft): without ?item the items one carries that
 * a recipe uses (their inventory lines, InventoryRows), with ?item= what
 * that item makes and how it is made (CraftView::recipes), each item with
 * its sheet as data (Item::sheet). Making goes through api/board/act.php.
 */

use App\Board\BoardRequest;
use App\Factory\PlayerFactory;
use App\View\Inventory\CraftView;
use App\View\Inventory\InventoryRows;
use Classes\Item;

define('SESSION_READ_ONLY', true);
require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');

BoardRequest::answer(static function (BoardRequest $request): array {
    $player = $request->player;
    $player->get_data();
    if (empty($request->get('item'))) {
        return ['rows' => InventoryRows::rows(CraftView::ingredients($player)), 'notice' => CraftView::ADVANCED_NOTICE];
    }

    // The item's read model goes as its sheet: what a click on its picture shows
    $sheet = static fn (array $item): array => ['sheet' => Item::sheet($item['data'])] + array_diff_key($item, ['data' => true]);
    $data = CraftView::recipes($player, $request->int('item'));
    return [
        'item' => $sheet($data['item']),
        'own' => $data['own'] === null ? null : ['ingredients' => array_map($sheet, $data['own']['ingredients'])] + $data['own'],
        'recipes' => array_map(static fn (array $recipe): array => [
            'result' => $sheet($recipe['result']),
            'ingredients' => array_map($sheet, $recipe['ingredients']),
        ] + $recipe, $data['recipes']),
        'notice' => CraftView::ADVANCED_NOTICE,
    ];
}, PlayerFactory::active());
