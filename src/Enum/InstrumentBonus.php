<?php

namespace App\Enum;

enum InstrumentBonus: string
{
    case Intensity = 'intensity';
    case Radius = 'radius';
    case FreeMovement = 'free_movement';
    case HalfFaith = 'half_faith';
    case Duration = 'duration';

    public function label(): string
    {
        return match ($this) {
            self::Intensity => 'Intensité +1',
            self::Radius => 'Circulaire +1',
            self::FreeMovement => 'Coût en Mvt : 0',
            self::HalfFaith => 'Coût en PF divisé par 2',
            self::Duration => 'Durée +1',
        };
    }

    /** @return list<self> */
    public static function forItem(object $data): array
    {
        if (($data->type ?? '') !== 'instrument') {
            return [];
        }
        $values = explode(',', (string) ($data->instrument_bonus ?? ''));
        return array_values(array_filter(self::cases(), static fn(self $bonus): bool =>
            in_array($bonus->value, $values, true)
        ));
    }
}
