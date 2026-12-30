<?php

namespace App\Service\Map;

use App\Database\QueryCache;
use App\Factory\EntityManagerFactory;
use App\Module\Module;
use App\Module\Modules;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * Sole writer of `biome_cells` — the cells of each biome, from the outlines.
 *
 * An outline is a list of [x, y] vertices on cell corners: cell (x, y)
 * spans the corners x..x+1 and y..y+1, its centre is (x + .5, y + .5). A
 * cell is in a biome when its centre is inside the outline or on its edge.
 * Where outlines overlap, the cell belongs to every biome covering it; the
 * highest stack_order (then the highest id) is on top. Who uses a setting
 * reads the topmost biome that defines it.
 *
 * The plan's default biome (is_default) has no outline: it takes the cells of
 * the map that no other biome covers, at any level. The map goes as far as
 * its surface has ground or objects.
 *
 * The cells hold no level: a reader adds onLevelSql(). On a level where a
 * biome's type names another type (biome_levels: a cavern under a forest),
 * that type comes just above the biome.
 */
final class BiomeCellService
{
    /** Rows per INSERT statement */
    private const BATCH = 5000;

    /** Slack for float error when a crossing falls exactly on a cell centre */
    private const EPSILON = 1e-9;

    /** An area covering any cell the INT columns can hold */
    private const WHOLE_PLAN = ['xMin' => -2147483648, 'xMax' => 2147483647, 'yMin' => -2147483648, 'yMax' => 2147483647];

    private Connection $db;

    /** @var list<string>|null names of the transition tiles, read once per instance */
    private ?array $transitionTileNames = null;

    public function __construct(?Connection $db = null)
    {
        $this->db = $db ?? EntityManagerFactory::getEntityManager()->getConnection();
    }

    /**
     * Recompute the plan's biome cells inside $area (the whole plan when
     * null) and return how many rows that area now holds. Saving a biome
     * can only change the cells under its old and new outline: callers
     * pass areaOf(new outline, old outline).
     *
     * @param array{xMin: int, xMax: int, yMin: int, yMax: int}|null $area cells included
     */
    public function rebuild(int $planId, ?array $area = null): int
    {
        $area ??= self::WHOLE_PLAN;
        $biomes = $this->db->fetchAllAssociative('SELECT id, zone, is_default, is_transition FROM biomes WHERE plan_id = ?', [$planId]);
        $default = null;
        $columns = [];
        $covered = [];
        foreach ($biomes as $biome) {
            if ($biome['is_default']) {
                $default = (int) $biome['id'];
                continue;
            }
            foreach (self::runs((array) json_decode((string) $biome['zone'], true), $area) as [$y, $from, $to]) {
                for ($x = $from; $x <= $to; $x++) {
                    // All ints built here, so inlined instead of thousands of bound parameters
                    $columns[$x][] = '(' . $planId . ',' . $x . ',' . $y . ',' . (int) $biome['id'] . ')';
                    // Patches of a transition lie on the default biome, they do not replace it
                    if (!$biome['is_transition']) {
                        $covered[$x][$y] = true;
                    }
                }
            }
        }
        $map = $default === null ? null : $this->surfaceArea($planId);
        if ($map !== null) {
            for ($x = max($map['xMin'], $area['xMin']); $x <= min($map['xMax'], $area['xMax']); $x++) {
                for ($y = max($map['yMin'], $area['yMin']); $y <= min($map['yMax'], $area['yMax']); $y++) {
                    if (!isset($covered[$x][$y])) {
                        $columns[$x][] = '(' . $planId . ',' . $x . ',' . $y . ',' . $default . ')';
                    }
                }
            }
        }
        // Column by column, as the primary key starts, so the inserts append to the index
        ksort($columns);
        $rows = array_merge(...$columns);

        $this->db->transactional(function (Connection $db) use ($planId, $area, $rows): void {
            $db->executeStatement(
                'DELETE FROM biome_cells WHERE plan_id = ? AND x BETWEEN ? AND ? AND y BETWEEN ? AND ?',
                [$planId, ...self::bounds($area)]
            );
            foreach (array_chunk($rows, self::BATCH) as $chunk) {
                $db->executeStatement('INSERT INTO biome_cells (plan_id, x, y, biome_id) VALUES ' . implode(',', $chunk));
            }
        });

        return count($rows);
    }

    /**
     * The smallest area holding everything the surface (z 0) of the plan shows; null for an empty plan.
     *
     * @return array{xMin: int, xMax: int, yMin: int, yMax: int}|null
     */
    private function surfaceArea(int $planId): ?array
    {
        $area = $this->db->fetchAssociative(
            'SELECT MIN(s.x) AS xMin, MAX(s.x) AS xMax, MIN(s.y) AS yMin, MAX(s.y) AS yMax FROM (
                 SELECT c.x, c.y FROM map_tiles t JOIN coords c ON c.id = t.coords_id
                 JOIN plans p ON p.slug = c.plan WHERE p.id = ? AND c.z = 0
                 UNION ALL
                 SELECT ec.x, ec.y FROM entity_cells ec JOIN plans p ON p.slug = ec.plan WHERE p.id = ? AND ec.z = 0
             ) s',
            [$planId, $planId]
        );

        return $area === false || $area['xMin'] === null ? null : array_map('intval', $area);
    }

    /** The default biomes follow the maps, which grow without any biome being saved. */
    public function rebuildDefaults(): void
    {
        foreach ($this->db->fetchFirstColumn('SELECT plan_id FROM biomes WHERE is_default = 1') as $planId) {
            $this->rebuild((int) $planId);
        }
    }

    /** Same as rebuild(), for a whole plan known by its slug; nothing to do on a plan without biomes. */
    public function rebuildPlan(string $plan): void
    {
        $planId = $this->db->fetchOne(
            'SELECT p.id FROM plans p WHERE p.slug = ? AND EXISTS (SELECT 1 FROM biomes b WHERE b.plan_id = p.id)',
            [$plan]
        );
        if ($planId !== false) {
            $this->rebuild((int) $planId);
        }
    }

    /** SQL condition: the row aliased $range (biomes, biome_levels) holds on the level $z. */
    public static function onLevelSql(string $range, string $z): string
    {
        return "({$range}.z_min IS NULL OR {$z} >= {$range}.z_min) AND ({$range}.z_max IS NULL OR {$z} <= {$range}.z_max)";
    }

    /** SQL condition: the biome aliased $other is above the one aliased $biome where both cover a cell. */
    public static function aboveSql(string $other, string $biome): string
    {
        return "({$other}.stack_order > {$biome}.stack_order OR ({$other}.stack_order = {$biome}.stack_order AND {$other}.id > {$biome}.id))";
    }

    /**
     * Names of the biomes of a cell, the top one first, then those that only
     * reach it by a transition; none while their
     * display is off for this player.
     *
     * @return list<string>
     */
    public function namesAt(string $plan, int $x, int $y, int $z, int $viewerId): array
    {
        if (!Modules::on(Module::BiomesDisplay, $viewerId, $plan)) {
            return [];
        }
        $coverage = $this->coverage($plan, $z, ['xMin' => $x, 'xMax' => $x, 'yMin' => $y, 'yMax' => $y]);

        $here = array_map(static fn (string $key): array => $coverage['biomes'][$key], $coverage['cells'][$x . ',' . $y] ?? []);
        usort($here, static fn (array $a, array $b): int => isset($a['transition']) <=> isset($b['transition']));

        return array_values(array_unique(array_column($here, 'name')));
    }

    /**
     * The biomes over an area of one level, for an overlay: each biome once
     * with its type's colour, and each cell's biome keys, the top one first.
     * A type found on that level by default counts as one biome.
     * Empty while the module is off.
     *
     * @param array{xMin: int, xMax: int, yMin: int, yMax: int} $area
     * @return array{biomes: array<string, array{name: string, color: string, transition?: true}>, cells: array<string, list<string>>} cells keyed "x,y"
     */
    public function coverage(string $plan, int $z, array $area): array
    {
        $coverage = ['biomes' => [], 'cells' => []];
        if (!Modules::on(Module::Biomes, null, $plan)) {
            return $coverage;
        }

        $rows = QueryCache::remember(['biome_cells', 'biomes', 'biome_types', 'biome_levels', 'plans'], 'biomes:coverage:' . implode(',', [$plan, $z, ...self::bounds($area)]), fn (): array => $this->db->fetchAllAssociative(
            'SELECT c.x, c.y, b.id, b.name, b.is_transition, t.color, lt.id AS level_id, lt.label AS level_name, lt.color AS level_color
             FROM biome_cells c
             JOIN plans p ON p.id = c.plan_id
             JOIN biomes b ON b.id = c.biome_id
             JOIN biome_types t ON t.id = b.biome_type_id
             LEFT JOIN biome_levels l ON l.biome_type_id = t.id AND ' . self::onLevelSql('l', (string) $z) . '
             LEFT JOIN biome_types lt ON lt.id = l.level_type_id
             WHERE p.slug = ? AND ' . self::onLevelSql('b', (string) $z) . ' AND c.x BETWEEN ? AND ? AND c.y BETWEEN ? AND ?
             ORDER BY b.stack_order DESC, b.id DESC',
            [$plan, ...self::bounds($area)]
        ));
        foreach ($rows as $row) {
            $cell = $row['x'] . ',' . $row['y'];
            if ($row['level_id'] !== null) {
                $key = self::levelKey((int) $row['level_id']);
                $coverage['biomes'][$key] ??= ['name' => (string) $row['level_name'], 'color' => (string) $row['level_color']];
                // Two forests meet over the same cavern
                if (!in_array($key, $coverage['cells'][$cell] ?? [], true)) {
                    $coverage['cells'][$cell][] = $key;
                }
            }
            $key = self::biomeKey((int) $row['id']);
            $coverage['biomes'][$key] ??= ['name' => (string) $row['name'], 'color' => (string) $row['color']] + ($row['is_transition'] ? ['transition' => true] : []);
            $coverage['cells'][$cell][] = $key;
        }

        return $coverage;
    }

    /** Cells between a cell and the closest one of the biome; 0 inside, null when farther than $within. */
    public function distanceTo(int $biomeId, int $x, int $y, int $within): ?int
    {
        $distance = $this->db->fetchOne(
            'SELECT MIN(GREATEST(ABS(x - ?), ABS(y - ?))) FROM biome_cells WHERE biome_id = ? AND x BETWEEN ? AND ? AND y BETWEEN ? AND ?',
            [$x, $y, $biomeId, $x - $within, $x + $within, $y - $within, $y + $within]
        );

        return $distance === null || $distance === false ? null : (int) $distance;
    }

    /** A drawn biome, where biomes and level types share a list. */
    public static function biomeKey(int $biomeId): string
    {
        return 'biome-' . $biomeId;
    }

    /** A type found by default on a level: the same one under every biome above it. */
    public static function levelKey(int $typeId): string
    {
        return 'level-' . $typeId;
    }

    /**
     * Transition tiles of the surface ground that a single biome covers
     * although they touch another biome's cell: the ground says the two
     * meet there, the outlines say otherwise. Usually the neighbour's
     * outline stops a row short. A transition inside a biome, between two
     * grounds of its palette, is no meeting and is left out.
     *
     * @return list<array{int, int}> [x, y]
     */
    public function loneTransitions(string $plan): array
    {
        $lone = [];
        // From the transition tiles, few, to their biomes through the primary key
        foreach (array_chunk($this->transitionTileNames(), self::BATCH) as $names) {
            $rows = $this->db->fetchAllNumeric(
                'SELECT c.x, c.y FROM map_tiles t
                 JOIN coords c ON c.id = t.coords_id
                 JOIN plans p ON p.slug = c.plan
                 JOIN biome_cells bc ON bc.plan_id = p.id AND bc.x = c.x AND bc.y = c.y
                 JOIN biomes b ON b.id = bc.biome_id AND ' . self::onLevelSql('b', '0') . '
                 WHERE c.plan = ? AND c.z = 0 AND t.foreground = 0 AND t.name IN (?)
                 GROUP BY c.x, c.y HAVING COUNT(*) = 1
                 ORDER BY c.y DESC, c.x',
                [$plan, $names],
                [ParameterType::STRING, ArrayParameterType::STRING]
            );
            foreach ($rows as [$x, $y]) {
                $lone[] = [(int) $x, (int) $y];
            }
        }
        if ($lone === []) {
            return [];
        }

        $planId = (int) $this->db->fetchOne('SELECT id FROM plans WHERE slug = ?', [$plan]);
        $top = $this->topBiomes($planId, [
            'xMin' => min(array_column($lone, 0)) - 1, 'xMax' => max(array_column($lone, 0)) + 1,
            'yMin' => min(array_column($lone, 1)) - 1, 'yMax' => max(array_column($lone, 1)) + 1,
        ]);

        return array_values(array_filter($lone, static function (array $cell) use ($top): bool {
            [$x, $y] = $cell;
            foreach ([[$x - 1, $y], [$x + 1, $y], [$x, $y - 1], [$x, $y + 1]] as [$nx, $ny]) {
                if (isset($top[$nx][$ny]) && $top[$nx][$ny] !== $top[$x][$y]) {
                    return true;
                }
            }

            return false;
        }));
    }

    /**
     * Cells whose centre is inside the outline or on its edge, sorted.
     *
     * @param array<mixed> $zone [[x, y], ...] corner vertices
     * @return list<array{int, int}>
     */
    public static function cellsInside(array $zone): array
    {
        $cells = [];
        foreach (self::runs($zone, self::WHOLE_PLAN) as [$y, $from, $to]) {
            for ($x = $from; $x <= $to; $x++) {
                $cells[] = [$x, $y];
            }
        }
        sort($cells);

        return $cells;
    }

    /**
     * Whether the outline covers at least one cell; stops at the first.
     *
     * @param array<mixed> $zone
     */
    public static function coversACell(array $zone): bool
    {
        return self::runs($zone, self::WHOLE_PLAN)->valid();
    }

    /**
     * The rectangle of cells the outlines can cover, null when none can.
     *
     * @param array<mixed> ...$zones
     * @return array{xMin: int, xMax: int, yMin: int, yMax: int}|null
     */
    public static function areaOf(array ...$zones): ?array
    {
        $corners = array_merge(...array_map(self::corners(...), $zones));
        if ($corners === []) {
            return null;
        }
        $xs = array_column($corners, 0);
        $ys = array_column($corners, 1);

        // Corners x..x' bound the cells x..x' - 1
        return [
            'xMin' => (int) floor(min($xs)),
            'xMax' => (int) ceil(max($xs)) - 1,
            'yMin' => (int) floor(min($ys)),
            'yMax' => (int) ceil(max($ys)) - 1,
        ];
    }

    /**
     * Which biome is on top of each cell of the area, at the surface (z 0).
     *
     * @param array{xMin: int, xMax: int, yMin: int, yMax: int} $area
     * @return array<int, array<int, int>> [x][y] biome id
     */
    private function topBiomes(int $planId, array $area): array
    {
        $top = [];
        $biomes = $this->db->fetchAllAssociative(
            'SELECT b.id, b.zone FROM biomes b WHERE b.plan_id = ? AND ' . self::onLevelSql('b', '0') . ' ORDER BY b.stack_order, b.id',
            [$planId]
        );
        // Bottom first: each biome covers what was laid before it
        foreach ($biomes as $biome) {
            foreach (self::runs((array) json_decode((string) $biome['zone'], true), $area) as [$y, $from, $to]) {
                for ($x = $from; $x <= $to; $x++) {
                    $top[$x][$y] = (int) $biome['id'];
                }
            }
        }

        return $top;
    }

    /**
     * The outline's cells, row by row, as runs [y, first x, last x], cut
     * to the area.
     *
     * Each row's centre line (y + .5) crosses the outline an even number of
     * times; sorted, the crossings pair up: inside from the 1st to the 2nd,
     * from the 3rd to the 4th, and so on. Corners sit on whole numbers, so
     * a centre line never runs through a corner nor along an edge.
     *
     * @param array<mixed> $zone
     * @param array{xMin: int, xMax: int, yMin: int, yMax: int} $area
     * @return \Generator<array{int, int, int}>
     */
    private static function runs(array $zone, array $area): \Generator
    {
        $corners = self::corners($zone);
        if ($corners === []) {
            return;
        }
        $ys = array_column($corners, 1);
        $firstRow = max((int) floor(min($ys)), $area['yMin']);
        $lastRow = min((int) ceil(max($ys)) - 1, $area['yMax']);

        for ($y = $firstRow; $y <= $lastRow; $y++) {
            $lastTaken = PHP_INT_MIN;
            foreach (array_chunk(self::crossings($corners, $y + 0.5), 2) as [$enter, $leave]) {
                // The cells whose centre x + .5 lies between the two crossings, both included
                $from = (int) ceil($enter - 0.5 - self::EPSILON);
                $to = (int) floor($leave - 0.5 + self::EPSILON);
                // A self-crossing outline can start a run on the cell the previous one ended on
                $from = max($from, $lastTaken + 1, $area['xMin']);
                $to = min($to, $area['xMax']);
                if ($from <= $to) {
                    yield [$y, $from, $to];
                    $lastTaken = $to;
                }
            }
        }
    }

    /**
     * Where the horizontal line at $y crosses the outline's edges, sorted.
     *
     * @param list<array{float, float}> $corners
     * @return list<float> x of each crossing
     */
    private static function crossings(array $corners, float $y): array
    {
        $xs = [];
        $from = end($corners);
        foreach ($corners as $to) {
            [$x1, $y1] = $from;
            [$x2, $y2] = $to;
            if (($y1 > $y) !== ($y2 > $y)) {
                $xs[] = $x1 + ($y - $y1) * ($x2 - $x1) / ($y2 - $y1);
            }
            $from = $to;
        }
        sort($xs);

        return $xs;
    }

    /**
     * @param array<mixed> $zone
     * @return list<array{float, float}> the well-formed corners; none when fewer than three
     */
    private static function corners(array $zone): array
    {
        $points = array_values(array_filter(
            $zone,
            static fn ($p): bool => is_array($p) && count($p) >= 2 && is_numeric($p[0]) && is_numeric($p[1])
        ));
        if (count($points) < 3) {
            return [];
        }

        return array_map(static fn (array $p): array => [(float) $p[0], (float) $p[1]], $points);
    }

    /**
     * @param array{xMin: int, xMax: int, yMin: int, yMax: int} $area
     * @return list<int> for "x BETWEEN ? AND ? AND y BETWEEN ? AND ?"
     */
    private static function bounds(array $area): array
    {
        return [$area['xMin'], $area['xMax'], $area['yMin'], $area['yMax']];
    }

    /** @return list<string> */
    private function transitionTileNames(): array
    {
        return $this->transitionTileNames ??= array_map(
            'strval',
            $this->db->fetchFirstColumn('SELECT name FROM terrain_tiles WHERE wang_id IS NOT NULL')
        );
    }
}
