<?php

namespace App\View\Action;

use App\Action\Schema\ActionSchemaCatalog;
use App\Action\Schema\TechnicalLabels;
use App\Entity\ActionOutcome;
use App\Entity\OutcomeInstruction;
use App\Enum\OutcomeTarget;
use App\Enum\OutcomeTrigger;
use App\Factory\OutcomeInstructionFactory;
use App\Trait\RendersOptionsTrait;

/**
 * The editor of a list of outcomes (« résultats ») and their instructions,
 * shared by the action workbench and the type-defaults page. It renders INSIDE
 * the page's save form, so nothing here is a <form>: the add/remove buttons use
 * formaction (+ formnovalidate) to post to the endpoints while reusing the save
 * form's csrf_token and owner field. The add-instruction select is named per
 * outcome (instruction_type_<id>) so they don't collide in that one form.
 */
final class OutcomeEditorView
{
    use RendersOptionsTrait;

    private const ADD_LABELS = [
        OutcomeTrigger::Success->value => '+ Résultat en cas de succès',
        OutcomeTrigger::Failure->value => '+ Résultat en cas d\'échec',
        OutcomeTrigger::Always->value => '+ Résultat dans tous les cas',
    ];

    private const TRIGGER_BADGES = [
        OutcomeTrigger::Success->value => 'badge-success',
        OutcomeTrigger::Failure->value => 'badge-danger',
        OutcomeTrigger::Always->value => 'badge-info',
    ];

    private ActionSchemaCatalog $catalog;

    /**
     * @param string                    $endpointPrefix start of the add/remove endpoint URLs
     * @param array<int, OutcomeTarget> $receivers      the "applies to" choices
     */
    private function __construct(
        private ParameterFieldsView $fields,
        private string $endpointPrefix,
        private array $receivers,
    ) {
        $this->catalog = new ActionSchemaCatalog();
    }

    public static function forAction(ParameterFieldsView $fields): self
    {
        return new self($fields, '/admin/action-', [OutcomeTarget::Target, OutcomeTarget::Self, OutcomeTarget::Both]);
    }

    /** "Sur soi ou la cible" says what an action can aim at, so a type doesn't offer it. */
    public static function forType(ParameterFieldsView $fields): self
    {
        return new self($fields, '/admin/action-type-', ActionOutcome::TYPE_RECEIVERS);
    }

    /**
     * @param iterable<ActionOutcome> $outcomes
     * @param array<int, string>      $instructionTypes the instruction types to add
     */
    public function render(string $title, iterable $outcomes, array $instructionTypes): string
    {
        $blocks = '';
        foreach ($outcomes as $outcome) {
            $blocks .= $this->block($outcome, $instructionTypes);
        }

        return '<div class="wb-section-title wb-section-title--row">' . $this->esc($title) . $this->addOutcomeControls() . '</div>'
            . ($blocks === '' ? '<p class="wb-muted">Aucun résultat.</p>' : '')
            . '<div class="wb-grid">' . $blocks . '</div>';
    }

    /**
     * When the outcome runs, as a badge. Also used by the read-only view.
     */
    public static function triggerBadge(OutcomeTrigger $trigger): string
    {
        return '<span class="badge ' . self::TRIGGER_BADGES[$trigger->value] . '">' . $trigger->label() . '</span>';
    }

    private function addOutcomeControls(): string
    {
        $buttons = '';
        foreach (self::ADD_LABELS as $trigger => $label) {
            $buttons .= '<button type="submit" class="btn btn-sm btn-default" name="runs_on" value="' . $trigger . '"'
                . ' formaction="' . $this->endpointPrefix . 'outcome-add.php" formnovalidate>' . $label . '</button>';
        }

        return '<div class="wb-add">' . $buttons . '</div>';
    }

    /**
     * @param array<int, string> $instructionTypes
     */
    private function block(ActionOutcome $outcome, array $instructionTypes): string
    {
        $id = (int) $outcome->getId();
        $instructions = '';
        foreach ($outcome->getInstructions() as $instruction) {
            $instructions .= $this->instruction($instruction);
        }

        return '<div class="wb-block"><div class="wb-block-head">Résultat ' . self::triggerBadge($outcome->getTrigger())
            . ' ' . $this->targetToggle($id, $outcome->getApplyTo())
            . ($outcome->getName() ? ' <code class="wb-chip">' . $this->esc($outcome->getName()) . '</code>' : '')
            . $this->removeButton('outcome', $id, 'Retirer ce résultat et ses instructions ?') . '</div>'
            . '<div class="wb-block-body">'
            . ($instructions === '' ? '<p class="wb-muted">Aucune instruction.</p>' : $instructions)
            . $this->addInstructionControls($id, $instructionTypes)
            . '</div></div>';
    }

    private function instruction(OutcomeInstruction $instruction): string
    {
        $id = (int) $instruction->getId();
        $type = OutcomeInstructionFactory::typeOf($instruction);

        return '<div class="wb-inst-name">' . $this->labelWithCode(TechnicalLabels::instruction($type), $type)
            . $this->removeButton('instruction', $id, 'Retirer cette instruction ?') . '</div>'
            . $this->fields->render(
                $this->catalog->schemaForOutcomeInstruction($type),
                $instruction->getParameters() ?? [],
                'inst[' . $id . ']',
                'inst_raw[' . $id . ']',
            );
    }

    /**
     * The "applies to" picker of an outcome, saved with the rest of the form.
     * On an action it also drives the derived targeting scope.
     */
    private function targetToggle(int $outcomeId, OutcomeTarget $applyTo): string
    {
        $options = '';
        foreach ($this->receivers as $receiver) {
            $options .= $this->option($receiver->value, $receiver->label(), $receiver === $applyTo);
        }

        return '<select class="wb-outcome-target" name="outcome_apply_to[' . $outcomeId . ']" title="Sur qui s\'applique ce résultat">'
            . $options . '</select>';
    }

    /**
     * @param array<int, string> $types
     */
    private function addInstructionControls(int $outcomeId, array $types): string
    {
        return '<div class="wb-add">'
            . '<select class="form-control" name="instruction_type_' . $outcomeId . '">' . $this->labeledOptions($types, TechnicalLabels::instruction(...)) . '</select>'
            . '<button type="submit" class="btn btn-sm btn-default" name="outcome_id" value="' . $outcomeId . '"'
            . ' formaction="' . $this->endpointPrefix . 'instruction-add.php" formnovalidate>+ Instruction</button>'
            . '</div>';
    }

    /**
     * @param 'outcome'|'instruction' $what
     */
    private function removeButton(string $what, int $id, string $confirm): string
    {
        return '<button type="submit" class="wb-remove-btn" name="' . $what . '_id" value="' . $id . '"'
            . ' formaction="' . $this->endpointPrefix . $what . '-remove.php" formnovalidate'
            . ' data-confirm="' . $this->esc($confirm) . '" title="Retirer">&times;</button>';
    }
}
