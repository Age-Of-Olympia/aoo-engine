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

    public function malus(int $distance, ActorInterface $actor): int
    {
        return match ($this) {
            self::Melee => $distance > 2 ? $distance * ($distance - 1) : 0,
            self::Ranged => self::rangedMalus($distance, $actor),
            self::None, self::Technique => 0,
        };
    }

    public static function rangedMalus(int $distance, ActorInterface $actor): int
    {
        $distanceBeyondTwo = $distance - 2;
        if ($distanceBeyondTwo <= 0) {
            return 0;
        }

        $weaponType = $actor->getEmplacements()->main1->data->subtype ?? null;
        $malusPerCell = match ($weaponType) {
            'tir' => 1.5,
            'jet' => 2.0,
            default => 2.5,
        };

        return (int) ceil($malusPerCell * $distanceBeyondTwo);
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
