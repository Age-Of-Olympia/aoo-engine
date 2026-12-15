<?php

namespace App\View\Action;

use App\Action\Schema\TechnicalLabels;
use App\Entity\ActionOutcome;
use App\Entity\OutcomeInstruction;
use App\Factory\OutcomeInstructionFactory;
use App\Trait\RendersOptionsTrait;

/**
 * Read-only view of the outcomes an action inherits from its TYPE (e.g. an
 * attack's adrenaline), resolved via ActionTypeOutcomeResolver. The
 * type-defaults editor is where they're changed. Returns '' when there are none.
 */
final class AutomaticOutcomesView
{
    use RendersOptionsTrait;

    /**
     * @param iterable<ActionOutcome> $outcomes
     */
    public function render(iterable $outcomes): string
    {
        $blocks = '';
        foreach ($outcomes as $outcome) {
            $instructions = '';
            foreach ($outcome->getInstructions() as $instruction) {
                $instructions .= $this->instruction($instruction);
            }
            $blocks .= '<div class="wb-block wb-block--auto">'
                . '<div class="wb-block-head">Résultat ' . OutcomeEditorView::triggerBadge($outcome->getTrigger())
                . ' ' . $this->esc($outcome->getApplyTo()->label())
                . ' <span class="badge wb-auto-badge">hérité du type</span></div>'
                . '<div class="wb-block-body">' . ($instructions !== '' ? $instructions : '<p class="wb-muted">Aucune instruction.</p>') . '</div>'
                . '</div>';
        }

        if ($blocks === '') {
            return '';
        }

        return '<div class="wb-section-title">Hérités du type <span class="wb-muted">(définis sur le type d\'action, lecture seule)</span></div>'
            . '<div class="wb-grid">' . $blocks . '</div>';
    }

    private function instruction(OutcomeInstruction $instruction): string
    {
        $type = OutcomeInstructionFactory::typeOf($instruction);
        $rows = '';
        foreach ($instruction->getParameters() ?? [] as $key => $value) {
            $rows .= '<div class="wb-auto-row"><code>' . $this->esc((string) $key) . '</code> '
                . $this->esc($this->format($value)) . '</div>';
        }

        return '<div class="wb-inst-name">' . $this->labelWithCode(TechnicalLabels::instruction($type), $type) . '</div>' . $rows;
    }

    private function format(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_array($value)) {
            return (string) json_encode($value);
        }

        return (string) $value;
    }
}
