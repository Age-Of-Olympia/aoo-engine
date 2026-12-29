<?php

namespace App\Monster;

use App\Factory\EntityManagerFactory;
use App\Service\ItemInstanceService;
use App\Service\WearService;
use Classes\Item;
use Doctrine\DBAL\Connection;

/** What keeps away the monsters that fear fire: the buildings and items listed in `monster_fires`. */
final class MonsterFires
{
    private Connection $db;

    public function __construct(?Connection $db = null)
    {
        $this->db = $db ?? EntityManagerFactory::getEntityManager()->getConnection();
    }

    /** Does the player wear a fire, or stand within reach of one that burns? */
    public function isProtected(int $playerId, string $plan, int $z, int $x, int $y): bool
    {
        return $this->isWorn($playerId) || $this->burnsNear($plan, $z, $x, $y);
    }

    /** What the player wears burns down each turn it alone holds a monster off. */
    public function burnDown(int $playerId, string $plan, int $z, int $x, int $y): void
    {
        if (!$this->burnsNear($plan, $z, $x, $y)) {
            (new WearService())->arm($playerId, 'fire');
        }
    }

    private function isWorn(int $playerId): bool
    {
        $fires = $this->db->fetchFirstColumn('SELECT item_id FROM monster_fires WHERE item_id IS NOT NULL');
        if ($fires === []) {
            return false;
        }
        $lit = array_filter(
            Item::get_equiped_list($playerId),
            static fn (object $item): bool => !isset($item->durability) || !ItemInstanceService::isBroken((int) $item->durability)
        );

        return array_intersect($fires, array_column($lit, 'id')) !== [];
    }

    /** A construction site does not burn yet. */
    private function burnsNear(string $plan, int $z, int $x, int $y): bool
    {
        return (bool) $this->db->fetchOne(
            "SELECT 1 FROM players p JOIN coords c ON c.id = p.coords_id
                JOIN races r ON r.name = p.race JOIN monster_fires f ON f.race_id = r.id
                LEFT JOIN construction_sites cs ON cs.player_id = p.id
             WHERE p.player_type = 'building' AND cs.player_id IS NULL AND c.plan = ? AND c.z = ?
                AND c.x BETWEEN ? - f.reach AND ? + f.reach AND c.y BETWEEN ? - f.reach AND ? + f.reach LIMIT 1",
            [$plan, $z, $x, $x, $y, $y]
        );
    }
}
