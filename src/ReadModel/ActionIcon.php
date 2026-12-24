<?php

namespace App\ReadModel;

use App\Entity\Action;
use App\ReadModel\ActionIconPalette;

/** An action's icon: its glyph, and the plate that says what kind of action it is. */
final class ActionIcon
{
    /** @var list<string> */
    private const TREE_CATEGORIES = ['melee', 'distance', 'magic', 'stealth', 'survival', 'spell'];

    /**
     * An action's icon as data: its glyph and colour, and for a spell or a
     * technique the plate the action bar draws around it (tree, effect
     * type, level), with the label read aloud.
     *
     * @return array{glyph: string, color: ?string, plate: ?array{tree: string, tone: ?string, level: int, label: string}}
     */
    public static function of(Action $action): array
    {
        return [
            'glyph' => (string) $action->getIcon(),
            'color' => ActionIconPalette::hex($action->getIconColor()),
            'plate' => self::plate($action),
        ];
    }

    /** What an action does (offensive, blessing, defensive, curse), from its category, else its type: the colour it wears. */
    public static function tone(Action $action): ?string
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

    /**
     * The plate of a spell or a technique: its tree, effect type and
     * level; null for any other action, drawn as its bare glyph.
     *
     * @return ?array{tree: string, tone: ?string, level: int, label: string}
     */
    public static function plate(Action $action): ?array
    {
        $categoryParts = explode('-', (string) $action->getCategory(), 2);
        $tree = $categoryParts[0];
        $ormType = $action->getType();
        $isSpell = $tree === 'spell' || in_array($ormType, ['spell', 'heal'], true);
        $isTechnique = !$isSpell && (
            $ormType === 'technique'
            || ($ormType === 'buff' && in_array($tree, self::TREE_CATEGORIES, true))
        );

        if (!$isSpell && !$isTechnique) {
            return null;
        }

        if (!in_array($tree, self::TREE_CATEGORIES, true)) {
            $tree = $isSpell ? 'spell' : 'technique';
        }

        $tone = self::tone($action);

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

        return [
            'tree' => $tree,
            'tone' => $tone,
            'level' => (int) $action->getLevel(),
            'label' => implode(' · ', array_filter([
                $action->getDisplayName(),
                $isSpell ? 'Sort' : 'Technique',
                'Niveau ' . $action->getLevel(),
                $treeLabel,
                $toneLabel,
            ])),
        ];
    }
}
