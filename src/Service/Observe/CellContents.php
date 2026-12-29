<?php

namespace App\Service\Observe;

use App\Factory\EntityManagerFactory;
use App\Monster\Carcasses;
use App\Service\ContainerService;
use App\Service\EntityVisibility;
use App\Service\GroundLootService;
use App\Service\ItemInstanceService;
use App\Service\LockService;
use Classes\Db;
use Classes\Item;
use Classes\Player;

/**
 * What a cell itself holds, as data: what lies on the ground, the passage
 * under one's feet, what its open containers hold. The current board's
 * observation views (GroundLootView, PassageView, ContainerPeekView) and
 * the new board's panel both read it.
 */
final class CellContents
{
    /**
     * What lies there: stacks and exemplars, each with its picture; on
     * one's own cell, each line and the whole can be picked up.
     *
     * @return array{stacks: list<array{itemId: int, label: string, n: int, image: string}>, exemplars: list<array{instanceId: int, label: string, broken: bool, durability: int, durabilityMax: int, image: string}>, onOwnCell: bool}|null
     */
    public static function loot(Player $viewer, int $x, int $y, int $z, string $plan): ?array
    {
        $loot = (new GroundLootService())->listAt($x, $y, $z, $plan);
        // A plant is an entity: its own card shows it, and picks it
        if ($loot['stacks'] === [] && $loot['instances'] === []) {
            return null;
        }

        $stacks = [];
        foreach ($loot['stacks'] as $row) {
            $item = new Item($row->item_id);
            $item->get_data();
            $stacks[] = [
                'itemId' => (int) $row->item_id,
                'label' => (string) $item->data->name,
                'n' => (int) $row->n,
                'image' => self::mini((string) $row->name, (string) ($item->data->mini ?? '')),
            ];
        }
        $exemplars = [];
        foreach ($loot['instances'] as $row) {
            $exemplars[] = [
                'instanceId' => (int) $row->instance_id,
                'label' => $row->custom_name !== ''
                    ? '« ' . $row->custom_name . ' » (' . ucfirst($row->label) . ')'
                    : ucfirst($row->label),
                'broken' => ItemInstanceService::isBroken((int) $row->durability),
                'durability' => (int) $row->durability,
                'durabilityMax' => (int) $row->durability_max,
                'image' => self::mini((string) $row->name, 'img/items/' . $row->name . '_mini.webp'),
            ];
        }

        return [
            'stacks' => $stacks,
            'exemplars' => $exemplars,
            'onOwnCell' => $x === (int) $viewer->coords->x && $y === (int) $viewer->coords->y,
        ];
    }

    /**
     * The triggers of a cell.
     *
     * @return array<string, string> name => params, the oldest when two share a name
     */
    public static function triggers(int $x, int $y, int $z, string $plan): array
    {
        return array_column(array_reverse((new Db())->exeCached(
            ['map_triggers', 'coords'],
            'SELECT t.name, t.params FROM map_triggers t INNER JOIN coords c ON c.id = t.coords_id
             WHERE c.x = ? AND c.y = ? AND c.z = ? AND c.plan = ? ORDER BY t.id',
            [$x, $y, $z, $plan]
        )->fetch_all()), 'params', 'name');
    }

    /**
     * The passage on one's own cell (its `tp` trigger), to take it again:
     * the arrival of a stair is its own cell, and no step passes over it
     * again. The way it goes names the button.
     */
    public static function passage(Player $viewer, int $x, int $y, int $z, string $plan): ?string
    {
        if ($x !== (int) $viewer->coords->x || $y !== (int) $viewer->coords->y
            || $z !== (int) $viewer->coords->z || $plan !== (string) $viewer->coords->plan
        ) {
            return null;
        }
        $params = self::triggers($x, $y, $z, $plan)['tp'] ?? null;
        if ($params === null) {
            return null;
        }
        // params « x,y,z,plan »: a numeric z when the destination changes level
        $destZ = explode(',', $params)[2] ?? '';

        return is_numeric($destZ) ? ((int) $destZ > $z ? 'Monter' : 'Descendre') : 'Emprunter le passage';
    }

    /**
     * What the cell's containers hold, for whoever sees inside: open and
     * from beside it, from anywhere for its own people (seesContentsOf).
     *
     * @return list<array{name: string, entries: list<array{image: string, label: string}>}>
     */
    public static function containers(Player $viewer, int $x, int $y, int $z, string $plan): array
    {
        // Anchored on the cell or holding it: two indexed lookups, materialised once
        $cellId = '(SELECT id FROM coords WHERE x = ? AND y = ? AND z = ? AND plan = ?)';
        $cell = [$x, $y, $z, $plan];
        $entities = EntityManagerFactory::getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT p.id, p.name
               FROM (SELECT id FROM players WHERE coords_id = ' . $cellId . '
                     UNION SELECT player_id FROM entity_cells WHERE coords_id = ' . $cellId . ') occ
               JOIN players p ON p.id = occ.id',
            [...$cell, ...$cell]
        );

        $lock = new LockService();
        $service = new ContainerService();
        $visibility = new EntityVisibility($viewer);
        $containers = [];
        foreach ($entities as $entity) {
            $id = (int) $entity['id'];
            // Lockable and a container: a bank has a door but no chest to show
            if (!$lock->isLockable($id) || !$service->isContainer($id) || !$visibility->seesContentsOf($id)) {
                continue;
            }
            $contents = $service->contentsOf($id);
            $entries = [
                ...array_map(static fn (array $row): array => ['image' => \App\Board\BoardImages::exemplarSprite((string) $row['name'], (string) $row['name']), 'label' => ContainerService::stackLabel($row)], $contents['stacks']),
                ...array_map(static fn (array $row): array => ['image' => \App\Board\BoardImages::exemplarSprite((string) $row['name'], (string) $row['name']), 'label' => ContainerService::exemplarEntryLabel($row)], $contents['exemplars']),
            ];
            if ($entries !== []) {
                $containers[] = ['name' => (string) $entity['name'], 'entries' => $entries];
            }
        }

        return $containers;
    }

    /**
     * The carcass there: what is left on it, told to whoever may butcher it, from beside it.
     *
     * @return ?array{withinReach: bool, entries: list<array{image: string, label: string}>}
     */
    public static function carcass(Player $viewer, int $x, int $y, int $z, string $plan): ?array
    {
        $cell = (object) ['x' => $x, 'y' => $y, 'z' => $z, 'plan' => $plan];
        $carcasses = new Carcasses();
        $carcass = $carcasses->at($cell);
        if ($carcass === null) {
            return null;
        }
        $isWithinReach = Carcasses::isWithinReach($viewer->coords, $cell);

        return [
            'withinReach' => $isWithinReach,
            'entries' => $isWithinReach ? array_map(static fn (array $stack): array => [
                'image' => \App\Board\BoardImages::exemplarSprite($stack['name'], $stack['name']), 'label' => Carcasses::label($stack),
            ], $carcasses->contentsOf($carcass['id'])) : [],
        ];
    }

    /** An item's thumbnail: the preferred picture when it exists, else the exemplar chain (items art, walls sprite, initials). */
    private static function mini(string $name, string $preferred): string
    {
        return $preferred !== '' && is_file($preferred) ? $preferred : \App\Board\BoardImages::exemplarSprite($name, $name);
    }
}
