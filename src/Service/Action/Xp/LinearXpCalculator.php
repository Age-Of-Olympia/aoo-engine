<?php

namespace App\Service\Action\Xp;

use App\Interface\ActorInterface;
use App\Interface\XpCalculatorInterface;

final class LinearXpCalculator implements XpCalculatorInterface
{
    public function calculate(array $params, bool $success, ActorInterface $actor, ActorInterface $target, int $actionsSpent = 0): array
    {
        $params += self::defaults();
        $xp = $actionsSpent > 0
            ? $params['baseNonZero'] + $actionsSpent * $params['perAction']
            : $params['baseZero'];

        return ['actor' => max(0, (int) $xp), 'target' => 0];
    }

    public static function defaults(): array
    {
        return ['baseNonZero' => 1, 'perAction' => 1, 'baseZero' => 0];
    }
}
