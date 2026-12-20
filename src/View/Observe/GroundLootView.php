<?php

namespace App\View\Observe;

use App\Service\Observe\CellContents;
use Classes\Player;

/**
 * Bourse au sol d'une case (piles map_items + instances) pour le
 * panneau d'observation — extrait d'observe.php (ménage n°2), données
 * via CellContents::loot, que lit aussi le nouveau plateau.
 *
 * Sur SA PROPRE case, un bouton Ramasser direct (géré par
 * js/observe.js) ; ailleurs, le rappel marche-dessus.
 */
final class GroundLootView
{
    public static function render(Player $player, int $x, int $y, object $coords): void
    {
        $loot = CellContents::loot($player, $x, $y, (int) $coords->z, (string) $coords->plan);
        if ($loot === null) {
            return;
        }
        $e = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');

        /* On one's own tile, every LINE takes alone — the wood without
         * the barrel; the sweep button stays for the greedy hand. */
        $lineButton = static fn (string $attr, int $id): string => $loot['onOwnCell']
            ? ' <button class="ground-take" ' . $attr . '="' . $id . '" title="Ramasser cette ligne">'
                . '<span class="ra ra-hand"></span></button>'
            : '';

        echo '<div class="case-infos">';
        echo '<img src="img/tiles/loot.png" title="Bourse" />';
        /* One .ground-line per row: a flex line pushes the take button to
         * the end, whatever the name length (css/hud.css). */
        echo '<div class="text"><b>Au sol :</b><br />';
        foreach ($loot['stacks'] as $stack) {
            echo '<div class="ground-line"><img src="' . $e($stack['image']) . '" style="max-height:22px;vertical-align:middle;" alt="" /> '
                . $e($stack['label']) . ' x' . $stack['n']
                . $lineButton('data-item', $stack['itemId']) . '</div>';
        }
        foreach ($loot['exemplars'] as $exemplar) {
            $state = $exemplar['broken']
                ? ' — <font color="red"><b>brisé</b></font>'
                : ' — durabilité ' . $exemplar['durability'] . '/' . $exemplar['durabilityMax'];
            echo '<div class="ground-line"><img src="' . $e($exemplar['image']) . '" style="max-height:22px;vertical-align:middle;" alt="" /> '
                . $e($exemplar['label']) . $state
                . $lineButton('data-instance', $exemplar['instanceId']) . '</div>';
        }

        /* Le bouton n'apparaît que sur SA case : ramasser demande d'être
         * dessus. Ailleurs, on dit où aller. */
        if ($loot['onOwnCell']) {
            /* action--direct : échappe au cycle en deux temps de
             * js/observe.js — un clic ramasse, point. */
            echo '<button class="action action--direct" id="pickup-own-tile">'
                . '<span class="ra ra-hand"></span> <span class="action-name">Tout ramasser</span></button>';
        } else {
            echo '<sup>Allez sur la case pour pouvoir ramasser.</sup>';
        }
        echo '</div></div>';
    }
}
