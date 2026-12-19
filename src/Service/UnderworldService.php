<?php

namespace App\Service;

use App\Module\Module;
use App\Module\Modules;
use App\Factory\EntityManagerFactory;
use Doctrine\DBAL\Connection;

/**
 * Where the dead land on the death plan. Every dead lands in the lava
 * (z 0) and climbs to the Tartarus (z 1), whose gate in 0,0 leads the low
 * ranks back to the world and lifts the others onto the Elysian Fields
 * (z 2), far from the Fields' own gate: no stairs lead there. The Fields
 * look down on everything below. Under the lava, Mylame's temple (z -1).
 */
final class UnderworldService
{
    public const TEMPLE_LEVEL = -1;
    public const BOTTOMS_LEVEL = 0;
    public const TARTARUS_LEVEL = 1;
    public const ELYSIUM_LEVEL = 2;

    /**
     * Each level's ground spans this far around the exit: the lava, then
     * the Tartarus, smaller, then the Elysian Fields, smaller again, air all
     * around the upper two.
     */
    public const RADIUS = [self::BOTTOMS_LEVEL => 60, self::TARTARUS_LEVEL => 42, self::ELYSIUM_LEVEL => 32];

    /** The dead land this far inside the lava's edge at least, past its rim of lava */
    private const EDGE_MARGIN = 4;

    /** From this rank on, the dead climb to the Elysian Fields and leave from there */
    public const ELYSIUM_RANK = 3;

    /** The exit of the Tartarus and of the Elysian Fields */
    public const EXIT = [0, 0];

    /**
     * The stairs up from the lava to the Tartarus, five around the gate,
     * STAIRS_DISTANCE out: once up, the gate is that far at most.
     *
     * @var list<array{int, int}>
     */
    public const STAIRS_UP = [[0, 18], [-17, 6], [-11, -15], [11, -15], [17, 6]];

    /** Moves in the lava are free: the dead land at least this far from the gate, anywhere up to its edge */
    private const ARRIVAL_MIN = 20;

    /** The high ranks land on the Fields at most this many turns of walk from the Fields' gate */
    public const TURNS_IN_FIELDS = 2;



    public function __construct(private ?Connection $db = null)
    {
    }

    private function db(): Connection
    {
        return $this->db ??= EntityManagerFactory::getEntityManager()->getConnection();
    }

    public function on(): bool
    {
        return Modules::on(Module::Underworld, null, plans()->deathPlan());
    }

    /**
     * Where the Tartarus' gate leads a dead of high rank: up onto the
     * Elysian Fields, on a floor cell picked at random among the furthest
     * from the Fields' own gate that TURNS_IN_FIELDS days of their walk
     * reach: on the outer ring for many moves. Null for a Fields without
     * floor, or another gate, or a lower rank: the gate leads to the world.
     *
     * @param object{x: int, y: int, z: int, plan: string} $gate
     * @return object{x: int, y: int, z: int, plan: string}|null
     */
    public function gateLeadsUp(object $gate, int $rank, int $movesPerTurn): ?object
    {
        if (!$this->on() || (string) $gate->plan !== plans()->deathPlan() || (int) $gate->z !== self::TARTARUS_LEVEL || $rank < self::ELYSIUM_RANK) {
            return null;
        }
        // One cell short: the gate sets the dead on a free cell next to its target, never on it
        $reach = max(1, self::TURNS_IN_FIELDS * $movesPerTurn - 1);
        $floor = $this->db()->fetchAllNumeric(
            'SELECT c.x, c.y FROM coords c INNER JOIN map_tiles t ON t.coords_id = c.id
             WHERE c.plan = ? AND c.z = ? AND GREATEST(ABS(c.x - ?), ABS(c.y - ?)) <= ?',
            [(string) $gate->plan, self::ELYSIUM_LEVEL, self::EXIT[0], self::EXIT[1], $reach]
        );
        if ($floor === []) {
            return null;
        }
        $far = max(array_map(fn (array $c): int => self::walk([(int) $c[0], (int) $c[1]], self::EXIT), $floor));
        $furthest = array_values(array_filter($floor, fn (array $c): bool => self::walk([(int) $c[0], (int) $c[1]], self::EXIT) >= $far - 1));
        [$x, $y] = $furthest[array_rand($furthest)];

        return (object) ['x' => (int) $x, 'y' => (int) $y, 'z' => self::ELYSIUM_LEVEL, 'plan' => (string) $gate->plan];
    }

    /**
     * Where a dead player lands: anywhere in the lava level, between
     * ARRIVAL_MIN of the gate and the lava's rim, on a cell clear of lava,
     * fire and any other element, and of them all around: no one lands in
     * the lava nor right against it. Moves there are free, whatever the
     * distance: what counts is the climb, from a stairs to the gate.
     *
     * @return object{x: int, y: int, z: int, plan: string}
     */
    public function arrival(): object
    {
        $plan = plans()->deathPlan();
        $limit = self::RADIUS[self::BOTTOMS_LEVEL] - self::EDGE_MARGIN;
        $burning = [];
        foreach ($this->db()->fetchAllNumeric(
            'SELECT c.x, c.y FROM map_elements e INNER JOIN coords c ON c.id = e.coords_id WHERE c.plan = ? AND c.z = ?',
            [$plan, self::BOTTOMS_LEVEL]
        ) as [$ex, $ey]) {
            for ($dx = -1; $dx <= 1; $dx++) {
                for ($dy = -1; $dy <= 1; $dy++) {
                    $burning[($ex + $dx) . ',' . ($ey + $dy)] = true;
                }
            }
        }
        $clear = [];
        for ($x = -$limit; $x <= $limit; $x++) {
            for ($y = -$limit; $y <= $limit; $y++) {
                if (self::walk([$x, $y], self::EXIT) >= self::ARRIVAL_MIN && !isset($burning["$x,$y"])) {
                    $clear[] = [$x, $y];
                }
            }
        }
        // ponytail: a lava level drawn wall to wall leaves nothing clear; land anywhere then
        [$x, $y] = $clear === [] ? [random_int(-$limit, $limit), $limit] : $clear[array_rand($clear)];

        return (object) ['x' => $x, 'y' => $y, 'z' => self::BOTTOMS_LEVEL, 'plan' => $plan];
    }

    /**
     * @param array{int, int} $from
     * @param array{int, int} $to
     */
    public static function walk(array $from, array $to): int
    {
        return max(abs($from[0] - $to[0]), abs($from[1] - $to[1]));
    }
}
