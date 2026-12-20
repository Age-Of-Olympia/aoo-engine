<?php

namespace App\Service\Map\Step;

/**
 * A step a character asks for: the cell aimed at, and the answers already
 * given to the questions a step can ask (dig bare-handed, jump, the choice of
 * an `elevate` cell). A question comes back as a result; the client asks it
 * and sends the same step again with the answer.
 */
final readonly class StepRequest
{
    public function __construct(
        public int $x,
        public int $y,
        public bool $digConfirmed = false,
        public bool $jumpConfirmed = false,
        public ?int $elevateChoice = null,
        // A tutorial step can make moves cost a movement where they are free
        public bool $tutorialCostsMoves = false,
    ) {
    }
}
