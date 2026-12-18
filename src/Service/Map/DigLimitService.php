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
 * A dug cell counts while it stays open: one an admin fills again with a
 * material, or empties of its floor, counts no more.
 */
final class DigLimitService
{
    private const REFUSAL = 'Le sol est trop instable pour creuser ici.';

    /** A dug cell still open: it has a floor and no material */
    private const OPEN = 'EXISTS (SELECT 1 FROM map_tiles t WHERE t.coords_id = d.coords_id)
        AND NOT EXISTS (SELECT 1 FROM map_materials m WHERE m.coords_id = d.coords_id)';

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
        if (!Modules::on(Module::DigLimits)) {
            return null;
        }
        $material = (new MaterialService($this->db))->at($cell);
        $refusal = $material['dig_limit_refusal'] ?: self::REFUSAL;

        $half = intdiv($material['dig_square'], 2);
        if ($material['dig_local_max'] !== null
            && $this->dugAround($cell, $half) >= $material['dig_local_max'] + $material['dig_wall_bonus'] * $this->wallsAround($cell, $half)) {
            return $refusal;
        }
        $share = (new BiomeRulesService($this->db))->digShareAt($cell);
        if ($share !== null && $this->dugIn($share['biome'], $cell) + 1 > intdiv($this->cellsOf($share['biome']) * $share['percent'], 100)) {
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
     * The cells players dug in each drawn biome, by level.
     *
     * @return array<int, array<int, int>> biome id => z => dug cells
     */
    public function dugByBiome(): array
    {
        $dug = [];
        foreach ($this->db->fetchAllAssociative(
            'SELECT bc.biome_id, c.z, COUNT(*) AS n
             FROM dug_cells d
             JOIN coords c ON c.id = d.coords_id
             JOIN plans p ON p.slug = c.plan
             JOIN biome_cells bc ON bc.plan_id = p.id AND bc.x = c.x AND bc.y = c.y
             WHERE ' . self::OPEN . '
             GROUP BY bc.biome_id, c.z ORDER BY c.z DESC'
        ) as $row) {
            $dug[(int) $row['biome_id']][(int) $row['z']] = (int) $row['n'];
        }

        return $dug;
    }

    private function dugAround(object $cell, int $half): int
    {
        return (int) $this->db->fetchOne(
            'SELECT COUNT(*) FROM dug_cells d JOIN coords c ON c.id = d.coords_id
             WHERE c.plan = ? AND c.z = ? AND c.x BETWEEN ? AND ? AND c.y BETWEEN ? AND ? AND ' . self::OPEN,
            [(string) $cell->plan, (int) $cell->z, (int) $cell->x - $half, (int) $cell->x + $half, (int) $cell->y - $half, (int) $cell->y + $half]
        );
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

    private function dugIn(int $biomeId, object $cell): int
    {
        return (int) $this->db->fetchOne(
            'SELECT COUNT(*) FROM dug_cells d
             JOIN coords c ON c.id = d.coords_id
             JOIN biome_cells bc ON bc.biome_id = ? AND bc.x = c.x AND bc.y = c.y
             JOIN plans p ON p.id = bc.plan_id AND p.slug = c.plan
             WHERE c.plan = ? AND c.z = ? AND ' . self::OPEN,
            [$biomeId, (string) $cell->plan, (int) $cell->z]
        );
    }

    private function cellsOf(int $biomeId): int
    {
        return (int) $this->db->fetchOne('SELECT COUNT(*) FROM biome_cells WHERE biome_id = ?', [$biomeId]);
    }
}
