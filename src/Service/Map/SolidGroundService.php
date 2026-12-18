<?php

namespace App\Service\Map;

use App\Factory\EntityManagerFactory;
use App\Module\Module;
use App\Module\Modules;
use Doctrine\DBAL\Connection;

/**
 * A cell is full when a material is painted on it or, underground, when it
 * has no ground: one digs through it, and nothing else goes in — no shot,
 * no push, no construction. Any other ground, dug or painted, is open.
 *
 * Nothing is stored for a cell without ground: its biome or the plain rock
 * says what fills it (MaterialService).
 */
final class SolidGroundService
{
    /** Why nothing is built in a full cell */
    public const REFUSAL = 'Cette case est pleine : creusez-la d\'abord.';

    private Connection $db;

    public function __construct(?Connection $db = null)
    {
        $this->db = $db ?? EntityManagerFactory::getEntityManager()->getConnection();
    }

    /**
     * The cells that stop what comes their way; none while the module is off.
     *
     * @param list<array{int, int}> $cells [x, y]
     * @return array<string, true> keyed "x,y"
     */
    public function solidAmong(string $plan, int $z, array $cells): array
    {
        return Modules::on(Module::SolidGround, null, $plan) ? $this->fullAmong($plan, $z, $cells) : [];
    }

    /**
     * The cells still to dig.
     *
     * @param list<array{int, int}> $cells [x, y]
     * @return array<string, true> keyed "x,y"
     */
    public function fullAmong(string $plan, int $z, array $cells): array
    {
        if ($cells === []) {
            return [];
        }

        $solid = [];
        foreach ($cells as [$x, $y]) {
            $solid[$x . ',' . $y] = true;
        }
        [$xs, $ys] = [array_column($cells, 0), array_column($cells, 1)];
        $area = ['xMin' => min($xs), 'xMax' => max($xs), 'yMin' => min($ys), 'yMax' => max($ys)];
        $painted = (new MaterialService($this->db))->paintedIn($plan, $z, $area);
        if ($z >= 0) {
            return array_intersect_key($solid, $painted);
        }
        foreach ($this->db->fetchAllNumeric(
            'SELECT c.x, c.y FROM coords c JOIN map_tiles t ON t.coords_id = c.id
             WHERE c.plan = ? AND c.z = ? AND c.x BETWEEN ? AND ? AND c.y BETWEEN ? AND ?',
            [$plan, $z, $area['xMin'], $area['xMax'], $area['yMin'], $area['yMax']]
        ) as [$x, $y]) {
            if (!isset($painted[$x . ',' . $y])) {
                unset($solid[$x . ',' . $y]);
            }
        }

        return $solid;
    }

    /** Whether one has to dig the cell, the obstacle module on or off. */
    public function isFull(object $coords): bool
    {
        return $this->fullAmong((string) $coords->plan, (int) $coords->z, [[(int) $coords->x, (int) $coords->y]]) !== [];
    }

    /** @param object $coords x, y, z, plan */
    public function isSolid(object $coords): bool
    {
        return $this->solidAmong((string) $coords->plan, (int) $coords->z, [[(int) $coords->x, (int) $coords->y]]) !== [];
    }
}
