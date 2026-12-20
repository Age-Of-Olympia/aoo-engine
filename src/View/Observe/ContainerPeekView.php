<?php

namespace App\View\Observe;

use App\Service\Observe\CellContents;
use Classes\Player;

/**
 * What the tile's containers hold, in the TILE section of the
 * observation panel — beside the ground loot, not among the actions.
 *
 * What is shown follows EntityVisibility::seesContentsOf: open, and
 * from beside it — from anywhere for its own people.
 */
final class ContainerPeekView
{
    public static function render(Player $player, int $x, int $y, object $coords): void
    {
        foreach (CellContents::containers($player, $x, $y, (int) $coords->z, (string) $coords->plan) as $container) {
            echo '<div class="case-infos">';
            echo '<div class="text"><b>Dans ' . htmlspecialchars($container['name'], ENT_QUOTES, 'UTF-8') . ' :</b><br />';
            foreach ($container['entries'] as $entry) {
                echo '<img src="' . htmlspecialchars($entry['image'], ENT_QUOTES, 'UTF-8') . '" style="max-height:22px;vertical-align:middle;" alt="" /> '
                    . htmlspecialchars($entry['label'], ENT_QUOTES, 'UTF-8') . '<br />';
            }
            echo '</div></div>';
        }
    }
}
