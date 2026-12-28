<?php

namespace App\Service\Map;

use App\Factory\EntityManagerFactory;
use Doctrine\DBAL\Connection;

/**
 * The way up: the nearest passage of the level that leads to the level
 * above, a `tp` trigger whose destination is one level higher on the same
 * plan. A passage that leads down (a secret temple's stairs) never shows.
 * Distance and direction as one walks: eight neighbours, the larger gap.
 */
final class CompassService
{
    /** Counter-clockwise from the east, a step of 45° each; north is +y */
    private const DIRECTIONS = ['à l\'est', 'au nord-est', 'au nord', 'au nord-ouest', 'à l\'ouest', 'au sud-ouest', 'au sud', 'au sud-est'];

    public function __construct(private ?Connection $db = null)
    {
    }

    /**
     * @param object $coords x, y, z, plan
     * @return array{distance: int, direction: string}|null null: no way up on this level
     */
    public function nearestWayUp(object $coords): ?array
    {
        [$x, $y, $z, $plan] = [(int) $coords->x, (int) $coords->y, (int) $coords->z, (string) $coords->plan];
        $best = null;
        foreach ($this->db()->fetchAllNumeric(
            "SELECT c.x, c.y, t.params FROM map_triggers t INNER JOIN coords c ON c.id = t.coords_id
              WHERE t.name = 'tp' AND c.plan = ? AND c.z = ?",
            [$plan, $z]
        ) as [$tx, $ty, $params]) {
            // "x,y,z,plan[,condition]": up one level, on this plan
            $to = explode(',', (string) $params, 5);
            if (!is_numeric($to[2] ?? null) || (int) $to[2] !== $z + 1 || !in_array($to[3] ?? '', [$plan, 'plan'], true)) {
                continue;
            }
            $distance = max(abs((int) $tx - $x), abs((int) $ty - $y));
            if ($best === null || $distance < $best[0]) {
                $best = [$distance, (int) $tx - $x, (int) $ty - $y];
            }
        }
        if ($best === null) {
            return null;
        }
        [$distance, $dx, $dy] = $best;

        return ['distance' => $distance, 'direction' => $distance === 0 ? 'ici' : self::direction($dx, $dy)];
    }

    /** "au nord-est", "à l'ouest": which way a cell lies, from its offset */
    public static function direction(int $dx, int $dy): string
    {
        return self::DIRECTIONS[((int) round(atan2($dy, $dx) / (M_PI / 4)) + 8) % 8];
    }

    /** The cell sheet's line, or null when the cell's biome shows no compass or the level has no way up */
    public function line(object $coords): ?string
    {
        if (!(new BiomeRulesService($this->db()))->compass($coords)) {
            return null;
        }
        $way = $this->nearestWayUp($coords);
        if ($way === null) {
            return null;
        }

        return $way['distance'] === 0
            ? 'Un passage monte d\'ici.'
            : 'Passage vers le haut le plus proche : ' . $way['distance'] . ' case' . ($way['distance'] > 1 ? 's' : '') . ' ' . $way['direction'] . '.';
    }

    private function db(): Connection
    {
        return $this->db ??= EntityManagerFactory::getEntityManager()->getConnection();
    }
}
