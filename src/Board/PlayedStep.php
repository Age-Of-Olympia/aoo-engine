<?php

namespace App\Board;

use App\Service\Map\Step\StepRequest;
use App\Service\Map\Step\StepResult;
use App\Service\Map\Step\StepService;
use App\Service\Map\Step\StepStatus;
use App\Service\TurnProcessingService;
use Classes\Player;

/**
 * A step asked from the board, and the turn it starts when one fell due: one
 * may play for hours without loading the page. The board's polls start none.
 */
final readonly class PlayedStep
{
    /** @param array{next: string, lines: list<string>}|null $turn the turn started, for the board to announce */
    private function __construct(public StepResult $result, public ?array $turn = null)
    {
    }

    public static function take(
        Player $player,
        StepRequest $request,
        TurnProcessingService $turns = new TurnProcessingService(),
    ): self {
        $result = (new StepService())->step($player, $request);
        $recap = $result->status === StepStatus::Moved ? $turns->processIfDue($player) : null;
        if ($recap === null) {
            return new self($result);
        }
        if (!empty($recap->death)) {
            return new self(StepResult::died($result->deathReports));
        }

        $lines = [];
        foreach ($recap->rows as [, $label, $gain]) {
            $lines[] = $label . ' : ' . $gain;
        }
        array_push($lines, ...$recap->wearRecap);

        return new self($result, ['next' => date('d/m/Y à H:i', $recap->nextTurnTime), 'lines' => array_map(self::text(...), $lines)]);
    }

    /** The recap is written in light HTML; an icon leaves a space behind it. */
    private static function text(string $html): string
    {
        return str_replace('( ', '(', html_entity_decode(strip_tags($html)));
    }
}
