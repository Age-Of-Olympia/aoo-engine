<?php

namespace App\Service\Action;

use App\Action\ActionResults;
use Classes\Player;

/**
 * What running an action did, for each board to show its own way.
 * `message` holds why it did not run (Refused), or the error it stopped on
 * (Failed); `results` what it did otherwise.
 */
final readonly class ActionRunResult
{
    public const INVALID = 'invalid';
    public const REFUSED = 'refused';
    public const FAILED = 'failed';
    public const RAN = 'ran';

    /**
     * @param array<int, mixed> $deathReports the executor's, for DeathReportView
     * @param array<int, mixed> $monsterPaths the cells the monsters in sight walked, for the board to draw
     */
    public function __construct(
        public string $status,
        public string $message = '',
        public ?Player $target = null,
        public ?ActionResults $results = null,
        public string $resultsText = '',
        public array $deathReports = [],
        public int $targetPvBefore = 0,
        public int $targetPvAfter = 0,
        // The action redraws the board (its refreshScreen flag)
        public bool $redraw = false,
        public array $monsterPaths = [],
        // The same request again would not be refused at once: the target still stands, the actor can still pay
        public bool $repeatable = false,
    ) {
    }
}
