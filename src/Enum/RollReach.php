<?php

namespace App\Enum;

use App\Interface\ActorInterface;
use App\Service\EffectService;

/**
 * How distance weighs on an opposed roll: a malus on the attacker's total, and
 * a threshold that total must reach beyond contact (or always, for a spell).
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

    /** $level: the action's level, which a spell's threshold rises with */
    public function threshold(int $distance, ActorInterface $actor, int $level = 0): int
    {
        return match ($this) {
            self::Ranged => (int) ceil($distance * 2.5),
            self::Technique => 4 * ($distance - 1) - $actor->traitBonus('seuil'),
            self::Spell => 3 * max(0, $level) + self::triangular(max(0, $distance - 1)),
            self::None, self::Melee => 0,
        };
    }

    /** Whether the threshold holds at contact too: a spell must always reach it */
    public function thresholdAtContact(): bool
    {
        return $this === self::Spell;
    }

    /**
     * A ranged roll loses, per cell beyond the second, 1.5 with a shooting
     * weapon (subtype « tir ») and 2.5 otherwise, rounded up; an effect of
     * the actor may lift it for its weapon type (« touche »).
     */
    public static function rangedMalus(int $distance, ActorInterface $actor): int
    {
        $beyond = $distance - 2;
        if ($beyond <= 0) {
            return 0;
        }
        $weapon = self::weaponType($actor);
        $malus = (int) ceil(($weapon === 'tir' ? 1.5 : 2.5) * $beyond);

        return self::lifted($actor, $weapon, 'touche') ? 0 : $malus;
    }

    /**
     * Ranged damage loses a point per cell beyond the second, half as much
     * (rounded up) with a thrown weapon (subtype « jet »); an effect of the
     * actor may lift it for its weapon type (« dmg »).
     */
    public static function rangedDamageMalus(int $distance, ActorInterface $actor): int
    {
        $beyond = max(0, $distance - 2);
        $weapon = self::weaponType($actor);
        $malus = $weapon === 'jet' ? (int) ceil($beyond / 2) : $beyond;

        return $malus > 0 && self::lifted($actor, $weapon, 'dmg') ? 0 : $malus;
    }

    /** The sum 1 + 2 + … + $n */
    public static function triangular(int $n): int
    {
        return intdiv($n * ($n + 1), 2);
    }

    private static function weaponType(ActorInterface $actor): ?string
    {
        $subtype = $actor->emplacements->main1->data->subtype ?? null;

        return is_string($subtype) && $subtype !== '' ? $subtype : null;
    }

    private static function lifted(ActorInterface $actor, ?string $weapon, string $component): bool
    {
        return $weapon !== null && (new EffectService())->removesDistanceMalus($actor->getEffects(), $weapon, $component);
    }
}
