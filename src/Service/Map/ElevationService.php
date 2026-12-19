<?php

namespace App\Service\Map;

use App\Factory\EntityManagerFactory;
use Doctrine\DBAL\Connection;

/**
 * Where an `elevate` trigger lifts a player: onto a level above, on a floor
 * cell picked at random among the furthest from the trigger's own (x, y)
 * that the player's walk reaches. Distances as one walks: eight
 * neighbours, the larger gap.
 */
final class ElevationService
{
    public function __construct(private ?Connection $db = null)
    {
    }

    /**
     * @param object $from x, y, plan: the trigger's cell
     * @return object{x: int, y: int, z: int, plan: string}|null null: no floor within reach on that level
     */
    public function landing(object $from, int $z, int $reach): ?object
    {
        [$fx, $fy, $plan] = [(int) $from->x, (int) $from->y, (string) $from->plan];
        $floor = $this->db()->fetchAllNumeric(
            'SELECT c.x, c.y FROM coords c INNER JOIN map_tiles t ON t.coords_id = c.id
             WHERE c.plan = ? AND c.z = ? AND GREATEST(ABS(c.x - ?), ABS(c.y - ?)) <= ?',
            [$plan, $z, $fx, $fy, max(0, $reach)]
        );
        if ($floor === []) {
            return null;
        }
        $walk = fn (array $c): int => max(abs((int) $c[0] - $fx), abs((int) $c[1] - $fy));
        $far = max(array_map($walk, $floor));
        $furthest = array_values(array_filter($floor, fn (array $c): bool => $walk($c) >= $far - 1));
        [$x, $y] = $furthest[array_rand($furthest)];

        return (object) ['x' => (int) $x, 'y' => (int) $y, 'z' => $z, 'plan' => $plan];
    }

    private function db(): Connection
    {
        return $this->db ??= EntityManagerFactory::getEntityManager()->getConnection();
    }
}
