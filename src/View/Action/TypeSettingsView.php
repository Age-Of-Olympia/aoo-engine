<?php

namespace App\View\Action;

use App\Trait\RendersOptionsTrait;

/**
 * The "Type" tab of the type-defaults page: the selected type's name, parent
 * and settings, then a form to create a type. Posts to
 * /admin/action-type-settings-save.php and /admin/action-type-create.php.
 */
final class TypeSettingsView
{
    use RendersOptionsTrait;

    /**
     * @param array{parent_key: ?string, label: string, is_abstract: bool, anti_berserk: bool, hide_on_success: bool} $row
     * @param array<string, string> $parentChoices key => label, the type and its subtypes left out
     * @param array<string, string> $allTypes      key => label
     * @param array<string, string> $inherited     flag => label of the parent type that already sets it
     */
    public function render(string $typeKey, array $row, array $parentChoices, array $allTypes, array $inherited, string $csrfTokenField): string
    {
        $edit = '<form method="post" action="/admin/action-type-settings-save.php" class="wb-form">'
            . $csrfTokenField
            . '<input type="hidden" name="type_key" value="' . $this->esc($typeKey) . '">'
            . '<div class="wb-section-title">Type « ' . $this->esc($row['label']) . ' » (' . $this->esc($typeKey) . ')</div>'
            . $this->labelField($row['label'])
            . $this->parentField($parentChoices, $row['parent_key'])
            . $this->checkbox('is_abstract', 'Type de regroupement : aucune action ne peut l\'avoir', $row['is_abstract'])
            . $this->checkbox('anti_berserk', 'Anti-berserk', $row['anti_berserk'], $inherited['anti_berserk'] ?? null)
            . $this->checkbox('hide_on_success', 'Pas de journal quand l\'action réussit', $row['hide_on_success'], $inherited['hide_on_success'] ?? null)
            . '<p class="wb-muted">Les sous-types héritent de ces réglages et des défauts du parent. '
            . 'Le code teste certains types par leur clé (attaque, soutien, sort...) : changer leur parent change aussi ces règles.</p>'
            . '<div class="wb-form-actions"><button type="submit" class="btn btn-primary">Enregistrer le type</button></div>'
            . '</form>';

        $create = '<form method="post" action="/admin/action-type-create.php" class="wb-form">'
            . $csrfTokenField
            . '<div class="wb-section-title">Nouveau type</div>'
            . '<label class="wb-field"><span>Clé</span><input class="form-control" name="type_key" required pattern="[a-z][a-z0-9_]{1,49}"></label>'
            . $this->labelField('')
            . $this->parentField($allTypes, $typeKey)
            . '<p class="wb-muted">La clé ne change plus une fois le type créé.</p>'
            . '<div class="wb-form-actions"><button type="submit" class="btn btn-primary">Créer le type</button></div>'
            . '</form>';

        return $edit . $create;
    }

    private function labelField(string $label): string
    {
        return '<label class="wb-field"><span>Nom</span><input class="form-control" name="label" required maxlength="100" value="' . $this->esc($label) . '"></label>';
    }

    /** @param array<string, string> $choices */
    private function parentField(array $choices, ?string $selected): string
    {
        return '<label class="wb-field"><span>Parent</span><select class="form-control" name="parent_key">'
            . $this->option('', 'Aucun', $selected === null)
            . $this->options($choices, $selected)
            . '</select></label>';
    }

    private function checkbox(string $name, string $label, bool $checked, ?string $inheritedFrom = null): string
    {
        if ($inheritedFrom !== null) {
            $label .= ' (hérité du type « ' . $inheritedFrom . ' »)';
        }

        return '<div><label class="form-check"><input class="form-check-input" type="checkbox" name="' . $name . '" value="1"' . ($checked ? ' checked' : '') . '> '
            . '<span class="form-check-label">' . $this->esc($label) . '</span></label></div>';
    }
}
