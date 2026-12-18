<?php

namespace App\Enum;

use App\Interface\ActorInterface;

/**
 * How distance weighs on an opposed roll: a malus on the attacker's total, and
 * a threshold that total must reach beyond contact.
 */
enum RollReach
{
    case None;
    case Melee;
    case Ranged;
    case Technique;

    public function malus(int $distance): int
    {
        return match ($this) {
            self::Melee => $distance > 2 ? $distance * ($distance - 1) : 0,
            self::Ranged => max(0, $distance - 3) * 3,
            self::None, self::Technique => 0,
        };
    }

    public function threshold(int $distance, ActorInterface $actor): int
    {
        return match ($this) {
            self::Ranged => (int) floor($distance * 2.5),
            self::Technique => 4 * ($distance - 1) - $actor->traitBonus('seuil'),
            self::None, self::Melee => 0,
        };
    }
}
