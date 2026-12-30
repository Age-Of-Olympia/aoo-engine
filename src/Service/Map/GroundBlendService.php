<?php

namespace App\Service\Map;

use App\Factory\EntityManagerFactory;
use App\Service\TerrainTransitionService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Blends the grounds of a plan's surface (z 0) into each other, where two
 * biomes meet and between the shades of one biome, and puts them back.
 *
 * Each corner where cells meet takes one of their grounds: that of the
 * smallest patch, so that a patch of one cell stays. A cell whose corners
 * are not all of its own ground shows the transition tile of those four.
 * The smallest patches go first, taken by the ground around them.
 * Water, lava and cliffs keep their sharp edges.
 *
 * map_ground_blends keeps the ground each cell had. It counts only while the
 * cell still shows the tile laid here: a ground painted since wins.
 *
 * @phpstan-type Corners array{string, string, string, string}
 */
final class GroundBlendService
{
    /** Rows per statement */
    private const BATCH = 1000;

    /** The relief drawn as buildings. Temporary: goes once the game has real relief */
    public const CLIFFS = 'falaise\\_%';
    private const CLIFF_GROUND = 'falaise_';

    /** SQL: the row t of map_tiles joined to its blend, and the ground drawn under it. Converted: the two tables may not share a collation */
    public const JOIN = 'LEFT JOIN map_ground_blends gb ON gb.coords_id = t.coords_id AND CONVERT(gb.tile USING utf8mb4) = CONVERT(t.name USING utf8mb4)';
    public const GROUND = 'COALESCE(CONVERT(gb.ground USING utf8mb4), CONVERT(t.name USING utf8mb4))';

    /** A patch of one cell looks like a stain once blended */
    public const SMALLEST_PATCH = 2;

    /** The ground of a cell without a tile */
    private const BARE = '';

    private Connection $db;
    private TerrainTransitionService $tiles;

    public function __construct(?Connection $db = null, ?TerrainTransitionService $tiles = null)
    {
        $this->db = $db ?? EntityManagerFactory::getEntityManager()->getConnection();
        $this->tiles = $tiles ?? new TerrainTransitionService();
    }

    /**
     * The grounds as drawn, blended or not. A transition tile without its
     * former ground (a copied plan) counts as the ground most of its corners show.
     *
     * @return list<array{int, int, string}> x, y, tile
     */
    public function grounds(string $plan): array
    {
        $config = $this->tiles->loadTerrains()[TerrainTransitionService::GROUND_LAYER] ?? ['colors' => [], 'tiles' => []];
        $grounds = [];
        foreach ($this->db->fetchAllNumeric(
            'SELECT c.x, c.y, ' . self::GROUND . ' FROM map_tiles t JOIN coords c ON c.id = t.coords_id ' . self::JOIN . '
             WHERE c.plan = ? AND c.z = 0 AND t.foreground = 0 ORDER BY t.id',
            [$plan]
        ) as [$x, $y, $name]) {
            $corners = $config['tiles'][$name] ?? null;
            if (is_array($corners)) {
                $shown = array_count_values(array_filter($corners));
                $name = $config['colors'][(int) array_search(max($shown), $shown, true) - 1] ?? $name;
            }
            if ($name !== '') {
                $grounds[] = [(int) $x, (int) $y, (string) $name];
            }
        }

        return $grounds;
    }

    /**
     * The grounds as drawn, their patches under $smallest cells given to the
     * ground around them. Grounds without a biome type (a bridge, a stair)
     * and the cells left sharp stay.
     *
     * @return list<array{int, int, string}> x, y, tile
     */
    public function cleanedGrounds(string $plan, int $smallest): array
    {
        $grounds = $this->grounds($plan);
        $grid = $this->cleanGrid($plan, $grounds, $smallest);
        if ($grid === null) {
            return $grounds;
        }
        $cleaned = [];
        foreach ($grounds as [$x, $y, $name]) {
            $at = ($y - $grid['yMin'] + 1) * $grid['width'] + $x - $grid['xMin'] + 1;
            $name = $grid['cells'][$at] === $grid['drawn'][$at] ? $name : $grid['names'][$grid['cells'][$at]];
            if ($name !== self::BARE) {
                $cleaned[] = [$x, $y, $name];
            }
        }
        // A lone hole in a ground
        $bare = array_search(self::BARE, $grid['names'], true);
        foreach ($grid['drawn'] as $at => $number) {
            if ($number === $bare && $grid['cells'][$at] !== $bare) {
                $cleaned[] = [$at % $grid['width'] + $grid['xMin'] - 1, intdiv($at, $grid['width']) + $grid['yMin'] - 1, $grid['names'][$grid['cells'][$at]]];
            }
        }

        return $cleaned;
    }

    /**
     * The surface as a grid for CellPatches, before and after its small
     * patches are gone. A cell without a tile is of the ground BARE.
     *
     * @param list<array{int, int, string}> $grounds
     * @return array{cells: list<int>, drawn: list<int>, names: array<int, string>, width: int, xMin: int, yMin: int,
     *     rules: array<string, array<string, array{type: ?int, trees: bool}>>, background: string, sharp: array<string, true>}|null null: no ground
     */
    private function cleanGrid(string $plan, array $grounds, int $smallest): ?array
    {
        if ($grounds === []) {
            return null;
        }
        $rules = (new BiomeAutoRulesService($this->db))->of($plan);
        $background = pathinfo((string) $this->db->fetchOne('SELECT bg FROM plans WHERE slug = ?', [$plan]), PATHINFO_FILENAME);
        $sharp = $this->sharpCells($plan, $rules);
        $ground = [];
        foreach ($grounds as [$x, $y, $name]) {
            if (isset($ground[$x][$y])) {
                // Two tiles on one cell: not ours to merge
                $sharp[$x . ',' . $y] = true;
            }
            $ground[$x][$y] = $name;
        }
        [$columns, $rows] = [array_column($grounds, 0), array_column($grounds, 1)];
        [$xMin, $xMax, $yMin, $yMax] = [min($columns), max($columns), min($rows), max($rows)];

        // One empty cell all around, a number for each ground; 0 for those that take no part
        $width = $xMax - $xMin + 3;
        $numbers = [];
        $cells = array_fill(0, $width * ($yMax - $yMin + 3), 0);
        $left = [];
        for ($y = $yMin; $y <= $yMax; $y++) {
            for ($x = $xMin; $x <= $xMax; $x++) {
                $name = $ground[$x][$y] ?? self::BARE;
                $type = $name === self::BARE ? $rules['background'][$background]['type'] ?? null : $rules['ground'][$name]['type'] ?? null;
                if ($type !== null) {
                    $at = ($y - $yMin + 1) * $width + $x - $xMin + 1;
                    $cells[$at] = $numbers[$name] ??= count($numbers) + 1;
                    if (isset($sharp[$x . ',' . $y])) {
                        $left[$at] = $cells[$at];
                    }
                }
            }
        }
        $names = array_flip($numbers);
        $patches = new CellPatches($cells, $width);
        $patches->dropSmall($smallest);

        return [
            'cells' => array_values(array_replace($patches->cells(), $left)), 'drawn' => $cells, 'names' => $names,
            'width' => $width, 'xMin' => $xMin, 'yMin' => $yMin, 'rules' => $rules, 'background' => $background, 'sharp' => $sharp,
        ];
    }

    /**
     * The cells to blend and the ground of their four corners, four times
     * the same where a small patch goes. Nothing is saved.
     *
     * @param int $smallest patches under that many cells go
     * @param bool $shades also between two grounds of one biome, or of a type and its rim: no limit between biomes
     * @return array<string, Corners> "x,y" => top left, top right, bottom right, bottom left
     */
    public function corners(string $plan, int $smallest = self::SMALLEST_PATCH, bool $shades = false): array
    {
        $grid = $this->cleanGrid($plan, $this->grounds($plan), $smallest);
        if ($grid === null) {
            return [];
        }
        ['cells' => $cells, 'drawn' => $drawn, 'names' => $names, 'width' => $width, 'xMin' => $xMin, 'yMin' => $yMin,
            'rules' => $rules, 'background' => $background, 'sharp' => $sharp] = $grid;
        // A cell without a tile shows the background, painted elsewhere maybe: one ground from here on
        $bare = array_search(self::BARE, $names, true);
        $painted = array_search($background, $names, true);
        if ($bare !== false && $painted !== false) {
            $cells = array_map(static fn (int $number): int => $number === $bare ? $painted : $number, $cells);
        } elseif ($bare !== false) {
            $names[$bare] = $background;
        }
        $size = [];
        foreach ((new CellPatches($cells, $width))->patches() as $patch) {
            $size += array_fill_keys($patch, count($patch));
        }
        $blends = $this->blendingPairs($names, $rules, $background, $shades);

        $corners = [];
        foreach ($cells as $at => $own) {
            $cell = ($at % $width + $xMin - 1) . ',' . (intdiv($at, $width) + $yMin - 1);
            if ($own === 0 || isset($sharp[$cell])) {
                continue;
            }
            $four = [];
            // The game's y grows northwards: the row above is one width further
            foreach ([[-1, $width], [1, $width], [1, -$width], [-1, -$width]] as [$side, $row]) {
                $winner = $at;
                foreach ([$at + $side, $at + $row, $at + $side + $row] as $near) {
                    if ($cells[$near] !== 0 && [$size[$near], $names[$cells[$near]]] < [$size[$winner], $names[$cells[$winner]]]) {
                        $winner = $near;
                    }
                }
                $four[] = isset($blends[$own][$cells[$winner]]) ? $cells[$winner] : $own;
            }
            $tiles = array_map(static fn (int $number): string => $names[$number], $four);
            if (array_unique($tiles) !== [$names[$drawn[$at]] === self::BARE ? $background : $names[$drawn[$at]]]) {
                $corners[$cell] = $tiles;
            }
        }

        return $corners;
    }

    /**
     * Lays the transitions, those of a former run replaced.
     *
     * @return array{cells: int, generated: int, missing: list<string>} missing: grounds without a readable image, left sharp
     */
    public function blend(string $plan, int $smallest = self::SMALLEST_PATCH): array
    {
        $corners = $this->corners($plan, $smallest, true);
        $laid = $this->tiles->tilesForCorners(array_values($corners));
        $tiles = $cells = [];
        foreach ($corners as $cell => $four) {
            $tile = $laid['tiles'][implode('|', $four)] ?? null;
            if ($tile !== null) {
                $tiles[$cell] = $tile;
                $cells[] = array_map('intval', explode(',', $cell));
            }
        }

        $this->db->transactional(function () use ($plan, $cells, $tiles): void {
            $this->putBack($plan);
            $ids = CellIds::of($this->db, $plan, 0, $cells);
            $now = [];
            foreach (array_chunk($ids, self::BATCH) as $chunk) {
                foreach ($this->db->fetchAllAssociative(
                    'SELECT id, coords_id, name FROM map_tiles WHERE foreground = 0 AND coords_id IN (?)',
                    [$chunk],
                    [ArrayParameterType::INTEGER]
                ) as $row) {
                    $now[(int) $row['coords_id']] = $row;
                }
            }
            $rows = $blends = [];
            foreach ($ids as $cell => $id) {
                // The row keeps its id, so the drawing order does not change
                $rows[] = [$now[$id]['id'] ?? null, $tiles[$cell], $id];
                $blends[] = [$id, $tiles[$cell], $now[$id]['name'] ?? ''];
            }
            $this->write('INSERT INTO map_tiles (id, name, coords_id) VALUES %s ON DUPLICATE KEY UPDATE name = VALUES(name)', $rows);
            $this->write('REPLACE INTO map_ground_blends (coords_id, tile, ground) VALUES %s', $blends);
        });
        BoardChanges::plan($plan);

        return ['cells' => count($cells), 'generated' => $laid['generated'], 'missing' => $laid['missing']];
    }

    /** @return int how many cells show their former ground again */
    public function unblend(string $plan): int
    {
        $cells = $this->db->transactional(fn (): int => $this->putBack($plan));
        BoardChanges::plan($plan);

        return $cells;
    }

    private function putBack(string $plan): int
    {
        $blended = 'map_tiles t JOIN map_ground_blends gb ON gb.coords_id = t.coords_id AND CONVERT(gb.tile USING utf8mb4) = CONVERT(t.name USING utf8mb4)
            JOIN coords c ON c.id = t.coords_id';
        $where = ' WHERE c.plan = ? AND c.z = 0 AND t.foreground = 0 AND gb.ground ';
        $cells = $this->db->executeStatement('DELETE t FROM ' . $blended . $where . "= ''", [$plan])
            + $this->db->executeStatement('UPDATE ' . $blended . ' SET t.name = gb.ground' . $where . "<> ''", [$plan]);
        $this->db->executeStatement('DELETE gb FROM map_ground_blends gb JOIN coords c ON c.id = gb.coords_id WHERE c.plan = ? AND c.z = 0', [$plan]);

        return (int) $cells;
    }

    /** @param list<list<int|string|null>> $rows */
    private function write(string $sql, array $rows): void
    {
        foreach (array_chunk($rows, self::BATCH) as $chunk) {
            $this->db->executeStatement(sprintf($sql, implode(',', array_fill(0, count($chunk), '(?, ?, ?)'))), array_merge(...$chunk));
        }
    }

    /**
     * Grounds of different biome types, save a type and its rim; with
     * $shades, any two grounds but the painted cliffs.
     *
     * @param array<int, string> $names number => ground
     * @param array<string, array<string, array{type: ?int, trees: bool}>> $rules
     * @return array<int, array<int, true>> number => numbers of the grounds it blends with
     */
    private function blendingPairs(array $names, array $rules, string $background, bool $shades): array
    {
        $rims = array_map('intval', $this->db->fetchAllKeyValue('SELECT id, COALESCE(rim_type_id, 0) FROM biome_types'));
        $types = array_filter(array_map(
            static fn (string $name): ?int => $rules['ground'][$name]['type'] ?? ($name === $background ? $rules['background'][$name]['type'] ?? null : null),
            $names
        ));
        $pairs = [];
        foreach ($types as $one => $type) {
            foreach ($types as $other => $otherType) {
                $isLimit = $type !== $otherType && $rims[$type] !== $otherType && $rims[$otherType] !== $type;
                $isShade = $shades && $one !== $other && !str_starts_with($names[$one], self::CLIFF_GROUND) && !str_starts_with($names[$other], self::CLIFF_GROUND);
                if ($isLimit || $isShade) {
                    $pairs[$one][$other] = true;
                }
            }
        }

        return $pairs;
    }

    /**
     * Cells left alone: under water or lava, a cliff, or a turned tile.
     *
     * @param array<string, array<string, array{type: ?int, trees: bool}>> $rules
     * @return array<string, true> by "x,y"
     */
    private function sharpCells(string $plan, array $rules): array
    {
        $liquids = array_keys(array_filter($rules['element'], static fn (array $rule): bool => $rule['type'] !== null));
        $cells = $this->db->fetchFirstColumn(
            "SELECT CONCAT(c.x, ',', c.y) FROM map_elements e JOIN coords c ON c.id = e.coords_id WHERE c.plan = ? AND c.z = 0 AND e.name IN (?)
             UNION SELECT CONCAT(ec.x, ',', ec.y) FROM entity_cells ec JOIN players p ON p.id = ec.player_id
                 WHERE ec.plan = ? AND ec.z = 0 AND p.player_type = 'building' AND p.race LIKE ?
             UNION SELECT CONCAT(c.x, ',', c.y) FROM map_tiles t JOIN coords c ON c.id = t.coords_id WHERE c.plan = ? AND c.z = 0 AND t.rotation <> 0",
            [$plan, $liquids ?: [''], $plan, self::CLIFFS, $plan],
            [1 => ArrayParameterType::STRING]
        );

        return array_fill_keys($cells, true);
    }
}
