<?php

namespace App\View\Action;

use App\Entity\Action;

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
    /** @var list<string> */
    private const TREE_CATEGORIES = ['melee', 'distance', 'magic', 'stealth', 'survival', 'spell'];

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

    public function toneForAction(Action $action): ?string
    {
        $categoryParts = explode('-', (string) $action->getCategory(), 2);

        return match ($categoryParts[1] ?? '') {
            'off' => 'offensive',
            'support' => 'blessing',
            'buff' => 'defensive',
            'curse' => 'curse',
            default => match ($action->getType()) {
                'heal' => 'blessing',
                'buff' => 'defensive',
                default => null,
            },
        };
    }

    /** Spells and techniques are drawn on a plate, any other action as its bare glyph. */
    public function hasPlate(Action $action): bool
    {
        $tree = explode('-', (string) $action->getCategory(), 2)[0];

        return $tree === 'spell'
            || in_array($action->getType(), ['spell', 'heal', 'technique'], true)
            || ($action->getType() === 'buff' && in_array($tree, self::TREE_CATEGORIES, true));
    }

    /** Renders the compact tree, level and effect-type marks used in the action bar. */
    public function forActionBar(Action $action): string
    {
        $categoryParts = explode('-', (string) $action->getCategory(), 2);
        $tree = $categoryParts[0];
        $actionType = $action->getType();
        $isSpell = $tree === 'spell' || in_array($actionType, ['spell', 'heal'], true);

        if (!$this->hasPlate($action)) {
            return $this->forAction($action, 'span');
        }

        if (!in_array($tree, self::TREE_CATEGORIES, true)) {
            $tree = $isSpell ? 'spell' : 'technique';
        }

        $tone = $this->toneForAction($action);

        $classes = ['action-bar-icon', 'action-bar-icon--tree-' . $tree];
        if ($tone !== null) {
            $classes[] = 'action-bar-icon--type-' . $tone;
        }

        $sourceLabel = $isSpell ? 'Sort' : 'Technique';
        $treeLabel = match ($tree) {
            'melee' => 'Mêlée',
            'distance' => 'Distance',
            'magic' => 'Magie',
            'stealth' => 'Furtivité',
            'survival' => 'Survie',
            'spell' => 'Sorts',
            default => 'Technique',
        };
        $toneLabel = match ($tone) {
            'offensive' => 'offensif',
            'blessing' => 'bénédiction',
            'defensive' => 'défensif',
            'curse' => 'malédiction',
            default => null,
        };
        $ariaLabel = implode(' · ', array_filter([
            $action->getDisplayName(),
            $sourceLabel,
            'Niveau ' . $action->getLevel(),
            $treeLabel,
            $toneLabel,
        ]));

        $classAttr = htmlspecialchars(implode(' ', $classes), ENT_QUOTES, 'UTF-8');
        $labelAttr = htmlspecialchars($ariaLabel, ENT_QUOTES, 'UTF-8');
        $glyph = $this->render($action->getIcon(), $action->getIconColor(), 'span', ['action-bar-icon__glyph']);
        $levelBadge = $action->getLevel() > 0
            ? '<span class="action-bar-icon__level" aria-hidden="true">' . $action->getLevel() . '</span>'
            : '';

        return '<span class="' . $classAttr . '" role="img" aria-label="' . $labelAttr . '">'
            . '<span class="action-bar-icon__plate">' . $glyph . '</span>'
            . $levelBadge
            . '</span>';
    }
}
