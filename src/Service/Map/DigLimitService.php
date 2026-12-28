<?php

namespace App\Service\Map;

use App\Factory\EntityManagerFactory;
use App\Module\Module;
use App\Module\Modules;
use Doctrine\DBAL\Connection;

/**
 * How much players may dig. Two limits, each optional:
 *  - local, on the material: the most dug cells in the square centred on
 *    the cell, so an area does not end up full of holes. Each cell of a
 *    wall a player built in the square raises it by the material's wall
 *    bonus: walls shore up the ground, so players can dig rooms;
 *  - share, on the biome type: the most dug cells of a drawn biome on a
 *    level, as a percentage of its cells.
 * Counted: an open cell (a floor, no material) a player dug, or one drawn
 * as a gallery in Tiled, carved in the material: at least GALLERY_WALLS of
 * its four neighbours full. A wide drawn cave counts only along its edge.
 * A cell an admin fills again with a material, or empties of its floor,
 * counts no more.
 */
final class DigLimitService
{
    private const REFUSAL = 'Le sol est trop instable pour creuser ici.';

    /** Full neighbours that make a drawn open cell a gallery */
    public const GALLERY_WALLS = 2;

    private Connection $db;

    public function __construct(?Connection $db = null)
    {
        $this->db = $db ?? EntityManagerFactory::getEntityManager()->getConnection();
    }

    /**
     * Why digging this cell would pass a limit; null when it would not, or
     * while the module is off.
     *
     * @param object $cell x, y, z, plan
     */
    public function refusal(object $cell): ?string
    {
        if (!Modules::on(Module::DigLimits, null, (string) $cell->plan)) {
            return null;
        }
        $material = (new MaterialService($this->db))->at($cell);
        $refusal = $material['dig_limit_refusal'] ?: self::REFUSAL;

        $half = intdiv($material['dig_square'], 2);
        if ($material['dig_local_max'] !== null
            && $this->openAround($cell, $half) >= $material['dig_local_max'] + $material['dig_wall_bonus'] * $this->wallsAround($cell, $half)) {
            return $refusal;
        }
        $share = (new BiomeRulesService($this->db))->digShareAt($cell);
        if ($share !== null && $this->openIn($share['biome'], $cell) + 1 > intdiv($this->cellsOf($share['biome']) * $share['percent'], 100)) {
            return $refusal;
        }

        return null;
    }

    /** Remember a cell a player dug */
    public function record(int $coordsId, ?int $playerId): void
    {
        $this->db->executeStatement(
            'INSERT INTO dug_cells (coords_id, player_id, dug_at) VALUES (?, ?, NOW())
             ON DUPLICATE KEY UPDATE player_id = VALUES(player_id), dug_at = VALUES(dug_at)',
            [$coordsId, $playerId]
        );
    }

    /**
     * The counted cells of a drawn biome, by level, highest first: what its
     * share limit compares with.
     *
     * @return array<int, int> z => counted cells
     */
    public function countedByLevel(int $biomeId, string $plan): array
    {
        $cells = $this->cellsListOf($biomeId);
        if ($cells === []) {
            return [];
        }
        $levels = $this->db->fetchFirstColumn(
            'SELECT DISTINCT c.z FROM coords c JOIN map_tiles t ON t.coords_id = c.id
             JOIN biomes b ON b.id = ?
             JOIN biome_cells bc ON bc.plan_id = b.plan_id AND bc.x = c.x AND bc.y = c.y AND bc.biome_id = b.id
             WHERE c.plan = ? ORDER BY c.z DESC',
            [$biomeId, $plan]
        );
        $counted = [];
        foreach ($levels as $z) {
            $n = count($this->counted($plan, (int) $z, $cells));
            if ($n > 0) {
                $counted[(int) $z] = $n;
            }
        }

        return $counted;
    }

    /**
     * Where a level of a map already passes a limit with what it opens:
     * one line per material and per drawn biome, for the map maker. Built
     * walls are left out: they come later, from players.
     *
     * @return list<string>
     */
    public function breaches(string $plan, int $z): array
    {
        if (!Modules::on(Module::DigLimits, null, $plan)) {
            return [];
        }
        $open = array_map(static fn (array $c): array => [(int) $c[0], (int) $c[1]], $this->db->fetchAllNumeric(
            'SELECT c.x, c.y FROM coords c JOIN map_tiles t ON t.coords_id = c.id
             WHERE c.plan = ? AND c.z = ? AND NOT EXISTS (SELECT 1 FROM map_materials m WHERE m.coords_id = c.id)',
            [$plan, $z]
        ));
        $counted = $this->counted($plan, $z, $open);
        if ($counted === []) {
            return [];
        }
        $cells = array_map(static fn (string $key): array => array_map('intval', explode(',', $key)), array_keys($counted));
        [$xs, $ys] = [array_column($cells, 0), array_column($cells, 1)];
        $materials = new MaterialService($this->db);
        $codes = $materials->codesIn($plan, $z, ['xMin' => min($xs) - 1, 'xMax' => max($xs) + 1, 'yMin' => min($ys) - 1, 'yMax' => max($ys) + 1]);
        $catalog = $materials->all();

        // Local: the square around a counted cell holds more than its material allows
        $local = [];
        foreach ($cells as [$x, $y]) {
            // An open cell keeps no painted material: the rock around it says which
            $code = $codes[$x . ',' . $y] ?? $codes[($x + 1) . ',' . $y] ?? $codes[($x - 1) . ',' . $y] ?? $codes[$x . ',' . ($y + 1)] ?? $codes[$x . ',' . ($y - 1)] ?? '';
            $material = $catalog[$code] ?? null;
            if ($material === null || $material['dig_local_max'] === null) {
                continue;
            }
            $half = intdiv($material['dig_square'], 2);
            $around = 0;
            for ($i = $x - $half; $i <= $x + $half; $i++) {
                for ($j = $y - $half; $j <= $y + $half; $j++) {
                    $around += isset($counted[$i . ',' . $j]) ? 1 : 0;
                }
            }
            if ($around > $material['dig_local_max']) {
                $local[$material['code']] ??= ['material' => $material, 'cells' => 0, 'first' => $x . ',' . $y];
                $local[$material['code']]['cells']++;
            }
        }
        $lines = [];
        foreach ($local as ['material' => $material, 'cells' => $n, 'first' => $first]) {
            $lines[] = 'z ' . $z . ' : trop de galeries dans ' . mb_strtolower($material['label']) . ' autour de ' . $n . ($n > 1 ? ' cases' : ' case') . ', par exemple en ' . $first
                . ' (au plus ' . $material['dig_local_max'] . ' par carré de ' . $material['dig_square'] . ' × ' . $material['dig_square'] . ').';
        }

        // Share: the drawn biomes past their part, each looked at once
        $rules = new BiomeRulesService($this->db);
        $seen = [];
        foreach ($cells as [$x, $y]) {
            $share = $rules->digShareAt((object) ['plan' => $plan, 'z' => $z, 'x' => $x, 'y' => $y]);
            if ($share === null || isset($seen[$share['biome']])) {
                continue;
            }
            $seen[$share['biome']] = true;
            $biomeCells = $this->cellsListOf($share['biome']);
            $n = count(array_intersect_key($counted, array_flip(array_map(static fn (array $c): string => $c[0] . ',' . $c[1], $biomeCells))));
            $allowed = intdiv(count($biomeCells) * $share['percent'], 100);
            if ($n > $allowed) {
                $lines[] = 'z ' . $z . ' : le biome ' . $this->db->fetchOne('SELECT name FROM biomes WHERE id = ?', [$share['biome']])
                    . ' a ' . $n . ' galeries, pour ' . $allowed . ' permises (' . $share['percent'] . ' % de ses cases).';
            }
        }

        return $lines;
    }

    private function openAround(object $cell, int $half): int
    {
        $square = [];
        for ($x = (int) $cell->x - $half; $x <= (int) $cell->x + $half; $x++) {
            for ($y = (int) $cell->y - $half; $y <= (int) $cell->y + $half; $y++) {
                $square[] = [$x, $y];
            }
        }

        return count($this->counted((string) $cell->plan, (int) $cell->z, $square));
    }

    /**
     * The counted cells among these: open, and dug by a player or carved
     * as a gallery.
     *
     * @param list<array{int, int}> $cells [x, y]
     * @return array<string, true> keyed "x,y"
     */
    public function counted(string $plan, int $z, array $cells): array
    {
        if ($cells === []) {
            return [];
        }
        $wanted = [];
        foreach ($cells as [$x, $y]) {
            $wanted[$x . ',' . $y] = true;
        }
        [$xs, $ys] = [array_column($cells, 0), array_column($cells, 1)];
        $box = [$plan, $z, min($xs), max($xs), min($ys), max($ys)];
        $inBox = 'c.plan = ? AND c.z = ? AND c.x BETWEEN ? AND ? AND c.y BETWEEN ? AND ?';

        $open = [];
        foreach ($this->db->fetchAllNumeric(
            'SELECT c.x, c.y, EXISTS (SELECT 1 FROM dug_cells d WHERE d.coords_id = c.id)
             FROM coords c JOIN map_tiles t ON t.coords_id = c.id
             WHERE ' . $inBox . ' AND NOT EXISTS (SELECT 1 FROM map_materials m WHERE m.coords_id = c.id)',
            $box
        ) as [$x, $y, $dug]) {
            if (isset($wanted[$x . ',' . $y])) {
                $open[$x . ',' . $y] = [(int) $x, (int) $y, (bool) $dug];
            }
        }

        // Drawn cells: their neighbours tell a gallery from a cave
        $neighbours = [];
        foreach ($open as [$x, $y, $dug]) {
            if (!$dug) {
                array_push($neighbours, [$x + 1, $y], [$x - 1, $y], [$x, $y + 1], [$x, $y - 1]);
            }
        }
        $full = (new SolidGroundService($this->db))->fullAmong($plan, $z, $neighbours);

        $counted = [];
        foreach ($open as $key => [$x, $y, $dug]) {
            $walls = count(array_filter([[$x + 1, $y], [$x - 1, $y], [$x, $y + 1], [$x, $y - 1]], static fn (array $n): bool => isset($full[$n[0] . ',' . $n[1]])));
            if ($dug || $walls >= self::GALLERY_WALLS) {
                $counted[$key] = true;
            }
        }

        return $counted;
    }

    /** Blocking cells of what players built: entity_decay holds only those, never Tiled or admin decor */
    private function wallsAround(object $cell, int $half): int
    {
        return (int) $this->db->fetchOne(
            "SELECT COUNT(*) FROM entity_cells ec JOIN entity_decay ed ON ed.player_id = ec.player_id
             WHERE ec.role = 'block' AND ec.plan = ? AND ec.z = ? AND ec.x BETWEEN ? AND ? AND ec.y BETWEEN ? AND ?",
            [(string) $cell->plan, (int) $cell->z, (int) $cell->x - $half, (int) $cell->x + $half, (int) $cell->y - $half, (int) $cell->y + $half]
        );
    }

    private function openIn(int $biomeId, object $cell): int
    {
        return count($this->counted((string) $cell->plan, (int) $cell->z, $this->cellsListOf($biomeId)));
    }

    /** @return list<array{int, int}> [x, y] */
    private function cellsListOf(int $biomeId): array
    {
        return array_map(static fn (array $c): array => [(int) $c[0], (int) $c[1]], $this->db->fetchAllNumeric('SELECT x, y FROM biome_cells WHERE biome_id = ?', [$biomeId]));
    }

    private function cellsOf(int $biomeId): int
    {
        return (int) $this->db->fetchOne('SELECT COUNT(*) FROM biome_cells WHERE biome_id = ?', [$biomeId]);
    }
}
