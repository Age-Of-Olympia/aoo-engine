<?php

namespace App\ReadModel;

use App\Factory\PlayerFactory;
use App\Module\Module;
use App\Module\Modules;
use App\Service\CookingService;
use App\Service\EquipmentSlotService;
use App\Service\InventoryService;
use App\Service\ItemEffectService;
use App\Service\ItemInstanceService;
use App\Service\ItemKeepingService;
use App\Service\Map\EntityTypeFootprintService;
use Classes\Item;

/**
 * An item list's rows as data: what the inventory shows of each line and
 * what its buttons may do. The game's page prints them (Ui::print_inventory),
 * the new board draws them (api/board/inventory.php, js/board/inventory.js).
 *
 * @phpstan-type Row array{
 *     id: int, instanceId: ?int, equipped: bool, slots: list<string>, useKind: string,
 *     name: string, customName: ?string, n: int, text: string, emplacement: string, offLimit: bool, price: int,
 *     type: string, filterText: string, bankable: bool, lockable: bool,
 *     state: ?array{text: string, tone: string, broken: bool}, stateTitle: string, wear: ?int, kept: string,
 *     caracs: list<array{text: string, tone: string, struck: bool}>, mini: string, sprite: string,
 *     build: ?array{action: string, footprint: ?list<mixed>, ghost: string},
 *     use: array{title: string, icon: string, usable: bool}, drop: bool, craft: bool
 * }
 */
final class InventoryRows
{
    /** @var ?array<string, mixed> the constructibles' footprints, read once */
    private static ?array $footprints = null;

    /**
     * @param array<int|string, object> $itemList Item::get_item_list's rows
     * @param ?int $aeLeft equipment actions left, null when not counted (same for A and Ac)
     * @return list<Row>
     */
    public static function rows(array $itemList, ?int $aeLeft = null, ?int $aLeft = null, ?int $acLeft = null): array
    {
        // The viewer's own registered exemplars (a consigne such as Charon's): the line under their name
        $keptMarks = !empty($_SESSION['playerId']) ? (new ItemKeepingService())->keptMarks(PlayerFactory::activeId()) : [];
        $cookingHints = Modules::used(Module::Cooking) ? (new CookingService())->hints() : [];
        $strikeByItem = (new ItemEffectService())->mapForItems(array_column($itemList, 'id'));

        $rows = [];
        foreach ($itemList as $row) {
            $rows[] = self::row($row, $keptMarks, $strikeByItem[(int) $row->id] ?? [], [$aeLeft, $aLeft, $acLeft], $cookingHints[(int) $row->id] ?? '');
        }

        return $rows;
    }

    /**
     * @param array<int, string> $keptMarks
     * @param array<mixed> $strike
     * @param array{0: ?int, 1: ?int, 2: ?int} $left Ae, A, Ac left
     * @param string $cookingHint what the item does in a pot, '' for nothing
     * @return Row
     */
    private static function row(object $row, array $keptMarks, array $strike, array $left, string $cookingHint): array
    {
        $item = new Item($row->id, $row);
        $item->get_data();
        $isInstance = isset($row->instance_id);
        $type = (string) ($item->data->type ?? '');
        $name = Item::get_formatted_name(ucfirst($item->data->name), $row);
        $customName = !empty($row->custom_name) ? (string) $row->custom_name : null;
        $label = $customName !== null ? '« ' . $customName . ' » (' . $name . ')' : $name;
        $equipped = !empty($row->equiped);
        $useKind = (string) InventoryService::useKind($item);
        // The item's face: its art, else the exemplar chain (walls sprite, initials frame)
        $sprite = \App\Board\BoardImages::exemplarSprite((string) $item->row->name, $label);
        $mini = 'img/items/' . $row->name . '_mini.webp';
        $state = ItemInstanceService::state($row);

        return [
            'id' => (int) $row->id,
            'instanceId' => $isInstance ? (int) $row->instance_id : null,
            'equipped' => $equipped,
            'slots' => self::slots($row, $item),
            'useKind' => $useKind,
            'name' => $name,
            'customName' => $customName,
            'n' => (int) $row->n,
            'text' => $item->data->text . ($cookingHint === '' ? '' : ' En cuisine : ' . htmlspecialchars(lcfirst($cookingHint), ENT_QUOTES, 'UTF-8') . '.'),
            'emplacement' => (string) ($item->data->emplacement ?? ''),
            // Worn, it does not count in the equipment limit
            'offLimit' => !empty($row->off_limit),
            'price' => (int) $item->data->price,
            'type' => $type,
            'filterText' => html_entity_decode(strip_tags($label), ENT_QUOTES, 'UTF-8'),
            'bankable' => !empty($item->row->is_bankable),
            'lockable' => !empty($item->row->lockable),
            'state' => $state,
            'stateTitle' => $state === null ? '' : ($state['broken']
                ? 'Brisé : ses bonus ne s\'appliquent plus. À recycler.'
                : 'Durabilité ' . (int) $row->durability . '/' . (int) $row->durability_max),
            // Percent left of an exemplar that has worn
            'wear' => $isInstance && (int) ($row->durability_max ?? 0) > (int) ($row->durability ?? 0)
                ? max(0, (int) round(100 * (int) $row->durability / (int) $row->durability_max)) : null,
            'kept' => $isInstance ? ($keptMarks[(int) $row->instance_id] ?? '') : '',
            'caracs' => Item::caracs($item->data, $strike),
            'mini' => file_exists($mini) ? $mini : $sprite,
            'sprite' => $sprite,
            'build' => $type === Item::TYPE_CONSTRUCTIBLE ? [
                'action' => 'construire',
                'footprint' => self::footprint((string) $item->row->name),
                'ghost' => \App\Board\BoardImages::structureSprite((string) $item->row->name, $label),
            ] : null,
            'use' => self::useButton($equipped, $type, $useKind, $left),
            // Dropping works on both a stack and an exemplar not worn; crafting only on a stack
            'drop' => !$isInstance || !$equipped,
            'craft' => !$isInstance,
        ];
    }

    /** @return list<string> the slots a worn item fills, both hands for a two-handed one */
    private static function slots(object $row, Item $item): array
    {
        if (empty($row->equiped)) {
            return [];
        }

        return (string) $row->equiped === 'deuxmains' || EquipmentSlotService::isTwoHanded($item)
            ? ['main1', 'main2']
            : [(string) $row->equiped];
    }

    /**
     * The row's « use » button, with the same costs as the `equiper` and
     * `consommer` actions: unequipping is free, equipping costs 1 Ae,
     * consuming 1 Ac, building 1 A. Without the point the button is
     * disabled and its title says why.
     *
     * @param array{0: ?int, 1: ?int, 2: ?int} $left
     * @return array{title: string, icon: string, usable: bool}
     */
    public static function useButton(bool $equipped, string $type, string $useKind, array $left): array
    {
        [$aeLeft, $aLeft, $acLeft] = $left;
        $has = static fn (?int $points): bool => $points === null || $points > 0;
        // One icon per gesture: equip, consume, read
        $icon = match (true) {
            $equipped => 'ra-reverse',
            $type === 'equipement' => 'ra-vest',
            $type === 'consommable' => 'ra-potion',
            default => 'ra-hand',
        };
        $button = static fn (string $title, bool $usable, string $lacking = ''): array
            => ['title' => $usable || $lacking === '' ? $title : $title . ' — ' . $lacking, 'icon' => $icon, 'usable' => $usable];

        if ($equipped) {
            return $button('Déséquiper', true);
        }
        if ($type === Item::TYPE_CONSTRUCTIBLE) {
            return $button('Construire (1 A)', $has($aLeft), 'plus d\'Action ce tour');
        }
        if ($useKind === InventoryService::USE_EQUIP) {
            return $button(($type === 'equipement' ? 'Équiper' : 'Utiliser') . ' (1 Ae)', $has($aeLeft), 'plus d\'Action d\'Équipement ce tour');
        }
        if ($useKind === InventoryService::USE_CONSUME) {
            return $button('Utiliser (1 Ac)', $has($acLeft), 'plus d\'Action de Consommable ce tour');
        }

        // No real use (a material, a consumable without effect): the server would refuse it anyway
        return $button('Cet objet n\'a pas d\'usage direct', false);
    }

    /** @return ?list<mixed> the cells a constructible's built form claims, null when single-cell */
    private static function footprint(string $itemName): ?array
    {
        self::$footprints ??= (new EntityTypeFootprintService())->catalogue();
        $footprint = self::$footprints[$itemName] ?? null;

        return $footprint === null || $footprint->isSingleCell() ? null : array_values($footprint->offsets());
    }
}
