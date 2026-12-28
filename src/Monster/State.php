<?php

namespace App\Monster;

/** What a monster is doing; always exactly one of these. */
enum State: string
{
    case Asleep = 'endormi';
    case Wandering = 'balade';
    case Hunting = 'chasse';
    case Fleeing = 'fuite';
    case Returning = 'retour';

    /** Off the board: the row stays so the events naming it stay true */
    case Dead = 'mort';

    /** Has someone in mind */
    public function hasTarget(): bool
    {
        return $this === self::Hunting || $this === self::Fleeing;
    }
}
