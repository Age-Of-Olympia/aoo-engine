<?php

namespace App\ReadModel;

use App\Service\EffectService;
use App\Service\PlayerEffectService;

/** The effects a character carries and knows of, as the top bar shows them. */
final class CarriedEffects
{
    /** @return list<array{icon: string, title: string}> */
    public static function of(int $playerId): array
    {
        $catalogue = new EffectService();
        $shown = [];
        foreach ((new PlayerEffectService())->getEffectsByPlayerId($playerId) as $effect) {
            if (!$catalogue->isHidden($effect->getName())) {
                $shown[] = [
                    'icon' => $catalogue->getIcon($effect->getName()),
                    'title' => $catalogue->summary($effect->getName(), $effect->getValue()) . ' · ' . PlayerEffectService::describeRemaining($effect->getEndTime()),
                ];
            }
        }

        return $shown;
    }
}
