<?php

namespace App\Monster;

/** The chance to notice a player at each distance: a line of `monster_notice_chances` per step of the curve. */
final class NoticeChances
{
    /** @param array<int, array{0: int, 1: int}> $lines distance => percent awake, asleep; the closest first */
    public function __construct(public readonly array $lines)
    {
    }

    /** Percent, sliding between two lines of the table */
    public function at(int $distance, bool $asleep): int
    {
        $column = $asleep ? 1 : 0;
        $before = 0;
        $chance = 100;
        foreach ($this->lines as $at => $there) {
            if ($distance <= $at) {
                return (int) round($chance + ($there[$column] - $chance) * ($distance - $before) / max(1, $at - $before));
            }
            [$before, $chance] = [$at, $there[$column]];
        }

        return $chance;
    }
}
