<?php

namespace App\Enum;

/**
 * Who receives an action outcome: the actor (sur soi) or whoever the action is
 * aimed at (sur la cible), who may be the actor too. One outcome has one
 * receiver: reaching both people takes two outcomes. Stored per outcome
 * (action_outcomes.apply_to), of an action or of an action type.
 */
enum OutcomeTarget: string
{
    case Self = 'self';
    case Target = 'target';

    /** The wording shown in the admin. */
    public function label(): string
    {
        return match ($this) {
            self::Self => 'sur soi',
            self::Target => 'sur la cible',
        };
    }
}
