<?php

namespace App\View\Action;

use App\Action\Schema\TechnicalLabels;
use App\Trait\RendersInheritanceBannerTrait;
use App\Trait\RendersOptionsTrait;
use App\Service\Action\Xp\XpCalculatorRegistry;

/**
 * The XP-rule editor for one action type, on the type-defaults page: a mode
 * select plus an integer input per knob of the current mode. Switching mode and
 * saving reloads with that mode's knobs. Posts to /admin/action-type-xp-save.php.
 */
final class TypeXpEditorView
{
    use RendersOptionsTrait;
    use RendersInheritanceBannerTrait;

    private XpCalculatorRegistry $calculators;

    /** Friendly labels for the param keys (fallback: the raw key). */
    private const LABELS = [
        'actorSuccess' => 'Acteur (succès)',
        'actorFail' => 'Acteur (échec)',
        'targetSuccess' => 'Cible (succès)',
        'targetFail' => 'Cible (échec)',
        'base' => 'Base',
        'baseNonZero' => 'Base non nulle (1 A ou plus)',
        'perAction' => 'Gain par action dépensée',
        'baseZero' => 'Base nulle (0 A)',
        'min' => 'Minimum',
        'reducedXp' => 'XP réduit (même faction / inactif)',
        'diffCap' => 'Écart de rang max',
        'cap' => 'Plafond',
        'energieHighBonus' => "Bonus énergie (> 2)",
        'energieAnyBonus' => 'Bonus énergie (> 0)',
        'rankBonus' => 'Bonus rang inférieur',
        'structureBase' => 'Structure : base',
        'structureEnergieHighBonus' => 'Structure : bonus énergie (> 2)',
        'structureEnergieAnyBonus' => 'Structure : bonus énergie (> 0)',
        'structureRankBonus' => 'Structure : bonus rang inférieur',
    ];

    private const MODE_LABELS = [
        'fixed' => 'Fixe (récompense)',
        'linear' => 'Linéaire',
        'attack' => 'Combat (rang/faction)',
        'steal' => 'Vol (plafonné)',
        'train' => 'Entraînement (énergie)',
    ];

    public function __construct(?XpCalculatorRegistry $calculators = null)
    {
        $this->calculators = $calculators ?? new XpCalculatorRegistry();
    }

    /**
     * @param array<string, int> $params       the effective mode's params
     * @param ?string            $inheritedFrom the ancestor type this is inherited from, or null when it's the type's own rule
     */
    public function render(string $typeKey, string $mode, array $params, string $csrfTokenField, ?string $inheritedFrom = null, ?string $overriddenParent = null): string
    {
        $modeMap = [];
        foreach ($this->calculators->modes() as $value) {
            $modeMap[$value] = self::MODE_LABELS[$value] ?? $value;
        }
        $modeOptions = $this->options($modeMap, $mode);

        $fields = '';
        foreach ($params as $key => $value) {
            $label = self::LABELS[$key] ?? $key;
            $fields .= '<label class="wb-field"><span>' . $this->esc($label) . '</span>'
                . '<input class="form-control" type="number" name="params[' . $this->esc($key) . ']" value="' . (int) $value . '"></label>';
        }

        return '<form method="post" action="/admin/action-type-xp-save.php" class="wb-form wb-xp">'
            . $csrfTokenField
            . '<input type="hidden" name="type_key" value="' . $this->esc($typeKey) . '">'
            . '<div class="wb-section-title">Expérience « ' . $this->esc(TechnicalLabels::actionType($typeKey)) . ' »</div>'
            . $this->inheritanceBanner($typeKey, $inheritedFrom, $overriddenParent)
            . '<label class="wb-field"><span>Mode</span><select class="form-control" name="mode">' . $modeOptions . '</select></label>'
            . '<p class="wb-muted">Changer le mode puis enregistrer affiche ses paramètres.</p>'
            . ($mode === XpCalculatorRegistry::MODE_LINEAR
                ? '<p class="wb-muted">Dès 1 A dépensée, le personnage gagne la base non nulle et le gain par action pour chaque A dépensée. À 0 A, seule la base nulle est accordée.</p>'
                : '')
            . '<div class="wb-grid">' . $fields . '</div>'
            . '<div class="wb-form-actions"><button type="submit" class="btn btn-primary">Enregistrer l\'XP</button></div>'
            . '</form>';
    }
}
