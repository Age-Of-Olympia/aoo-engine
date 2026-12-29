<?php

namespace App\Action\Combat;

use App\Enum\ReachOutlook;

/**
 * The totals the actor's dice can give, set against what each distance asks.
 * It knows nothing of the target's defence: that would tell its caracs.
 */
final class ReachForecast
{
    /** @param \Closure(int): int $neededAt the total to reach at a distance */
    public function __construct(
        private readonly int $lowestTotal,
        private readonly int $highestTotal,
        private readonly \Closure $neededAt,
        public readonly bool $isLanding,
    ) {
    }

    public function outlook(int $distance, int $lineOfFireMalus = 0): ReachOutlook
    {
        $needed = ($this->neededAt)($distance) + $lineOfFireMalus;

        return match (true) {
            $this->lowestTotal >= $needed => ReachOutlook::Certain,
            $this->highestTotal < $needed => ReachOutlook::Impossible,
            default => ReachOutlook::Possible,
        };
    }
}
