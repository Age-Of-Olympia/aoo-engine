<?php

namespace App\View\Observe;

use App\Board\BoardImages;
use App\Monster\Carcasses;
use Classes\Player;

/** The carcass on the observed tile: what is left on it, and the button to butcher it, from beside it only. */
final class CarcassView
{
    public static function render(Player $player, int $x, int $y, object $coords): void
    {
        $cell = (object) ['x' => $x, 'y' => $y, 'z' => (int) $coords->z, 'plan' => (string) $coords->plan];
        $carcasses = new Carcasses();
        $carcass = $carcasses->at($cell);
        if ($carcass === null) {
            return;
        }

        echo '<div class="case-infos"><div class="text">';
        if (Carcasses::isWithinReach($player->coords, $cell)) {
            echo '<b>Sur la carcasse :</b><br />';
            foreach ($carcasses->contentsOf($carcass['id']) as $stack) {
                echo '<div class="ground-line"><img src="' . htmlspecialchars(BoardImages::exemplarSprite($stack['name'], $stack['name']), ENT_QUOTES, 'UTF-8')
                    . '" style="max-height:22px;vertical-align:middle;" alt="" /> ' . htmlspecialchars(Carcasses::label($stack), ENT_QUOTES, 'UTF-8') . '</div>';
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
