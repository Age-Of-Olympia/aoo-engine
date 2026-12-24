<?php

namespace App\View;

use App\ReadModel\EquipmentSlots;
use Classes\Str;

/**
 * Bandeau d'équipement porté — thème papier.
 *
 * Rend les objets équipés d'un personnage en « alvéoles » : tuiles
 * parchemin fixes de 46px, creusées dans la feuille (ombre interne),
 * précédées du titre gravé « Équipement » (mêmes petites capitales
 * filetées que les sections de la vue de sélection). Utilisé par la
 * fiche de personnage en panneau (load_infos.php) et par la vue de
 * sélection du plateau sur écrans larges (observe.php + js/hud.js).
 *
 * Les <img> gardent la classe .infos-item et les data-* de la fiche
 * héritée : dans le panneau Personnage, js/infos.js continue d'ouvrir
 * l'aperçu de l'objet au clic ; dans le bandeau de sélection, sans
 * infos.js, elles sont inertes et le title suffit.
 */
final class EquipmentSlotsView
{
    /** Chaîne vide si le personnage ne porte rien. */

    public static function render(int $targetId): string
    {
        $slots = EquipmentSlots::read($targetId);
        if ($slots === []) {
            return '';
        }

        $html = '<div class="equip-strip"><div class="equip-strip-title">Équipement</div><div class="equip-slots">';
        foreach ($slots as $slot) {
            $sheet = $slot['sheet'];
            $wear = $slot['wear'] === null ? '' : '<span class="equip-wear equip-wear--' . $slot['wear']['level'] . '">'
                . '<span class="equip-wear-fill" style="width:' . $slot['wear']['pct'] . '%"></span></span>';
            $html .= '<span class="equip-slot' . (($slot['wear']['level'] ?? '') === 'broken' ? ' equip-slot--broken' : '') . '">'
                . '<img
                    class="infos-item"
                    data-id="' . $slot['itemId'] . '"
                    data-name="' . $sheet['name'] . '"
                    data-n="' . $sheet['n'] . '"
                    data-text="' . $sheet['text'] . '"
                    data-price="' . $sheet['price'] . '"
                    data-type="' . $sheet['type'] . '"
                    data-img="' . $sheet['img'] . '"
                    data-caracs="' . htmlspecialchars($sheet['caracs'], ENT_QUOTES) . '"
                    title="' . htmlspecialchars($slot['title'], ENT_QUOTES) . '"
                    alt="' . htmlspecialchars($slot['alt'], ENT_QUOTES) . '"
                    src="' . $slot['image'] . '" />'
                . $wear
                . ($slot['kept'] ? '<span class="equip-kept ra ra-ankh" aria-hidden="true"></span>' : '')
                . '</span>';
        }

        return Str::minify($html . '</div></div>');
    }

}
