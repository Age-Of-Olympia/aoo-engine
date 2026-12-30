<?php

namespace App\Service\Map;

use App\Factory\EntityManagerFactory;
use App\Module\Module;
use App\Module\Modules;
use App\Service\PlantsService;
use App\Service\TerrainTransitionService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * The nightly growth of biomes (biome_populations).
 *
 * Each free cell of the biome, on the population's levels, gets a chance
 * of 1 in `chance`, until the biome holds `density` of that type per 100
 * uncovered cells with ground, players' plantings included. A free cell has
 * ground, and no plant, element, road or other entity on it. Where the
 * surface has no tile, the plan's background image is the ground.
 *
 * Where biomes overlap, only the topmost one that sets the growth of that
 * level (populations there, or "nothing grows") grows and counts. On a
 * level where a biome's type names another one (a cavern under a forest),
 * what is set on that type (biome_type_populations) comes first.
 *
 * The monsters of a biome live in the same table: they follow the same
 * ground and overlap rules, each family on its own (MonsterSpawn).
 */
final class BiomeGrowthService
{
    /** Any level, where a level range has no limit */
    private const LOWEST_LEVEL = -2147483648;
    private const HIGHEST_LEVEL = 2147483647;

    /** A density counts plants per this many cells with ground */
    private const DENSITY_CELLS = 100;

    private Connection $db;

    /** @var callable(int): int a die with that many sides */
    private $roll;

    /** @var array{positions: array<int, string>, tiles: array<string, string|list<int>>}|null ground terrains, read once */
    private ?array $terrains = null;

    public function __construct(?Connection $db = null, ?callable $roll = null)
    {
        $this->db = $db ?? EntityManagerFactory::getEntityManager()->getConnection();
        $this->roll = $roll ?? static fn (int $sides): int => random_int(1, max(1, $sides));
    }

    /** @return list<int> the coords ids where something grew */
    public function growNight(): array
    {
        if (!Modules::used(Module::BiomesGrowth)) {
            return [];
        }

        $grown = [];
        foreach ($this->populationsOf(monsters: false) as $population) {
            // Only where the module is on: everywhere, or on the biome's plan
            if (!Modules::on(Module::BiomesGrowth, null, (string) $population['plan'])) {
                continue;
            }
            foreach ($this->drawCells($population) as $coordsId) {
                PlantsService::sprout((string) $population['race'], 'plants', $coordsId);
                $grown[] = $coordsId;
            }
        }

        return $grown;
    }

    /**
     * The free cells where that population gains one tonight: each has its
     * chance, until the biome holds its density.
     *
     * @param array<string, mixed> $population a row of populationsOf()
     * @param list<int> $except coords ids left out
     * @param int $group how many appear together, on the closest free cells
     * @return list<int>
     */
    public function drawCells(array $population, array $except = [], int $group = 1): array
    {
        $ground = $this->groundCells($population);
        $room = self::capOf($population, count($ground)) - $this->count($population);
        if ($room <= 0) {
            return [];
        }

        $cells = array_diff(array_keys(array_filter($ground)), $except);
        shuffle($cells);
        $drawn = [];
        foreach ($cells as $coordsId) {
            if (count($drawn) >= $room) {
                break;
            }
            if (!in_array($coordsId, $drawn, true) && ($this->roll)((int) $population['chance']) === 1) {
                array_push($drawn, ...array_slice(
                    $group > 1 ? $this->closest($coordsId, array_diff($cells, $drawn), $group) : [$coordsId],
                    0,
                    $room - count($drawn)
                ));
            }
        }

        return $drawn;
    }

    /**
     * @param array<int> $cells coords ids
     * @return list<int> the cell first, then the $count - 1 closest to it
     */
    private function closest(int $coordsId, array $cells, int $count): array
    {
        return array_map('intval', $this->db->fetchFirstColumn(
            'SELECT c.id FROM coords c JOIN coords o ON o.id = ? WHERE c.id IN (?) AND c.z = o.z
             ORDER BY GREATEST(ABS(c.x - o.x), ABS(c.y - o.y)), c.id LIMIT ' . $count,
            [$coordsId, array_values($cells)],
            [1 => ArrayParameterType::INTEGER]
        ));
    }

    /**
     * What is set to live in the biomes, plants or monsters.
     *
     * @return list<array<string, mixed>> biome_id, level_type_id, chance, density, z_min, z_max, race, plan, monsters
     */
    public function populationsOf(bool $monsters): array
    {
        $family = ($monsters ? '' : 'NOT ') . self::isMonsterSql('r.id');

        return array_map(static fn (array $row): array => $row + ['monsters' => $monsters], $this->db->fetchAllAssociative(
            'SELECT bp.biome_id, NULL AS level_type_id, bp.chance, bp.density, bp.z_min, bp.z_max, r.name AS race, pl.slug AS plan
             FROM biome_populations bp JOIN races r ON r.id = bp.race_id
             JOIN biomes pb ON pb.id = bp.biome_id JOIN plans pl ON pl.id = pb.plan_id
             WHERE ' . $family . '
             UNION ALL
             SELECT b.id, l.level_type_id, tp.chance, tp.density, COALESCE(l.z_min, ?), COALESCE(l.z_max, ?), r.name, pl.slug
             FROM biome_levels l
             JOIN biomes b ON b.biome_type_id = l.biome_type_id
             JOIN plans pl ON pl.id = b.plan_id
             JOIN biome_type_populations tp ON tp.biome_type_id = l.level_type_id
             JOIN races r ON r.id = tp.race_id
             WHERE ' . $family,
            [self::LOWEST_LEVEL, self::HIGHEST_LEVEL]
        ));
    }

    /** SQL condition: that race is a monster's. */
    private static function isMonsterSql(string $raceId): string
    {
        return "EXISTS (SELECT 1 FROM monster_types mt WHERE mt.race_id = {$raceId})";
    }

    /**
     * How many of that type the biome holds at most, with today's ground.
     *
     * @param array<string, mixed> $population biome_id, density, z_min, z_max, level_type_id when set on the type of a level
     */
    public function cap(array $population): int
    {
        return self::capOf($population, count($this->groundCells($population)));
    }

    /** @param array<string, mixed> $population */
    private static function capOf(array $population, int $groundCells): int
    {
        return (int) floor((float) $population['density'] * $groundCells / self::DENSITY_CELLS);
    }

    /**
     * SQL condition: the biome b decides what grows on its cell bc at level
     * c.z — it holds there, lets things grow, and no biome above it sets
     * that level. What its own level type sets comes before what it sets.
     */
    private static function decidesGrowthSql(bool $onLevelType, bool $monsters): string
    {
        // "Nothing grows" speaks of plants; monsters and plants do not stop each other
        $family = ($monsters ? '' : 'NOT ') . self::isMonsterSql('op.race_id');
        $barren = static fn (string $biome): string => $monsters ? '0 = 1' : $biome . '.nothing_grows = 1';

        return ($onLevelType ? '' : 'NOT (' . $barren('b') . ') AND NOT ' . self::levelTypeGrowsSql('b', $monsters) . ' AND ') . BiomeCellService::onLevelSql('b', 'c.z') . ' AND NOT EXISTS (
            SELECT 1 FROM biome_cells o JOIN biomes ob ON ob.id = o.biome_id
            WHERE o.plan_id = bc.plan_id AND o.x = bc.x AND o.y = bc.y AND ' . BiomeCellService::aboveSql('ob', 'b') . ' AND ' . BiomeCellService::onLevelSql('ob', 'c.z') . '
              AND (' . $barren('ob') . ' OR ' . self::levelTypeGrowsSql('ob', $monsters) . ' OR EXISTS (
                  SELECT 1 FROM biome_populations op WHERE op.biome_id = ob.id AND ' . $family . ' AND c.z BETWEEN op.z_min AND op.z_max)))';
    }

    /** SQL condition: something is set to grow on the type found at level c.z under that biome. */
    private static function levelTypeGrowsSql(string $biome, bool $monsters): string
    {
        $family = ($monsters ? '' : 'NOT ') . self::isMonsterSql('tp.race_id');

        return "EXISTS (SELECT 1 FROM biome_levels gl JOIN biome_type_populations tp ON tp.biome_type_id = gl.level_type_id
                 WHERE gl.biome_type_id = {$biome}.biome_type_id AND " . BiomeCellService::onLevelSql('gl', 'c.z') . ' AND ' . $family . ')';
    }

    /** @param array<string, mixed> $population */
    private function count(array $population): int
    {
        // A monster counts for the biome it was born in: luring it out makes no room for another
        if (!empty($population['monsters'])) {
            return (int) $this->db->fetchOne(
                'SELECT COUNT(*) FROM monsters m JOIN players p ON p.id = m.player_id WHERE m.biome_id = ? AND p.race = ? AND p.coords_id IS NOT NULL',
                [$population['biome_id'], $population['race']]
            );
        }

        return (int) $this->db->fetchOne(
            'SELECT COUNT(*) FROM players p
             JOIN coords c ON c.id = p.coords_id
             JOIN plans pl ON pl.slug = c.plan
             JOIN biome_cells bc ON bc.plan_id = pl.id AND bc.x = c.x AND bc.y = c.y
             JOIN biomes b ON b.id = bc.biome_id
             WHERE bc.biome_id = ? AND p.race = ? AND c.z BETWEEN ? AND ? AND ' . self::decidesGrowthSql(isset($population['level_type_id']), !empty($population['monsters'])),
            [$population['biome_id'], $population['race'], $population['z_min'], $population['z_max']]
        );
    }

    /**
     * The cells with ground whose growth the biome decides, on the population's levels, except under a
     * road or a building: they set the cap, the free ones get the rolls.
     * A type with a ground palette counts only the cells whose ground belongs to it; on a level where the
     * biome's type names another one, the palette is that other type's.
     *
     * @param array<string, mixed> $population
     * @return array<int, bool> coords id => free
     */
    private function groundCells(array $population): array
    {
        $typeIds = isset($population['level_type_id']) ? [$population['level_type_id']] : $this->db->fetchFirstColumn(
            'SELECT biome_type_id FROM biomes WHERE id = ?
             UNION SELECT l.level_type_id FROM biome_levels l JOIN biomes b ON b.biome_type_id = l.biome_type_id WHERE b.id = ?',
            [$population['biome_id'], $population['biome_id']]
        );
        $cells = [];
        foreach ($typeIds as $typeId) {
            $cells += $this->groundCellsOfType($population, (int) $typeId);
        }

        return $cells;
    }

    /**
     * Those of the levels where the biome is of that type.
     *
     * @param array<string, mixed> $population
     * @return array<int, bool> coords id => free
     */
    private function groundCellsOfType(array $population, int $typeId): array
    {
        $tiles = $this->acceptedTiles($typeId);
        if ($tiles === []) {
            return [];
        }

        $background = pathinfo((string) $this->db->fetchOne(
            'SELECT pl.bg FROM plans pl JOIN biomes b ON b.plan_id = pl.id WHERE b.id = ?',
            [$population['biome_id']]
        ), PATHINFO_FILENAME);
        $onBackground = $background !== '' && ($tiles === null || in_array($background, $tiles, true));
        $params = [$population['biome_id'], $population['z_min'], $population['z_max'], $typeId];

        return array_map('boolval', $this->db->fetchAllKeyValue(
            'SELECT c.id, NOT EXISTS (SELECT 1 FROM entity_cells ec WHERE ec.coords_id = c.id)
                 AND ' . PlantsService::freeSoilSql('c.id') . '
             FROM biome_cells bc
             JOIN plans pl ON pl.id = bc.plan_id
             JOIN coords c ON c.plan = pl.slug AND c.x = bc.x AND c.y = bc.y
             JOIN biomes b ON b.id = bc.biome_id
             WHERE bc.biome_id = ? AND c.z BETWEEN ? AND ? AND ' . self::decidesGrowthSql(isset($population['level_type_id']), !empty($population['monsters'])) . '
               AND COALESCE((SELECT l.level_type_id FROM biome_levels l WHERE l.biome_type_id = b.biome_type_id
                              AND ' . BiomeCellService::onLevelSql('l', 'c.z') . ' LIMIT 1), b.biome_type_id) = ?
               AND NOT EXISTS (SELECT 1 FROM entity_cells cov JOIN players cp ON cp.id = cov.player_id
                                WHERE cov.coords_id = c.id AND cp.player_type IN (\'route\', \'building\'))
               AND (EXISTS (SELECT 1 FROM map_tiles t WHERE t.coords_id = c.id AND t.foreground = 0'
                . ($tiles === null ? '' : ' AND t.name IN (?)') . ')'
                . ($onBackground ? ' OR (c.z = 0 AND NOT EXISTS (SELECT 1 FROM map_tiles bt WHERE bt.coords_id = c.id AND bt.foreground = 0)
                    AND NOT EXISTS (SELECT 1 FROM map_elements be WHERE be.coords_id = c.id))' : '') . ')',
            $tiles === null ? $params : [...$params, $tiles],
            $tiles === null ? [] : [count($params) => ArrayParameterType::STRING]
        ));
    }

    /**
     * The ground tiles the type's palette accepts: a terrain's own tiles, and
     * the transitions whose corners all belong to the palette.
     *
     * @return list<string>|null null: no palette, any ground
     */
    private function acceptedTiles(int $typeId): ?array
    {
        $palette = $this->db->fetchFirstColumn(
            'SELECT terrain FROM biome_type_grounds WHERE biome_type_id = ?',
            [$typeId]
        );
        if ($palette === []) {
            return null;
        }

        $this->terrains ??= $this->terrainTiles();
        $accepted = [];
        foreach ($this->terrains['tiles'] as $name => $terrain) {
            $corners = is_string($terrain)
                ? [$terrain]
                // wang values are positions in terrain_colors, 0 for an unused corner
                : array_map(fn (int $position): string => $this->terrains['positions'][$position] ?? '', array_filter($terrain));
            if ($corners !== [] && array_diff($corners, $palette) === []) {
                $accepted[] = (string) $name;
            }
        }

        return $accepted;
    }

    /** @return array{positions: array<int, string>, tiles: array<string, string|list<int>>} */
    private function terrainTiles(): array
    {
        $layer = TerrainTransitionService::GROUND_LAYER;
        $tiles = [];
        foreach ($this->db->fetchAllAssociative('SELECT name, color, wang_id FROM terrain_tiles WHERE layer = ?', [$layer]) as $row) {
            $tiles[(string) $row['name']] = $row['wang_id'] !== null
                ? array_map('intval', explode(',', (string) $row['wang_id']))
                : (string) $row['color'];
        }

        return [
            'positions' => array_map('strval', $this->db->fetchAllKeyValue('SELECT position, name FROM terrain_colors WHERE layer = ?', [$layer])),
            'tiles' => $tiles,
        ];
    }
}
