<?php

namespace App\Enum;

/** What the target of an opposed roll rolls on. */
enum RollDefense
{
    /** The trait the condition names, or the best of two ("cc/agi"). */
    case Trait;
    /** The best of cc and agi. */
    case Melee;
    /** Three quarters of cc or agi plus a quarter of the other, the better blend; the PassiveRule ranged dodges change it. */
    case Ranged;

    public static function meleeValue(int $cc, int $agi): int
    {
        return max($cc, $agi);
    }

    public static function rangedValue(int $cc, int $agi): int
    {
        return (int) floor(max(3 / 4 * $cc + 1 / 4 * $agi, 1 / 4 * $cc + 3 / 4 * $agi));
    }

    /** $main counts $weight times, $other once: a weight of 6 gives 6/7 and 1/7. */
    public static function weightedValue(float $weight, int $main, int $other): int
    {
        return (int) floor($weight / ($weight + 1) * $main + 1 / ($weight + 1) * $other);
    }
}
