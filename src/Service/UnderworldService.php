<?php

namespace App\Service;

/**
 * The underworld's layout, for its setup command: the lava (z 0), the
 * Tartarus (z 1), the Elysian Fields (z 2), the secret level under the
 * lava (z -1), their sizes, the gate and the stairs.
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

    /**
     * @param array{int, int} $from
     * @param array{int, int} $to
     */
    public static function walk(array $from, array $to): int
    {
        return max(abs($from[0] - $to[0]), abs($from[1] - $to[1]));
    }
}
