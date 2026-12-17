<?php

namespace App\Service\Map;

use App\Factory\EntityManagerFactory;
use App\Module\Module;
use App\Module\Modules;
use Doctrine\DBAL\Connection;

/**
 * Underground, a cell without ground is full: one digs through it, and
 * nothing else goes in — no shot, no push, no construction. Ground painted
 * there, by digging or in Tiled, opens the cell.
 *
 * Nothing is stored for a full cell: it is the absence of a ground tile.
 */
final class SolidGroundService
{
    /** What fills a cell */
    public const MATERIAL = 'La roche';

    /** Why nothing is built in a full cell */
    public const REFUSAL = 'Cette case est pleine : creusez-la d\'abord.';

    private Connection $db;

    public function __construct(?Connection $db = null)
    {
        $this->db = $db ?? EntityManagerFactory::getEntityManager()->getConnection();
    }

    /**
     * The full ones among these cells; none above ground or while the module is off.
     *
     * @param list<array{int, int}> $cells [x, y]
     * @return array<string, true> keyed "x,y"
     */
    public function solidAmong(string $plan, int $z, array $cells): array
    {
        if ($z >= 0 || $cells === [] || !Modules::on(Module::SolidGround)) {
            return [];
        }

        $solid = [];
        foreach ($cells as [$x, $y]) {
            $solid[$x . ',' . $y] = true;
        }
        $xs = array_column($cells, 0);
        $ys = array_column($cells, 1);
        foreach ($this->db->fetchAllNumeric(
            'SELECT c.x, c.y FROM coords c JOIN map_tiles t ON t.coords_id = c.id
             WHERE c.plan = ? AND c.z = ? AND c.x BETWEEN ? AND ? AND c.y BETWEEN ? AND ?',
            [$plan, $z, min($xs), max($xs), min($ys), max($ys)]
        ) as [$x, $y]) {
            unset($solid[$x . ',' . $y]);
        }

        return $solid;
    }

    /** @param object $coords x, y, z, plan */
    public function isSolid(object $coords): bool
    {
        return $this->solidAmong((string) $coords->plan, (int) $coords->z, [[(int) $coords->x, (int) $coords->y]]) !== [];
    }
}
