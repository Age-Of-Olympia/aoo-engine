<?php

namespace App\Monster;

use App\Factory\EntityManagerFactory;
use App\Service\Map\SolidGroundService;
use App\Service\Map\TileOccupancyService;
use Doctrine\DBAL\Connection;

/**
 * The cells around a monster it can walk on, loaded once per turn, and the
 * paths through them. It only steps on natural ground: a cell with a ground
 * tile, no obstacle, no element, no trigger (stairs, teleporters, forbidden
 * cells).
 */
final class Terrain
{
    /** @var array<string, int> "x,y" => coords id, the cells it may stand on */
    private array $free = [];

    private function __construct(private readonly int $x, private readonly int $y)
    {
    }

    public static function around(Monster $monster, int $range, ?Connection $db = null): self
    {
        $db ??= EntityManagerFactory::getEntityManager()->getConnection();
        $terrain = new self($monster->x, $monster->y);

        $cells = [];
        foreach ($db->fetchAllAssociative(
            "SELECT c.id, c.x, c.y FROM coords c
             WHERE c.plan = ? AND c.z = ? AND c.x BETWEEN ? AND ? AND c.y BETWEEN ? AND ?
               AND EXISTS (SELECT 1 FROM map_tiles t WHERE t.coords_id = c.id AND t.foreground = 0)
               AND NOT EXISTS (SELECT 1 FROM map_elements e WHERE e.coords_id = c.id AND e.name <> 'sang')
               AND NOT EXISTS (SELECT 1 FROM map_triggers g WHERE g.coords_id = c.id AND g.name <> 'grow')",
            [$monster->plan, $monster->z, $monster->x - $range, $monster->x + $range, $monster->y - $range, $monster->y + $range]
        ) as $row) {
            $cells[(int) $row['id']] = [(int) $row['x'], (int) $row['y']];
        }
        $blocked = (new TileOccupancyService($db))->blockedForStep(array_keys($cells), $monster->id, true);
        $full = (new SolidGroundService($db))->fullAmong($monster->plan, $monster->z, array_values($cells));
        foreach ($cells as $id => [$x, $y]) {
            if (!isset($blocked[$id]) && !isset($full["$x,$y"])) {
                $terrain->free["$x,$y"] = $id;
            }
        }

        return $terrain;
    }

    /** Cells between two cells, diagonals counting for one */
    public static function gap(int $x, int $y, int $toX, int $toY): int
    {
        return max(abs($x - $toX), abs($y - $toY));
    }

    public function isFree(int $x, int $y): bool
    {
        return isset($this->free["$x,$y"]);
    }

    public function idOf(int $x, int $y): ?int
    {
        return $this->free["$x,$y"] ?? null;
    }

    /** Free cells touching this one: what a player there has left to walk away. */
    public function exitsOf(int $x, int $y): int
    {
        return count(array_filter(self::neighbours($x, $y), fn (array $cell): bool => $this->isFree(...$cell)));
    }

    /**
     * Every cell the monster can reach within $steps.
     *
     * @param array{0: int, 1: int}|null $from the cell it starts from; null: its own
     * @param (callable(int, int): bool)|null $avoids cells it will not step on
     * @return array<string, array{x: int, y: int, steps: int, from: ?string}> by "x,y", the start included
     */
    public function reach(int $steps, ?array $from = null, ?callable $avoids = null): array
    {
        [$fromX, $fromY] = $from ?? [$this->x, $this->y];
        $start = "$fromX,$fromY";
        $seen = [$start => ['x' => $fromX, 'y' => $fromY, 'steps' => 0, 'from' => null]];
        $queue = [$start];
        for ($i = 0; $i < count($queue); $i++) {
            $here = $seen[$queue[$i]];
            if ($here['steps'] >= $steps) {
                continue;
            }
            foreach (self::neighbours($here['x'], $here['y']) as [$x, $y]) {
                if (!isset($seen["$x,$y"]) && $this->isFree($x, $y) && ($avoids === null || !$avoids($x, $y))) {
                    $seen["$x,$y"] = ['x' => $x, 'y' => $y, 'steps' => $here['steps'] + 1, 'from' => $queue[$i]];
                    $queue[] = "$x,$y";
                }
            }
        }

        return $seen;
    }

    /**
     * The steps from the monster to a cell of reach(), its own cell excluded.
     *
     * @param array<string, array{x: int, y: int, steps: int, from: ?string}> $reach
     * @return list<array{0: int, 1: int}>
     */
    public static function path(array $reach, string $to): array
    {
        $path = [];
        for ($key = $to; $reach[$key]['from'] !== null; $key = $reach[$key]['from']) {
            array_unshift($path, [$reach[$key]['x'], $reach[$key]['y']]);
        }

        return $path;
    }

    /** @return list<array{0: int, 1: int}> */
    private static function neighbours(int $x, int $y): array
    {
        return [
            [$x, $y + 1], [$x + 1, $y], [$x, $y - 1], [$x - 1, $y],
            [$x + 1, $y + 1], [$x + 1, $y - 1], [$x - 1, $y - 1], [$x - 1, $y + 1],
        ];
    }
}
