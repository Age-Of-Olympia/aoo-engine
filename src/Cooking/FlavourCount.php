<?php

namespace App\Cooking;

/** How many different flavours a rule wants in the pot. */
enum FlavourCount: string
{
    case None = 'aucun';
    case One = 'un';
    case Several = 'plusieurs';

    public static function of(int $flavours): self
    {
        return match (true) {
            $flavours === 0 => self::None,
            $flavours === 1 => self::One,
            default => self::Several,
        };
    }
}
