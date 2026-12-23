<?php

namespace App\Board;

use App\Service\Map\Step\StepRequest;
use App\Service\Map\Step\StepResult;
use App\Service\Map\Step\StepService;
use App\Service\Map\Step\StepStatus;
use App\Service\TurnProcessingService;
use Classes\Player;

/** A step asked from the board: the step's rules, then the turn that fell due meanwhile. */
final readonly class PlayedStep
{
    public function __construct(
        private StepService $steps = new StepService(),
        private TurnProcessingService $turns = new TurnProcessingService(),
    ) {
    }

    /** One may play for hours without reloading the page: a turn due starts at the next step, and may be deadly. */
    public function take(Player $player, StepRequest $request): StepResult
    {
        $result = $this->steps->step($player, $request);
        if ($result->status === StepStatus::Moved && !empty($this->turns->processIfDue($player)->death)) {
            return StepResult::died($result->deathReports);
        }

        return $result;
    }
}
