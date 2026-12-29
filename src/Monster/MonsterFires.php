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
    /** Cells around a monster where a fire can matter to it */
    private const LOOKED_AT = 20;

    private Connection $db;

    public function __construct(?Connection $db = null)
    {
        $this->db = $db ?? EntityManagerFactory::getEntityManager()->getConnection();
    }

    /** Does the player wear a fire, or stand within reach of one that burns? */
    public function isProtected(int $playerId, string $plan, int $z, int $x, int $y): bool
    {
        return $this->isWorn($playerId) || $this->isLit($plan, $z, $x, $y);
    }

    /** Is that cell within reach of a fire that burns? */
    public function isLit(string $plan, int $z, int $x, int $y): bool
    {
        return array_any($this->burning($plan, $z, $x, $y, $x, $y), static fn (array $fire): bool => Terrain::gap($fire['x'], $fire['y'], $x, $y) <= $fire['reach']);
    }

    /**
     * The fires this monster minds: those that burn around it, and the one its target wears.
     *
     * @return list<array{x: int, y: int, reach: int, worn: bool}>
     */
    public function mindedBy(Monster $monster): array
    {
        if (!$monster->fearsFire) {
            return [];
        }
        $hasTarget = $monster->state->hasTarget() && $monster->targetId !== null;
        [$x, $y] = $hasTarget ? [(int) $monster->lastX, (int) $monster->lastY] : [$monster->x, $monster->y];
        $fires = array_map(
            static fn (array $fire): array => $fire + ['worn' => false],
            $this->burning($monster->plan, $monster->z, $monster->x, $monster->y, $x, $y)
        );
        if ($hasTarget && $this->isWorn((int) $monster->targetId)) {
            $fires[] = ['x' => $x, 'y' => $y, 'reach' => 0, 'worn' => true];
        }

        return $fires;
    }

    /**
     * Does one of them protect its target?
     *
     * @param list<array{x: int, y: int, reach: int, worn: bool}> $fires
     */
    public static function hold(Monster $monster, array $fires): bool
    {
        return array_any($fires, static fn (array $fire): bool => Terrain::gap($fire['x'], $fire['y'], (int) $monster->lastX, (int) $monster->lastY) <= $fire['reach']);
    }

    /** What the player wears burns down each turn it alone holds a monster off. */
    public function burnDown(Monster $monster): void
    {
        if (!self::hold($monster, array_values(array_filter($this->mindedBy($monster), static fn (array $fire): bool => !$fire['worn'])))) {
            (new WearService())->arm((int) $monster->targetId, 'fire');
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

    /**
     * The fires around either cell. A construction site does not burn yet.
     *
     * @return list<array{x: int, y: int, reach: int}>
     */
    private function burning(string $plan, int $z, int $x, int $y, int $toX, int $toY): array
    {
        return array_map(
            static fn (array $row): array => ['x' => (int) $row['x'], 'y' => (int) $row['y'], 'reach' => (int) $row['reach']],
            $this->db->fetchAllAssociative(
                "SELECT c.x, c.y, f.reach FROM monster_fires f JOIN races r ON r.id = f.race_id
                    JOIN players p ON p.race = r.name AND p.player_type = 'building' JOIN coords c ON c.id = p.coords_id
                    LEFT JOIN construction_sites cs ON cs.player_id = p.id
                 WHERE cs.player_id IS NULL AND c.plan = ? AND c.z = ? AND c.x BETWEEN ? AND ? AND c.y BETWEEN ? AND ?",
                [$plan, $z, min($x, $toX) - self::LOOKED_AT, max($x, $toX) + self::LOOKED_AT, min($y, $toY) - self::LOOKED_AT, max($y, $toY) + self::LOOKED_AT]
            )
        );
    }
}
