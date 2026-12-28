<?php

namespace App\Cooking;

use App\Factory\EntityManagerFactory;
use Classes\View;
use Doctrine\DBAL\Connection;

/** The buildings one cooks at: a line of `cooking_places` per type, a finished building on the board per fire. */
final class CookingPlaces
{
    /** A fire that burns: placed, and no longer a construction site */
    private const FIRES = "FROM players p JOIN coords c ON c.id = p.coords_id
         JOIN races r ON r.name = p.race JOIN cooking_places cp ON cp.race_id = r.id
         LEFT JOIN construction_sites cs ON cs.player_id = p.id
         WHERE p.player_type = 'building' AND cs.player_id IS NULL";

    private Connection $db;

    public function __construct(?Connection $db = null)
    {
        $this->db = $db ?? EntityManagerFactory::getEntityManager()->getConnection();
    }

    /** @param object $coords x, y, z, plan */
    public function isWithinReach(int $fireId, object $coords): bool
    {
        $fire = $this->db->fetchAssociative('SELECT c.x, c.y, c.z, c.plan, cp.reach ' . self::FIRES . ' AND p.id = ?', [$fireId]);

        return $fire !== false && View::get_distance($coords, (object) $fire) <= (int) $fire['reach'];
    }

    /** Is that cell within reach of a fire that beasts fear? */
    public function keepBeastsFrom(string $plan, int $z, int $x, int $y): bool
    {
        return (bool) $this->db->fetchOne(
            'SELECT 1 ' . self::FIRES . ' AND cp.repels_beasts = 1 AND c.plan = ? AND c.z = ?
                AND c.x BETWEEN ? - cp.reach AND ? + cp.reach AND c.y BETWEEN ? - cp.reach AND ? + cp.reach LIMIT 1',
            [$plan, $z, $x, $x, $y, $y]
        );
    }

    /** Is that building laid even where the biome forbids building? */
    public function isBuiltInAnyBiome(string $type): bool
    {
        return (bool) $this->db->fetchOne('SELECT cp.any_biome FROM cooking_places cp JOIN races r ON r.id = cp.race_id WHERE r.name = ?', [$type]);
    }
}
