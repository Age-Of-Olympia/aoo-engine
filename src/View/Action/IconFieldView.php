<?php

namespace App\View\Action;

use App\ReadModel\ActionIconPalette;
use App\Service\Action\IconCatalog;
use App\Trait\EscapesHtmlTrait;

/**
 * The action icon field: a trigger showing the current icon, a hidden input that
 * carries the value, a popover the client fills with a searchable grid of the
 * available icons (window.WB_ICONS, emitted once by the page), and a
 * row of colour swatches (the curated {@see ActionIconPalette}). Shared by the
 * create form, the config tab and the effects admin — assets in
 * admin/js/icon-picker.js + admin/css/icon-picker.css.
 *
 * $withColor: entities without an icon colour column (effects) skip the
 * swatch row entirely rather than posting a stray colour field.
 */
final class IconFieldView
{
    use EscapesHtmlTrait;

    public function render(string $current, string $name = 'icon', ?string $currentColor = null, string $colorName = 'icon_color', bool $withColor = true): string
    {
        $current = trim($current);
        $label = $current !== '' ? $current : 'Choisir une icône';

        return '<div class="wb-icon-field" data-icon-picker>'
            . '<button type="button" class="wb-icon-trigger" aria-expanded="false">'
            . '<span class="wb-icon-preview">' . (new ActionIconView())->render($current, $currentColor) . '</span>'
            . '<span class="wb-icon-label">' . $this->esc($label) . '</span>'
            . '</button>'
            . '<input type="hidden" class="wb-icon-input" name="' . $this->esc($name) . '" value="' . $this->esc($current) . '">'
            . '<div class="wb-icon-pop" hidden>'
            . '<select class="wb-icon-source wb-icon-search" aria-label="Collection d’icônes">'
            . '<option value="">Toutes les collections</option>'
            . '<option value="ra-">RPG Awesome</option>'
            . '<option value="gi-">Game-icons.net</option>'
            . '<option value="fai-">Font Awesome Free</option>'
            . '<option value="tbi-">Tabler Icons</option>'
            . '<option value="shi-">Shikashi’s Fantasy Icons</option>'
            . (in_array('/css/raven-icons.css', IconCatalog::stylesheetPaths(), true)
                ? '<option value="rvn-">Raven Fantasy Icons</option>' : '')
            . '</select>'
            . '<input type="search" class="wb-icon-search" placeholder="Rechercher une icône…"'
            . ' aria-label="Rechercher une icône" autocomplete="off">'
            . '<div class="wb-icon-grid"></div>'
            . '<p class="wb-icon-empty" role="status" hidden>Aucune icône trouvée.</p>'
            . '<button type="button" class="btn btn-sm wb-icon-more" hidden>Afficher plus</button>'
            . ' <a href="/css/icon-credits.html">Crédits des icônes</a>'
            . '</div>'
            . ($withColor ? $this->colorSwatches($colorName, $currentColor, $current) : '')
            . '</div>';
    }

    private function colorSwatches(string $name, ?string $currentColor, string $icon): string
    {
        $swatches = $this->swatch($name, '', 'Défaut', null, $currentColor);
        foreach (ActionIconPalette::all() as $token => $info) {
            $swatches .= $this->swatch($name, (string) $token, $info['label'], $info['hex'], $currentColor);
        }

        $pixelArt = str_starts_with($icon, 'shi-') || str_starts_with($icon, 'rvn-');

        return '<div class="wb-icon-colors" role="radiogroup" aria-label="Couleur de l\'icône"'
            . ($pixelArt ? ' hidden' : '') . '>' . $swatches . '</div>'
            . '<small class="wb-icon-original-colors"' . ($pixelArt ? '' : ' hidden')
            . '>Cette icône conserve ses couleurs d’origine.</small>';
    }

    private function swatch(string $name, string $token, string $label, ?string $hex, ?string $currentColor): string
    {
        $checked = $token === ($currentColor ?? '') ? ' checked' : '';
        $dot = $hex !== null
            ? '<span class="wb-color-dot" style="background:' . $hex . '"></span>'
            : '<span class="wb-color-dot wb-color-dot--default"></span>';

        return '<label class="wb-color-swatch" title="' . $this->esc($label) . '">'
            . '<input type="radio" name="' . $this->esc($name) . '" value="' . $this->esc($token) . '"'
            . ($hex !== null ? ' data-hex="' . $hex . '"' : '') . $checked . '>'
            . $dot . '</label>';
    }

}
