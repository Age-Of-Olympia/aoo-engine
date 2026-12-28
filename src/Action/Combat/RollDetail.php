<?php

namespace App\Action\Combat;

/**
 * The structured breakdown of one side's opposed roll: the dice sum plus every
 * modifier that fed the total. A compute condition returns it among its
 * messages, and RollDetailView writes its HTML; read as a string, it gives the
 * total alone.
 */
final class RollDetail implements \Stringable
{
    public function __construct(
        public readonly string $name,
        public readonly int $rollSum,
        public readonly int $bonus = 0,
        public readonly int $positiveEffect = 0,
        public readonly int $negativeEffect = 0,
        public readonly int $distanceMalus = 0,
        public readonly int $obstacleMalus = 0,
        public readonly int $characterMalus = 0,
        public readonly int $malus = 0,
        public readonly int $esquive = 0,
        public readonly int $total = 0,
        public readonly ?AdvantageRoll $advantage = null,
        public readonly bool $isActor = false,
        public readonly bool $isPure = false,
        public readonly string $label = 'Jet',
    ) {
    }

    public function __toString(): string
    {
        return $this->label . ' ' . $this->name . ' = ' . $this->total;
    }
}
