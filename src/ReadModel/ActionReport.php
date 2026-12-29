<?php

namespace App\ReadModel;

use App\Action\ActionResults;
use App\Action\Combat\RollDetail;
use App\Action\Condition\ConditionResult;
use App\Action\OutcomeInstruction\OutcomeResult;
use App\Action\RuleMessage;
use App\ReadModel\RollMessage;

/** What an action did, as the player reads it. */
final readonly class ActionReport
{
    public function __construct(private ActionResults $actionResults)
    {
    }

    /**
     * The result as data, for a client that draws it: its outcome and
     * headline, what always shows (what the action did; why it was
     * blocked), what folds away (the rolls, the costs), the XP gained.
     *
     * @return array{outcome: string, headline: string, shown: list<RuleMessage>, details: list<RuleMessage>, xp: array{actor: int, target: int}}
     */
    public function data(): array
    {
        [$outcome, $headline] = $this->header();
        $effects = $this->messages(array_merge(...array_map(
            // An outcome tells what it did, whatever the roll: one run on a miss still did it; a refusal tells why
            static fn ($result): array => $result->isSuccess() ? $result->getOutcomeSuccessMessages() : $result->getOutcomeFailureMessages(),
            $this->actionResults->getOutcomesResultsArray(),
        )));
        $conditions = $this->messages(array_merge(...array_map(
            fn (ConditionResult $result): array => $this->actionResults->isSuccess() ? $result->getConditionSuccessMessages() : $result->getConditionFailureMessages(),
            $this->actionResults->getConditionsResultsArray(),
        )));
        $alwaysShown = array_values(array_filter($conditions, static fn (RuleMessage $message): bool => $message->isAlwaysShown));
        $folded = array_values(array_filter($conditions, static fn (RuleMessage $message): bool => !$message->isAlwaysShown));
        $costs = $this->messages($this->actionResults->getCostsResultsArray());
        $xp = $this->actionResults->getXpResultsArray();
        // Blocked: why stays in sight, not folded away
        $blocked = $this->actionResults->isBlocked();

        return [
            'outcome' => $outcome,
            'headline' => $headline,
            'shown' => [...$effects, ...$alwaysShown, ...($blocked ? $folded : [])],
            'details' => [...($blocked ? [] : $folded), ...$costs],
            'xp' => ['actor' => max(0, (int) ($xp['actor'] ?? 0)), 'target' => max(0, (int) ($xp['target'] ?? 0))],
        ];
    }

    /** @return array{string, string} the outcome and its headline */
    private function header(): array
    {
        if ($this->actionResults->isSuccess()) {
            return $this->everyOutcomeRefused() ? ['fail', 'Echec !'] : ['success', 'Réussite !'];
        }

        return $this->actionResults->isBlocked() ? ['blocked', 'Action Impossible.'] : ['fail', 'Echec !'];
    }

    /**
     * The action's success is its roll; an outcome may still refuse
     * afterwards (a recipe short of ingredients, an occupied build site).
     * A success whose every outcome refused did nothing the player asked:
     * its header must not read as a win.
     */
    private function everyOutcomeRefused(): bool
    {
        $refusedOne = false;
        foreach ($this->actionResults->getOutcomesResultsArray() as $outcomeResult) {
            if (!$outcomeResult instanceof OutcomeResult) {
                continue;
            }
            if ($outcomeResult->isSuccess()) {
                return false;
            }
            $refusedOne = true;
        }

        return $refusedOne;
    }

    /**
     * @param array<string|RollDetail|RuleMessage> $messages
     * @return list<RuleMessage>
     */
    private function messages(array $messages): array
    {
        return array_values(array_map(static fn (string|RollDetail|RuleMessage $message): RuleMessage => match (true) {
            $message instanceof RollDetail => (new RollMessage())->message($message),
            $message instanceof RuleMessage => $message,
            default => new RuleMessage($message),
        }, $messages));
    }
}
