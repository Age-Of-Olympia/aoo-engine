<?php
/**
 * Crafting for the new board (module BoardV2), as the game's panel shows
 * it (load_inventory.php?craft): without ?item the items one carries that
 * a recipe uses (their inventory lines, InventoryRows), with ?item= what
 * that item makes and how it is made (Crafting::recipes), each item with
 * its sheet as data (Item::sheet). Making goes through api/board/act.php.
 */

use App\ReadModel\Crafting;
use App\Board\BoardRequest;
use App\Board\RequestRefused;
use App\Factory\PlayerFactory;
use App\ReadModel\InventoryRows;
use Classes\Item;

define('SESSION_READ_ONLY', true);
require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');

BoardRequest::answer(static function (BoardRequest $request): array {
    $player = $request->player;
    $player->get_data();
    if (empty($request->get('item'))) {
        return ['rows' => InventoryRows::rows(Crafting::ingredients($player)), 'notice' => Crafting::ADVANCED_NOTICE];
    }

    if ((new Item($request->int('item')))->row === null) {
        throw RequestRefused::invalid();
    }

    // The item's read model goes as its sheet: what a click on its picture shows
    $sheet = static fn (array $item): array => ['sheet' => Item::sheet($item['data'])] + array_diff_key($item, ['data' => true]);
    $data = Crafting::recipes($player, $request->int('item'));
    return [
        'item' => $sheet($data['item']),
        'own' => $data['own'] === null ? null : ['ingredients' => array_map($sheet, $data['own']['ingredients'])] + $data['own'],
        'recipes' => array_map(static fn (array $recipe): array => [
            'result' => $sheet($recipe['result']),
            'ingredients' => array_map($sheet, $recipe['ingredients']),
        ] + $recipe, $data['recipes']),
        'notice' => Crafting::ADVANCED_NOTICE,
    ];
}, PlayerFactory::active());
