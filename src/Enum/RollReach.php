<?php

namespace App\Enum;

use App\Interface\ActorInterface;
use App\Service\EffectService;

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
    case Spell;

    public function malus(int $distance, ActorInterface $actor): int
    {
        return match ($this) {
            self::Melee => $distance > 2 ? $distance * ($distance - 1) : 0,
            self::Ranged => self::rangedMalus($distance, $actor),
            self::None, self::Technique, self::Spell => 0,
        };
    }

    public static function rangedMalus(int $distance, ActorInterface $actor): int
    {
        $distanceBeyondTwo = $distance - 2;
        if ($distanceBeyondTwo <= 0) {
            return 0;
        }

        $weaponType = $actor->getEmplacements()->main1->data->subtype ?? null;
        if (is_string($weaponType) && $weaponType !== ''
            && (new EffectService())->removesDistanceMalus($actor->getEffects(), $weaponType, 'touche')
        ) {
            return 0;
        }

        $malusPerCell = match ($weaponType) {
            'tir' => 1.5,
            'jet' => 2.5,
            default => 2.5,
        };

        return (int) ceil($malusPerCell * $distanceBeyondTwo);
    }

    public static function rangedDamageMalus(int $distance, ActorInterface $actor): int
    {
        $distanceBeyondTwo = max(0, $distance - 2);

        return self::weaponType($actor) === 'jet'
            ? (int) ceil($distanceBeyondTwo / 2)
            : $distanceBeyondTwo;
    }

    private static function weaponType(ActorInterface $actor): ?string
    {
        $subtype = $actor->getEmplacements()->main1->data->subtype ?? null;

        return is_string($subtype) && $subtype !== '' ? $subtype : null;
    }

    public function threshold(int $distance, ActorInterface $actor, int $level = 0): int
    {
        return match ($this) {
            self::Ranged => (int) ceil($distance * 2.5),
            self::Technique => 4 * ($distance - 1) - $actor->traitBonus('seuil'),
            self::Spell => 3 * max(0, $level) + self::triangular(max(0, $distance - 1)) - $actor->traitBonus('seuil'),
            self::None, self::Melee => 0,
        };
    }

    public function hasThreshold(): bool
    {
        return $this !== self::None && $this !== self::Melee;
    }

    public function thresholdAtContact(): bool
    {
        return $this === self::Spell;
    }

    public static function triangular(int $n): int
    {
        return intdiv($n * ($n + 1), 2);
    }
}
