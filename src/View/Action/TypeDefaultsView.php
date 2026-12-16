<?php

namespace App\View\Action;

use App\Action\Schema\TechnicalLabels;
use App\Trait\EscapesHtmlTrait;
use App\Entity\ActionOutcome;

/**
 * The "type defaults" editor body: a type picker plus the outcomes the selected
 * action type owns (e.g. an attack's adrenaline), edited with the workbench's
 * {@see OutcomeEditorView}; this wraps it in the type rail + tabs layout and
 * slots in the injected Préconditions/XP/Journal tabs.
 */
final class TypeDefaultsView
{
    use EscapesHtmlTrait;

    private ParameterFieldsView $fields;
    private WorkbenchListHeaderView $listHeader;

    public function __construct(
        ?ParameterFieldsView $fields = null,
        ?WorkbenchListHeaderView $listHeader = null,
    ) {
        $this->fields = $fields ?? new ParameterFieldsView();
        $this->listHeader = $listHeader ?? new WorkbenchListHeaderView();
    }

    /**
     * @param string                            $treeRail         pre-rendered ActionTypeTreeView rail
     * @param array<int, ActionOutcome>         $outcomes         the outcomes the type owns
     * @param array<int, string>                $instructionTypes available instruction types
     * @param array<int, array{label: string, html: string}> $extraTabs additional tabs (XP, Journal, Préconditions) shown beside the outcomes
     */
    public function render(
        string $selectedType,
        string $treeRail,
        array $outcomes,
        array $instructionTypes,
        string $csrfTokenField,
        array $extraTabs = [],
    ): string {
        $form = '<form method="post" action="/admin/action-type-save.php" class="wb-form">'
            . $csrfTokenField
            . '<input type="hidden" name="type_key" value="' . $this->esc($selectedType) . '">'
            . OutcomeEditorView::forType($this->fields)->render(
                'Résultats du type « ' . TechnicalLabels::actionType($selectedType) . ' »',
                $outcomes,
                $instructionTypes,
            )
            . $this->fields->traitDatalist()
            . '<div class="wb-form-actions"><button type="submit" class="btn btn-primary">Enregistrer</button></div>'
            . '</form>';

        // Outcomes + the injected XP/Journal/Préconditions sections become tabs
        // so the wide column shows one config area at a time.
        $tabs = array_merge([['label' => 'Résultats', 'html' => $form]], array_values($extraTabs));

        // The export lives at the top of the left column (a wb-list-header, same
        // component the action/passive workbenches use) instead of floating above
        // the layout.
        $listHeader = $this->listHeader->render('', 'action-type', 'Exporter les défauts par type');

        return '<div class="wb"><div class="wb-col"><div class="wb-col-head">Types d\'action</div>'
            . '<div class="wb-col-body">' . $listHeader . $treeRail . '</div></div>'
            . '<div class="wb-col"><div class="wb-col-body">' . $this->tabs($tabs) . '</div></div></div>';
    }

    /**
     * A tab bar + panels; the first tab is active. Switching is handled client-side
     * (admin/js/action-type-defaults.js), which also remembers the last tab across
     * the save → redirect.
     *
     * @param array<int, array{label: string, html: string}> $tabs
     */
    private function tabs(array $tabs): string
    {
        $bar = '';
        $panels = '';
        foreach ($tabs as $index => $tab) {
            $active = $index === 0;
            $bar .= '<button type="button" class="nav-link' . ($active ? ' active' : '') . '" data-tab="' . $index . '">'
                . $this->esc($tab['label']) . '</button>';
            $panels .= '<div class="wb-tabpanel" data-tab="' . $index . '"' . ($active ? '' : ' hidden') . '>' . $tab['html'] . '</div>';
        }

        return '<div class="nav-tabs wb-tabbar" role="tablist">' . $bar . '</div>' . $panels;
    }

}
