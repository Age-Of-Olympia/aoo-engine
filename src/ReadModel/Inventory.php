<?php

namespace App\ReadModel;

use App\Factory\PlayerFactory;
use App\ReadModel\InventoryRows;
use App\Tutorial\TutorialHelper;
use Classes\Item;

/** What a character carries, in sections. */
final class Inventory
{
    /**
     * The inventory as data, for the new board (api/board/inventory.php):
     * the equipment and consumable counters, what is worn and the bag,
     * the item the preview shows first, and whether the player owns
     * chests, doors or buildings (shown by load_inventory.php?assets).
     *
     * @return array<string, mixed>
     */
    public static function of(): array
    {
        $player = PlayerFactory::legacy(TutorialHelper::getActivePlayerId());
        $playerId = (int) $player->id;
        $capacityService = new \App\Service\ContainerService();
        $capacity = $capacityService->capacityOf($playerId);
        $caracsMax = $player->get_caracsJson();
        $left = static fn (string $pool): int => (int) $player->getRemaining($pool);

        $worn = [];
        $bag = [];
        foreach (Item::get_item_list($playerId, bank: false) as $key => $row) {
            empty($row->equiped) ? $bag[$key] = $row : $worn[$key] = $row;
        }
        $rows = static fn (array $list): array => InventoryRows::rows($list, $left('ae'), $left('a'), $left('ac'));
        $preview = new Item(1);
        $preview->get_data();

        return [
            'pools' => array_map(static fn (string $pool, string $label): array => [
                'key' => $pool, 'label' => $label, 'left' => $left($pool), 'max' => (int) ($caracsMax->$pool ?? 0), 'tip' => CARACS_TXT_LONG[$pool],
            ], ['ae', 'ac'], ['Actions d\'équipement', 'Actions de consommable']),
            'sections' => [
                ['title' => 'Équipé', 'rows' => $rows($worn)],
                ['title' => 'Dans votre sac (' . $capacityService->lineCountOf($playerId) . ($capacity !== null ? '/' . $capacity : '') . ' lignes)', 'rows' => $rows($bag)],
            ],
            'preview' => [
                'name' => (string) $preview->row->name,
                'n' => (int) ($bag[$preview->id]->n ?? $worn[$preview->id]->n ?? 0),
                'text' => (string) $preview->data->text,
            ],
            // Equipping more needs a free slot (rings and ammunition apart): « Équiper (Max.) » otherwise
            'freeSlot' => (bool) Item::get_free_emplacement($player),
            'hasFaction' => (string) ($player->get_data(false)->faction ?? '') !== '',
            'hasAssets' => self::ownsAssets($playerId),
        ];
    }

    private static function ownsAssets(int $playerId): bool
    {
        return (new \App\Service\ContainerService())->chestsOwnedBy($playerId) !== []
            || (new \App\Service\FactionService())->doorsOwnedBy($playerId) !== []
            || (new \App\Service\FactionService())->buildingsOwnedBy($playerId) !== [];
    }
}
