<?php

namespace App\Action\Combat;

use App\Action\RuleMessage;
use App\Interface\ActorInterface;
use Classes\Player;

final class LethalHitProtection
{
    /** @return array{int, ?RuleMessage} Dégâts après protection et éventuel message de survie. */
    public static function resolve(ActorInterface $target, int $damage): array
    {
        if ($damage <= 0 || !$target instanceof Player) {
            return [$damage, null];
        }
        $pv = $target->getRemaining('pv');
        if ($pv < 1 || $damage < $pv) {
            return [$damage, null];
        }

        // Un seul effet paie le coup, même si plusieurs accordent cette protection.
        foreach ($target->getEffects() as $carried) {
            $name = $carried->getName();
            $intensity = (int) $carried->getValue();
            $effect = $target->effectService->getEffectByName($name);
            if ($intensity < 1 || !$effect?->survivesLethalHits()) {
                continue;
            }

            if ($intensity === 1) {
                $target->end_effect($name);
            } elseif (!$target->playerEffectService->updateEffectByPlayerId(
                $target->getId(), $name, $carried->getEndTime(), $intensity - 1
            )) {
                continue;
            }

            return [$pv - 1, new RuleMessage(
                $intensity === 1
                    ? '{cible} survit à 1 PV grâce à {effet}. L’effet disparaît.'
                    : '{cible} survit à 1 PV grâce à {effet}. Son intensité passe à {reste}.',
                ['cible' => $target->data->name, 'effet' => $effect->getLabel(), 'reste' => $intensity - 1]
            )];
        }

        return [$damage, null];
    }
}
