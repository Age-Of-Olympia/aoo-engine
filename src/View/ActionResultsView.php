<?php

namespace App\View;

use App\Action\ActionResults;
use App\Action\Combat\RollDetail;
use App\Action\Condition\ConditionResult;
use App\Action\OutcomeInstruction\OutcomeResult;
use App\Action\RuleMessage;

class ActionResultsView
{

    private ActionResults $actionResults;
    private string $actionResultsString;
    public function __construct(ActionResults $actionResults) {
        $this->actionResults = $actionResults;
        $this->actionResultsString = "";
    }

    /**
     * affiche le html du résultat des actions (conditions + effets + dommages éventuels)
     */
    public function displayActionResults(): void
    {
        if ($this->actionResultsString == "") {
            $this->actionResultsString = $this->prepareActionResults();
        }

        echo $this->actionResultsString;
    }

    /**
     * affiche le html du résultat des actions (conditions + effets + dommages éventuels)
     */
    public function getActionResults(): string
    {
        if ($this->actionResultsString == "") {
            $this->actionResultsString = $this->prepareActionResults();
        }

        return $this->actionResultsString;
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
        $costs = $this->messages($this->actionResults->getCostsResultsArray());
        $xp = $this->actionResults->getXpResultsArray();
        // Blocked: why stays in sight, not folded away
        $blocked = $this->actionResults->isBlocked();

        return [
            'outcome' => $outcome,
            'headline' => $headline,
            'shown' => $blocked ? [...$effects, ...$conditions] : $effects,
            'details' => $blocked ? $costs : [...$conditions, ...$costs],
            'xp' => ['actor' => max(0, (int) ($xp['actor'] ?? 0)), 'target' => max(0, (int) ($xp['target'] ?? 0))],
        ];
    }

    private function prepareActionResults(): string
    {
        $data = $this->data();
        $line = static fn (RuleMessage $message): string => (new RuleMessageView())->render($message) . '<br>';

        return '<div class="' . self::HEADER_CLASSES[$data['outcome']] . '">' . $data['headline'] . '</div>'
            . implode('', array_map($line, $data['shown']))
            . '<div class="action-details">' . implode('', array_map($line, $data['details'])) . '</div>'
            . ($data['xp']['actor'] > 0 ? '<div>Vous gagnez ' . $data['xp']['actor'] . ' XP</div>' : '')
            . ($data['xp']['target'] > 0 ? '<div>Votre cible gagne ' . $data['xp']['target'] . ' XP</div>' : '');
    }

    private const HEADER_CLASSES = ['success' => 'tx-success', 'fail' => 'tx-fail', 'blocked' => 'action-blocked tx-blocked'];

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
            $message instanceof RollDetail => (new RollDetailView())->message($message),
            $message instanceof RuleMessage => $message,
            default => new RuleMessage($message),
        }, $messages));
    }
}
