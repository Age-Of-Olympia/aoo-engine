<?php

namespace App\View\Action;

use App\ReadModel\ActionIconPalette;
use App\ReadModel\ActionIcon;
use App\Entity\Action;
use App\Entity\ActionPassive;

/**
 * The single place that turns an action icon (a catalogue class + an optional colour
 * token) into HTML. Every site that shows an action icon — the in-game action
 * buttons, the observe panel, the spell tree, the admin workbench — renders
 * through here, so the markup stays consistent and a colour added in the editor
 * shows up everywhere for free.
 *
 * The colour resolves through {@see ActionIconPalette} (token → allowlisted hex),
 * so an admin-set value can never inject style into the player-facing combat log.
 */
final class ActionIconView
{

    /**
     * @param string             $icon       the catalogue icon class
     * @param string|null        $colorToken a palette token, or null for default
     * @param string             $tag        wrapper element ('i' modern, 'span' legacy)
     * @param array<int, string> $classes    extra CSS classes (e.g. 'wb-item-icon')
     */
    public function render(string $icon, ?string $colorToken = null, string $tag = 'i', array $classes = []): string
    {
        $classAttr = htmlspecialchars(
            trim('ra ' . $icon . ($classes !== [] ? ' ' . implode(' ', $classes) : '')),
            ENT_QUOTES,
            'UTF-8'
        );

        $hex = ActionIconPalette::hex($colorToken);
        $style = $hex !== null ? ' style="color:' . $hex . '"' : '';

        return '<' . $tag . ' class="' . $classAttr . '"' . $style . '></' . $tag . '>';
    }

    /**
     * @param array<int, string> $classes
     */
    public function forAction(Action $action, string $tag = 'i', array $classes = []): string
    {
        return $this->render($action->getIcon(), $action->getIconColor(), $tag, $classes);
    }

    /**
     * Passives have no stored icon. Use the same glyph per type in the tree and workbench.
     * @param list<string> $classes
     */
    public function forPassive(ActionPassive $passive, string $tag = 'i', array $classes = []): string
    {
        $icon = match ($passive->getType()) {
            'att' => 'ra-sword',
            'def' => 'ra-shield',
            'mixte' => 'ra-crossed-swords',
            default => 'ra-aura',
        };

        return $this->render($icon, null, $tag, $classes);
    }

    /** Renders the compact tree, level and effect-type marks used in the action bar. */
    public function forActionBar(Action $action): string
    {
        $plate = ActionIcon::plate($action);
        if ($plate === null) {
            return $this->forAction($action, 'span');
        }

        $classes = ['action-bar-icon', 'action-bar-icon--tree-' . $plate['tree']];
        if ($plate['tone'] !== null) {
            $classes[] = 'action-bar-icon--type-' . $plate['tone'];
        }
        $classAttr = htmlspecialchars(implode(' ', $classes), ENT_QUOTES, 'UTF-8');
        $labelAttr = htmlspecialchars($plate['label'], ENT_QUOTES, 'UTF-8');
        $glyph = $this->render($action->getIcon(), $action->getIconColor(), 'span', ['action-bar-icon__glyph']);
        $levelBadge = $plate['level'] > 0
            ? '<span class="action-bar-icon__level" aria-hidden="true">' . $plate['level'] . '</span>'
            : '';

        return '<span class="' . $classAttr . '" role="img" aria-label="' . $labelAttr . '">'
            . '<span class="action-bar-icon__plate">' . $glyph . '</span>'
            . $levelBadge
            . '</span>';
    }
}
