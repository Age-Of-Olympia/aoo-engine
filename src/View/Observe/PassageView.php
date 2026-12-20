<?php

namespace App\View\Observe;

use App\Service\Observe\CellContents;
use Classes\Player;

/**
 * Le passage sous ses pieds (déclencheur `tp` de SA case) : un bouton
 * pour l'emprunter à nouveau.
 *
 * Un escalier se prend en marchant dessus — mais l'arrivée d'un
 * escalier EST sa case (seule case au sol creusé d'une mine vierge,
 * View::get_free_coords_id_arround) : une fois dessus, aucun pas ne
 * repasse par le déclencheur, et l'on restait coincé en bas. Le bouton
 * rejoue le même déplacement vers sa propre case (go.php, distance 0) :
 * les déclencheurs de la case se déclenchent, le tp emmène.
 */
final class PassageView
{
    public static function render(Player $player, int $x, int $y, object $coords): void
    {
        $label = CellContents::passage($player, $x, $y, (int) $coords->z, (string) $coords->plan);
        if ($label === null) {
            return;
        }

        echo '<div class="case-infos"><div class="text">'
            . '<button class="action action--direct" id="take-passage" data-coords="' . $x . ',' . $y . '">'
            . '<span class="ra ra-hole-ladder"></span> <span class="action-name">' . $label . '</span></button>'
            . '</div></div>';
    }
}
