<?php

namespace App\View;

use App\Action\ActionResults;
use App\Action\RuleMessage;
use App\ReadModel\ActionReport;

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

    private function prepareActionResults(): string
    {
        $data = (new ActionReport($this->actionResults))->data();
        $line = static fn (RuleMessage $message): string => (new RuleMessageView())->render($message) . '<br>';

        return '<div class="' . self::HEADER_CLASSES[$data['outcome']] . '">' . $data['headline'] . '</div>'
            . implode('', array_map($line, $data['shown']))
            . '<div class="action-details">' . implode('', array_map($line, $data['details'])) . '</div>'
            . ($data['xp']['actor'] > 0 ? '<div>Vous gagnez ' . $data['xp']['actor'] . ' XP</div>' : '')
            . ($data['xp']['target'] > 0 ? '<div>Votre cible gagne ' . $data['xp']['target'] . ' XP</div>' : '');
    }

    private const HEADER_CLASSES = ['success' => 'tx-success', 'fail' => 'tx-fail', 'blocked' => 'action-blocked tx-blocked'];
}
