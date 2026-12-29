<?php

namespace App\Service\Decay;

/**
 * How an unused construction ages: untouched, then slowly down to half its
 * life, then faster down to a tenth, then stuck there until it collapses.
 *
 * Each phase is a DURATION, not a rate, so a 10 PV statue and a 150 PV wall
 * go through it in the same time. The current life alone gives the place on
 * the curve: a wall knocked down to 40 % simply ages on from there.
 */
final class DecayCurve
{
    private const HALF = 0.5;
    private const FLOOR = 0.1;

    /** All durations in turns. */
    public function __construct(
        public readonly int $perfect,
        public readonly int $slow,
        public readonly int $steady,
        public readonly int $blocked
    ) {
    }

    /**
     * Life left after $elapsed seconds, and the part of them that paid for
     * the loss. The rest is not lost: it counts towards the next point,
     * which on a 10 PV statue takes many turns to fall.
     *
     * @param float $turnSeconds a turn as this type feels it (its lifespan included)
     * @return array{life: int, spent: int}
     */
    public function wear(int $life, int $maxLife, int $elapsed, float $turnSeconds): array
    {
        $floor = (int) ceil($maxLife * self::FLOOR);
        $start = $this->ageAt($life, $maxLife);
        $spent = 0;

        while ($life > 0) {
            $next = $life <= $floor ? 0 : $life - 1;
            $needed = (int) round(($this->ageAt($next, $maxLife) - $start) * $turnSeconds);
            if ($needed > $elapsed) {
                break;
            }
            $life = $next;
            $spent = $needed;
        }

        return ['life' => $life, 'spent' => $spent];
    }

    /** Turns of decay, past the perfect period, that bring a construction to this life. */
    private function ageAt(int $life, int $maxLife): float
    {
        if ($life <= 0) {
            return $this->slow + $this->steady + $this->blocked;
        }

        $share = $life / $maxLife;

        if ($share >= self::HALF) {
            return $this->slow * (1 - $share) / (1 - self::HALF);
        }

        $steadyShare = (self::HALF - $share) / (self::HALF - self::FLOOR);

        return $this->slow + $this->steady * min(1, $steadyShare);
    }
}
