<?php

namespace App\Enum;

/**
 * Who an action outcome can be applied to: the actor (sur soi), another player
 * (sur la cible), or either (sur soi ou la cible). Stored per outcome
 * (action_outcomes.apply_to), of an action or of an action type; the derived
 * action scope in {@see \App\Service\Action\ActionTargeting} aggregates it.
 *
 * It also decides who receives the outcome's instructions
 * ({@see \App\Entity\OutcomeInstruction::receiver()}): "both" reaches whoever the
 * action was aimed at, never two people at once — that takes two outcomes.
 */
enum OutcomeTarget: string
{
    case Self = 'self';
    case Target = 'target';
    case Both = 'both';

    /** The wording shown in the admin. */
    public function label(): string
    {
        return match ($this) {
            self::Self => 'sur soi',
            self::Target => 'sur la cible',
            self::Both => 'sur soi ou la cible',
        };
    }

    public function appliesToSelf(): bool
    {
        return $this !== self::Target;
    }

    public function appliesToTarget(): bool
    {
        return $this !== self::Self;
    }
}
