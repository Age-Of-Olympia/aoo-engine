<?php

namespace App\Cooking;

/** Where the strength of a dish comes from. */
enum StrengthSource: string
{
    case Strength = 'force';
    case Food = 'nourriture';
    case Fixed = 'fixe';

    public function label(): string
    {
        return match ($this) {
            self::Strength => 'la somme des puissances',
            self::Food => 'la somme des points de nourriture',
            self::Fixed => 'la puissance fixe',
        };
    }
}
