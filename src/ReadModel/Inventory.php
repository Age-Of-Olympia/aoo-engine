<?php

namespace App\ReadModel;

use App\Board\BoardImages;
use App\Factory\PlayerFactory;
use App\ReadModel\InventoryRows;
use App\Service\ContainerService;
use App\Service\EquipmentSlotService;
use App\Service\WornBagService;
use App\Tutorial\TutorialHelper;
use Classes\Item;

/** What a character carries, in sections. */
final class Inventory
{
    /**
     * The inventory as data, for the new board (api/board/inventory.php):
     * the equipment and consumable counters, what is worn and each bag,
     * the slots, and whether the player owns
     * chests, doors or buildings (shown by load_inventory.php?assets).
     *
     * @return array<string, mixed>
     */
    public static function of(): array
    {
        $player = PlayerFactory::legacy(TutorialHelper::getActivePlayerId());
        $playerId = (int) $player->id;
        $caracsMax = $player->get_caracsJson();
        $left = static fn (string $pool): int => (int) $player->getRemaining($pool);

        return [
            'pools' => array_map(static fn (string $pool, string $label): array => [
                'key' => $pool, 'label' => $label, 'left' => $left($pool), 'max' => (int) ($caracsMax->$pool ?? 0), 'tip' => CARACS_TXT_LONG[$pool],
            ], ['ae', 'ac'], ['Actions d\'équipement', 'Actions de consommable']),
            'sections' => array_map(static fn (array $section): array => [
                'rows' => InventoryRows::rows($section['rows'], $left('ae'), $left('a'), $left('ac')),
            ] + $section, self::sections($playerId, Item::get_item_list($playerId))),
            // Every slot in order, with its name: a two-handed weapon takes both hands
            'slots' => array_map(static fn (string $slot): array => ['name' => $slot, 'label' => EquipmentSlotService::LABELS[$slot]], ITEM_EMPLACEMENT_FORMAT),
            // Equipping more needs a free slot (rings and ammunition apart): « Équiper (Max.) » otherwise
            'freeSlot' => (bool) Item::get_free_emplacement($player),
            'hasFaction' => (string) ($player->get_data(false)->faction ?? '') !== '',
            'hasAssets' => self::ownsAssets($playerId),
        ];
    }

    /**
     * What is worn, then each bag worn on top of the player's own, then that one.
     * ContainerService counts the lines: it is also what refuses one too many.
     *
     * @param array<object> $itemList
     * @return list<array{worn: bool, title: string, purpose: string, icon: string, used: int, lines: int|null, rows: array<object>}>
     */
    public static function sections(int $playerId, array $itemList): array
    {
        $wornBags = new WornBagService();
        $container = new ContainerService();
        $bags = $wornBags->layout($playerId)['bags'];
        $purposes = $bags === [] ? [] : $wornBags->choices();

        $worn = array_filter($itemList, static fn (object $row): bool => !empty($row->equiped));
        $rest = array_diff_key($itemList, $worn);
        $order = array_flip(ITEM_EMPLACEMENT_FORMAT);
        uasort($worn, static fn (object $a, object $b): int => ($order[$a->equiped] ?? 99) <=> ($order[$b->equiped] ?? 99));
        $limited = array_filter($worn, static fn (object $row): bool => Item::countsTowardEquipLimit((string) $row->equiped, !empty($row->off_limit)));
        $sections = [
            ['worn' => true, 'title' => 'Équipé', 'purpose' => '', 'icon' => '', 'used' => count($limited), 'lines' => ITEM_LIMIT, 'rows' => $worn],
        ];
        foreach ($bags as $bag) {
            $rows = array_filter($rest, static fn (object $row): bool => !isset($row->instance_id) && in_array((int) $row->id, $bag['items'], true));
            $rest = array_diff_key($rest, $rows);
            $sections[] = [
                'worn' => false, 'title' => $bag['label'], 'purpose' => $purposes[$bag['holds']] ?? '', 'icon' => BoardImages::exemplarSprite($bag['name'], $bag['label']),
                'used' => count($bag['items']), 'lines' => $bag['lines'], 'rows' => $rows,
            ];
        }
        $sections[] = [
            'worn' => false, 'title' => 'Dans votre sac', 'purpose' => '', 'icon' => '',
            'used' => $container->lineCountOf($playerId), 'lines' => $container->capacityOf($playerId), 'rows' => $rest,
        ];

        return $sections;
    }

    private static function ownsAssets(int $playerId): bool
    {
        return (new ContainerService())->chestsOwnedBy($playerId) !== []
            || (new \App\Service\FactionService())->doorsOwnedBy($playerId) !== []
            || (new \App\Service\FactionService())->buildingsOwnedBy($playerId) !== [];
    }
}
