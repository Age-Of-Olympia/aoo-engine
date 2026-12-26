<?php

namespace App\View;

use App\Action\ActionResults;
use App\Action\Combat\RollDetail;
use App\Action\Condition\ConditionResult;
use App\Action\OutcomeInstruction\OutcomeResult;
use App\Action\RuleMessage;

class ActionResultsView
{

    public const SUCCESS_HEADER = '<div class="tx-success">Réussite !</div>';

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

    private function prepareActionResults(): string
    {
        $actionsDetails = $this->renderHeader();

        // Dégâts et effets : toujours visibles, hors .action-details.
        $actionsDetails .= $this->renderEffectMessages();

        $conditionMessages = $this->renderConditionMessages();

        // Action impossible : la raison du blocage reste visible, pas masquée.
        if ($this->actionResults->isBlocked()) {
            $actionsDetails .= $conditionMessages;
            $conditionMessages = '';
        }

        $actionsDetails .= '<div class="action-details">';
        $actionsDetails .= $conditionMessages;
        $actionsDetails .= $this->renderCostMessages();
        $actionsDetails .= '</div>';

        $actionsDetails .= $this->renderXpMessages();

        return $actionsDetails;
    }

    private function renderHeader(): string
    {
        if ($this->actionResults->isSuccess()) {
            if ($this->everyOutcomeRefused()) {
                return '<div class="tx-fail">Echec !</div>';
            }

            return self::SUCCESS_HEADER;
        }
        if ($this->actionResults->isBlocked()) {
            return '<div class="action-blocked tx-blocked">Action Impossible.</div>';
        }

        return '<div class="tx-fail">Echec !</div>';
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

    private function renderEffectMessages(): string
    {
        $html = '';
        foreach ($this->actionResults->getOutcomesResultsArray() as $effectResult) {
            // An outcome tells what it did, whatever the roll: one run on a
            // miss (malus, a breakage on failure) still did it. A refusal
            // tells why.
            $messages = $effectResult->isSuccess()
                ? $effectResult->getOutcomeSuccessMessages()
                : $effectResult->getOutcomeFailureMessages();
            foreach ($messages as $message) {
                $html .= $this->renderMessage($message) . "<br>";
            }
        }

        return $html;
    }

    private function renderConditionMessages(): string
    {
        $html = '';
        foreach ($this->actionResults->getConditionsResultsArray() as $conditionResult) {
            $messages = $this->actionResults->isSuccess()
                ? $conditionResult->getConditionSuccessMessages()
                : $conditionResult->getConditionFailureMessages();
            foreach ($messages as $message) {
                $html .= $this->renderMessage($message) . "<br>";
            }
        }

        return $html;
    }

    private function renderMessage(string|RollDetail|RuleMessage $message): string
    {
        return match (true) {
            $message instanceof RollDetail => (new RollDetailView())->render($message),
            $message instanceof RuleMessage => (new RuleMessageView())->render($message),
            default => (new RuleMessageView())->render(new RuleMessage($message)),
        };
    }

    private function renderCostMessages(): string
    {
        $html = '';
        foreach ($this->actionResults->getCostsResultsArray() as $costResult) {
            $html .= $this->renderMessage($costResult) . "<br>";
        }

        return $html;
    }

    public static function actorXpMessage(int $xp): string
    {
        return $xp > 0 ? '<div>Vous gagnez ' . $xp . ' XP</div>' : '';
    }

    private function renderXpMessages(): string
    {
        $xp = $this->actionResults->getXpResultsArray();
        $html = self::actorXpMessage((int) ($xp['actor'] ?? 0));
        if (isset($xp["target"]) && $xp["target"] > 0) {
            $html .= '<div>Votre cible gagne ' . $xp["target"] . ' XP</div>';
        }

        return $html;
    }


}