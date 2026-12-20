<?php

namespace App\Service\Map\Step;

/** Where a step leads: the cell aimed at, until a trigger sends the character elsewhere. */
final class StepTarget
{
    /** The cell's other triggers are skipped: one already moved the character away. */
    public bool $stopTriggers = false;

    public function __construct(
        public object $coords,
        public int $coordsId,
    ) {
    }
}
