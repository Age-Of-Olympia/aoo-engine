<?php

namespace App\Enum;

/**
 * Combat rules a passive can switch on, beyond adding its value to a roll.
 * The code implements each rule; the admin picks one per passive.
 */
enum PassiveRule: string
{
    case RangedDodgeAgility = 'esquive_tir_agilite';
    case RangedDodgeShield = 'esquive_tir_bouclier';
    case MalusTakenReduced = 'malus_subi_reduit';
    case MalusDealtIncreased = 'malus_inflige_augmente';
    case LastStand = 'encaisse_sous_seuil';

    public function label(): string
    {
        return match ($this) {
            self::RangedDodgeAgility => 'Esquive des tirs à 85% Agi et 15% CC',
            self::RangedDodgeShield => 'Esquive des tirs à 85% CC et 15% Agi, avec un bouclier',
            self::MalusTakenReduced => 'Malus subis réduits de 1',
            self::MalusDealtIncreased => 'Malus infligés augmentés de la valeur',
            self::LastStand => 'Encaisse quand il reste au plus la valeur en PV',
        };
    }

    /** @return array<string, string> value => label, for a select */
    public static function choices(): array
    {
        $choices = [];
        foreach (self::cases() as $rule) {
            $choices[$rule->value] = $rule->label();
        }

        return $choices;
    }
}
