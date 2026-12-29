<?php

namespace App\Enum;

/** What the dice can do against the threshold of a distance: always, sometimes or never reach it. */
enum ReachOutlook: string
{
    case Certain = 'certain';
    case Possible = 'possible';
    case Impossible = 'impossible';

    public function label(bool $isLanding): string
    {
        return match ($this) {
            self::Certain => $isLanding ? 'réception sans risque' : 'portée assurée',
            self::Possible => $isLanding ? 'réception risquée' : 'portée incertaine',
            self::Impossible => $isLanding ? 'chute assurée' : 'hors de portée',
        };
    }
}
