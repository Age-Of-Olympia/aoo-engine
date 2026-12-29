<?php

namespace App\View\Observe;

use App\ReadModel\MonsterSigns;
use Classes\Player;

/** The signs of a monster (MonsterSigns) on the current board: a mark over it, the same before its name on its card. */
final class MonsterMarkView
{
    /** The mark, inside the cell whose corner is given, at its top right. */
    public static function onBoard(string $spriteId, int $x, int $y, ?string $key): string
    {
        $mark = MonsterSigns::mark($key);

        return $mark === null ? '' : '<text id="' . $spriteId . '-mark" x="' . ($x + 47) . '" y="' . ($y + ($mark['isIcon'] ? 20 : 17)) . '" text-anchor="end"'
            . ($mark['isIcon'] ? ' font-size="19" font-family="RPGAwesome"' : ' font-size="20" font-weight="bold"')
            . ' fill="' . $mark['color'] . '" stroke="#fff" stroke-width="3" paint-order="stroke" pointer-events="none">' . $mark['glyph'] . '</text>';
    }

    /** Goes before the name, whose end is cut on a narrow screen. */
    public static function onCard(Player $viewer, int $id): string
    {
        $signs = implode('', array_map(
            static fn (array $sign): string => '<span class="' . $sign['icon'] . '" style="' . ($sign['color'] === '' ? '' : 'color:' . $sign['color'] . ';font-weight:bold')
                . '" role="img" title="' . $sign['label'] . '" aria-label="' . $sign['label'] . '">' . $sign['glyph'] . '</span>',
            MonsterSigns::onCard($viewer, $id)
        ));

        return $signs === '' ? '' : '<span class="monster-signs">' . $signs . '</span> ';
    }
}
