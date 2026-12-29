<?php

namespace App\View\Observe;

use App\Service\Observe\CellContents;
use Classes\Player;

/** The carcass on the observed tile: what is left on it, and the button to butcher it, from beside it only. */
final class CarcassView
{
    public static function render(Player $player, int $x, int $y, object $coords): void
    {
        $carcass = CellContents::carcass($player, $x, $y, (int) $coords->z, (string) $coords->plan);
        if ($carcass === null) {
            return;
        }

        echo '<div class="case-infos"><div class="text">';
        if ($carcass['withinReach']) {
            echo '<b>Sur la carcasse :</b><br />';
            foreach ($carcass['entries'] as $entry) {
                echo '<div class="ground-line"><img src="' . htmlspecialchars($entry['image'], ENT_QUOTES, 'UTF-8')
                    . '" style="max-height:22px;vertical-align:middle;" alt="" /> ' . htmlspecialchars($entry['label'], ENT_QUOTES, 'UTF-8') . '</div>';
            }
            // action--direct: one click is enough (js/observe.js)
            echo '<button class="action action--direct butcher" data-x="' . $x . '" data-y="' . $y . '">'
                . '<span class="ra ra-bone-knife"></span> <span class="action-name">Dépecer</span></button>';
        } else {
            echo '<sup>Approchez-vous pour dépecer la carcasse.</sup>';
        }
        echo '</div></div>';
    }
}
