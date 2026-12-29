<?php

namespace App\Service;

use App\Factory\EntityManagerFactory;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * The bags one wears on top of one's own: a worn item whose `capacity` keeps
 * lines for one sort of thing, named by `holds`. Nothing is stored in them:
 * where each stack lies is worked out here, for the line count and the screen alike.
 *
 * `holds`: "monster_loot", "cooking", "cooking:<kind of ingredient>" or "type:<item type>".
 */
final class WornBagService
{
    private const TYPES = ['consommable' => 'consommables', 'matiere' => 'matières', 'quete' => 'objets de quête'];

    private Connection $conn;

    public function __construct(?Connection $conn = null)
    {
        $this->conn = $conn ?? EntityManagerFactory::getEntityManager()->getConnection();
    }

    /** @return array<string, string> every sort of thing a bag can be made for */
    public function choices(): array
    {
        $choices = ['monster_loot' => 'viande et restes de monstres', 'cooking' => 'ingrédients de cuisine'];
        foreach ($this->conn->fetchAllKeyValue('SELECT code, label FROM cooking_ingredient_kinds ORDER BY position') as $code => $label) {
            $choices['cooking:' . $code] = mb_strtolower((string) $label) . ' (cuisine)';
        }
        foreach (self::TYPES as $type => $label) {
            $choices['type:' . $type] = $label;
        }

        return $choices;
    }

    /**
     * Where the holder's stacks lie, had these arrived or left. A stack goes to
     * the first bag made for it that has a line free; those with the fewest bags
     * to choose from are placed first, then by name. The rest is for the holder's own bag.
     *
     * @param list<int> $arriving
     * @param list<int> $leaving
     * @return array{bags: list<array{name: string, label: string, holds: string, lines: int, items: list<int>}>, rest: list<int>}
     */
    public function layout(int $holderId, array $arriving = [], array $leaving = []): array
    {
        $stacks = array_map('intval', $this->conn->fetchFirstColumn(
            "SELECT it.id FROM items it WHERE it.name <> ? AND (it.id IN (?) OR EXISTS (
                SELECT 1 FROM players_items pi WHERE pi.item_id = it.id AND pi.player_id = ? AND pi.slot = '' AND pi.equiped = '' AND pi.n > 0))
              ORDER BY it.name, it.id",
            [GoldService::ITEM, $arriving, $holderId],
            [ParameterType::STRING, ArrayParameterType::INTEGER, ParameterType::INTEGER]
        ));
        $stacks = array_values(array_diff($stacks, $leaving));

        $bags = [];
        $choices = array_fill_keys($stacks, []);
        foreach ($this->wornBy($holderId) as $index => $bag) {
            $bags[] = $bag + ['items' => []];
            foreach ($this->fitting($bag['holds'], $stacks) as $itemId) {
                $choices[$itemId][] = $index;
            }
        }
        uasort($choices, static fn (array $a, array $b): int => count($a) <=> count($b));

        $rest = [];
        foreach ($choices as $itemId => $candidates) {
            foreach ($candidates as $index) {
                if (count($bags[$index]['items']) < $bags[$index]['lines']) {
                    $bags[$index]['items'][] = $itemId;
                    continue 2;
                }
            }
            $rest[] = $itemId;
        }

        return ['bags' => $bags, 'rest' => $rest];
    }

    /** @return list<array{name: string, label: string, holds: string, lines: int}> */
    private function wornBy(int $holderId): array
    {
        return array_map(static fn (array $row): array => [
            'name' => (string) $row['name'], 'label' => (string) $row['label'], 'holds' => (string) $row['holds'], 'lines' => (int) $row['capacity'],
        ], $this->conn->fetchAllAssociative(
            "SELECT it.name, COALESCE(NULLIF(it.label, ''), it.name) AS label, it.holds, it.capacity FROM items it
              WHERE it.capacity > 0 AND it.holds <> '' AND it.emplacement <> '' AND (
                EXISTS (SELECT 1 FROM players_items pi WHERE pi.item_id = it.id AND pi.player_id = ? AND pi.equiped <> '')
                OR EXISTS (SELECT 1 FROM players e JOIN item_instances ii ON ii.entity_id = e.id
                    WHERE ii.item_id = it.id AND e.holder_id = ? AND e.slot = it.emplacement AND ii.destroyed = 0))
              ORDER BY it.name",
            [$holderId, $holderId]
        ));
    }

    /**
     * Those of these items that a bag made for this takes.
     *
     * @param list<int> $itemIds
     * @return list<int>
     */
    private function fitting(string $holds, array $itemIds): array
    {
        [$sort, $detail] = explode(':', $holds, 2) + [1 => ''];
        $from = match (true) {
            $sort === 'monster_loot' => 'SELECT DISTINCT item_id FROM monster_loot WHERE item_id IN (?) AND ? = \'\'',
            $sort === 'cooking' && $detail === '' => 'SELECT item_id FROM cooking_ingredients WHERE item_id IN (?) AND ? = \'\'',
            $sort === 'cooking' => 'SELECT item_id FROM cooking_ingredients WHERE item_id IN (?) AND kind = ?',
            $sort === 'type' => 'SELECT id FROM items WHERE id IN (?) AND type = ?',
            default => null,
        };

        return $from === null || $itemIds === [] ? [] : array_map('intval', $this->conn->fetchFirstColumn(
            $from,
            [$itemIds, $detail],
            [ArrayParameterType::INTEGER, ParameterType::STRING]
        ));
    }
}
