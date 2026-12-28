<?php

namespace App\Service\Map;

use Doctrine\DBAL\Connection;

/** The coords ids of many cells of a level at once, where View::get_coords_id() asks for one. */
final class CellIds
{
    private const BATCH = 1000;

    /**
     * The coords ids of these cells, created where missing.
     *
     * @param list<array{int, int}> $cells
     * @return array<string, int> "x,y" => coords id, in the order asked
     */
    public static function of(Connection $db, string $plan, int $z, array $cells): array
    {
        if ($cells === []) {
            return [];
        }
        foreach (array_chunk($cells, self::BATCH) as $chunk) {
            $db->executeStatement(
                'INSERT IGNORE INTO coords (x, y, z, plan) VALUES ' . implode(',', array_fill(0, count($chunk), '(?, ?, ?, ?)')),
                array_merge(...array_map(static fn (array $cell): array => [$cell[0], $cell[1], $z, $plan], $chunk))
            );
        }
        $ids = array_fill_keys(array_map(static fn (array $cell): string => $cell[0] . ',' . $cell[1], $cells), 0);
        foreach ($db->fetchAllAssociative(
            'SELECT id, x, y FROM coords WHERE plan = ? AND z = ? AND x BETWEEN ? AND ? AND y BETWEEN ? AND ?',
            [$plan, $z, min(array_column($cells, 0)), max(array_column($cells, 0)), min(array_column($cells, 1)), max(array_column($cells, 1))]
        ) as $row) {
            $key = $row['x'] . ',' . $row['y'];
            if (isset($ids[$key])) {
                $ids[$key] = (int) $row['id'];
            }
        }

        return $ids;
    }
}
