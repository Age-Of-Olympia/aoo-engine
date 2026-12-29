<?php

namespace App\Monster;

use App\Factory\EntityManagerFactory;
use App\Service\BuildingService;
use App\Service\ContainerService;
use App\Service\Decay\StructureDecayService;
use App\Service\GroundLootService;
use App\Service\ItemStackService;
use App\Service\Map\TileOccupancyService;
use Classes\Log;
use Classes\Player;
use Classes\View;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use RuntimeException;

/**
 * What a dead monster leaves: a structure that keeps its loot. Whoever stands
 * within reach butchers it; empty, it goes, and left alone it decays.
 */
final class Carcasses
{
    /** Its own cell or the one next to it */
    private const REACH = 1;

    /** Cells looked at around the death cell when it is taken */
    private const ROOM = 2;

    private Connection $db;

    public function __construct(?Connection $db = null)
    {
        $this->db = $db ?? EntityManagerFactory::getEntityManager()->getConnection();
    }

    /** @return ?string the structure type, null when the loot of that monster falls on the ground */
    public function typeLeftBy(string $race): ?string
    {
        $type = $this->db->fetchOne('SELECT t.carcass FROM monster_types t JOIN races r ON r.id = t.race_id WHERE r.name = ?', [$race]);

        return is_string($type) ? $type : null;
    }

    /** Is that structure type one that some monster leaves? */
    public function isType(string $race): bool
    {
        return $this->db->fetchOne('SELECT 1 FROM monster_types WHERE carcass = ? LIMIT 1', [$race]) !== false;
    }

    /**
     * On the cell where the monster died, or beside it when a plant or someone
     * else holds that one.
     *
     * @param object $deathCell x, y, z, plan
     * @param list<array{item_id: int, name: string, label: string, n: int}> $stacks
     * @param ?object $killer the cell of whoever butchers it: among the free cells, the closest to them
     * @return ?object the cell of the carcass, null when no cell takes it: the loot is on the ground
     */
    public function leave(string $type, string $monster, object $deathCell, array $stacks, ?object $killer = null): ?object
    {
        if ($stacks === []) {
            return null;
        }
        foreach ([$deathCell, ...$this->cellsBeside($deathCell, $killer ?? $deathCell)] as $cell) {
            try {
                // Over scenery: no biome forbids dying there
                $id = (new BuildingService())->place($type, $cell, name: 'Carcasse (' . $monster . ')', overScenery: true);
            } catch (InvalidArgumentException) {
                continue;
            }
            foreach ($stacks as $stack) {
                (new ItemStackService($this->db))->put($id, $stack['item_id'], $stack['n']);
            }
            (new StructureDecayService())->enrol($id);

            return $cell;
        }

        $coordsId = (int) View::get_coords_id($deathCell);
        foreach ($stacks as $stack) {
            GroundLootService::putOnGround($stack['item_id'], $coordsId, $stack['n']);
        }

        return null;
    }

    /** @return list<object> x, y, z, plan, the closest to the second cell first */
    private function cellsBeside(object $cell, object $closeTo): array
    {
        $open = (new TileOccupancyService($this->db))->openGroundAround((string) $cell->plan, (int) $cell->z, (int) $cell->x, (int) $cell->y, self::ROOM, 0);
        $cells = array_map(static function (string $xy) use ($cell): object {
            [$x, $y] = explode(',', $xy);

            return (object) ['x' => (int) $x, 'y' => (int) $y, 'z' => (int) $cell->z, 'plan' => (string) $cell->plan];
        }, array_keys($open));
        usort($cells, static fn (object $a, object $b): int => [View::get_distance($closeTo, $a), View::get_distance($cell, $a)] <=> [View::get_distance($closeTo, $b), View::get_distance($cell, $b)]);

        return $cells;
    }

    /**
     * @param object $cell x, y, z, plan
     * @return ?array{id: int, name: string}
     */
    public function at(object $cell): ?array
    {
        $types = $this->db->fetchFirstColumn('SELECT DISTINCT carcass FROM monster_types WHERE carcass IS NOT NULL');
        $carcass = $types === [] ? false : $this->db->fetchAssociative(
            "SELECT p.id, p.name FROM coords c JOIN players p ON p.coords_id = c.id
             WHERE c.x = ? AND c.y = ? AND c.z = ? AND c.plan = ? AND p.player_type = 'building' AND p.race IN (?)",
            [(int) $cell->x, (int) $cell->y, (int) $cell->z, (string) $cell->plan, $types],
            [4 => ArrayParameterType::STRING]
        );

        return $carcass === false ? null : ['id' => (int) $carcass['id'], 'name' => (string) $carcass['name']];
    }

    /**
     * @param object $from x, y, z, plan
     * @param object $cell the carcass's
     */
    public static function isWithinReach(object $from, object $cell): bool
    {
        return $from->plan === $cell->plan && (int) $from->z === (int) $cell->z && View::get_distance($from, $cell) <= self::REACH;
    }

    /** @return list<array{item_id: int, name: string, label: string, n: int}> */
    public function contentsOf(int $holderId): array
    {
        return array_map(
            static fn (array $row): array => ['item_id' => (int) $row['item_id'], 'name' => (string) $row['name'], 'label' => (string) $row['label'], 'n' => (int) $row['n']],
            $this->db->fetchAllAssociative(
                "SELECT pi.item_id, i.name, IF(i.label <> '', i.label, i.name) AS label, pi.n
                 FROM players_items pi JOIN items i ON i.id = pi.item_id WHERE pi.player_id = ? AND pi.n > 0 ORDER BY i.name",
                [$holderId]
            )
        );
    }

    /** @param array{label: string, n: int} $stack */
    public static function label(array $stack): string
    {
        return $stack['label'] . ' x' . $stack['n'];
    }

    /**
     * Everything the bag can hold goes into it; the rest waits in the carcass.
     *
     * @param object $cell x, y, z, plan
     * @return bool false when the bag was too full to take it all
     * @throws RuntimeException when there is nothing to butcher from here, or no room at all
     */
    public function butcher(Player $player, object $cell): bool
    {
        $carcass = $this->at($cell);
        if ($carcass === null) {
            throw new RuntimeException('Il n\'y a plus rien à dépecer ici.');
        }
        if (!self::isWithinReach($player->getCoords(), $cell)) {
            throw new RuntimeException('Approchez-vous pour la dépecer.');
        }

        [$taken, $tookAll] = $this->takeAll($carcass['id'], (int) $player->id);
        if ($taken === [] && !$tookAll) {
            throw new RuntimeException('Votre sac est plein.');
        }
        if ($taken !== []) {
            $player->get_data();
            Log::put($player, $player, $player->data->name . ' a dépecé une carcasse : ' . implode(', ', $taken) . '.', type: 'loot');
        }
        if ($tookAll) {
            (new BuildingService())->remove($carcass['id']);
        }

        return $tookAll;
    }

    /** @return array{list<string>, bool} what went into the bag, and whether nothing is left */
    private function takeAll(int $carcassId, int $playerId): array
    {
        $bag = new ContainerService($this->db);
        $taken = [];
        $tookAll = true;
        foreach ($this->contentsOf($carcassId) as $stack) {
            if ($bag->stackNeedsRoom($playerId, $stack['item_id']) && !$bag->hasRoomForALine($playerId)) {
                $tookAll = false;
                continue;
            }
            // Two hands at once: only the one that takes the stack gets it
            $isTaken = $this->db->transactional(static function (Connection $db) use ($carcassId, $playerId, $stack): bool {
                $stacks = new ItemStackService($db);
                if (!$stacks->take($carcassId, $stack['item_id'], $stack['n'])) {
                    return false;
                }
                $stacks->put($playerId, $stack['item_id'], $stack['n']);

                return true;
            });
            if ($isTaken) {
                $taken[] = self::label($stack);
            }
        }

        return [$taken, $tookAll];
    }
}
