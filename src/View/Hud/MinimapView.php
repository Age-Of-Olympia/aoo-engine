<?php

namespace App\View\Hud;

use App\ReadModel\Minimap;
use App\Service\ViewService;
use Classes\Player;
use Classes\Str;

/**
 * Case minimap du HUD (coin bas-gauche de la grille).
 *
 * Réutilise les couches PNG pré-générées (ViewService::getGlobalMap /
 * getLocalMap — simples glob, aucun rendu GD) : carte du monde sur le
 * plan monde, carte locale ailleurs.
 *
 * Les couches joueurs GD restent volontairement exclues : les produire
 * coûte un rendu d'image par joueur et par affichage du HUD. Les
 * personnages sont donc des repères CSS posés en pourcentages — mais
 * décidés par LES MÊMES règles de visibilité que ces couches
 * (ViewService::visiblePlayers), pas par une seconde lecture. Le bloc
 * reste un repère cliquable vers map.php, pas une carte temps réel.
 */
final class MinimapView
{

    public static function render(Player $player): void
    {
        $data = Minimap::of($player);

        ob_start();

        echo '<div id="hud-minimap">';
        if ($data['status'] !== null) {
            echo '<div class="hud-minimap-divine-status">'
                . htmlspecialchars($data['status'], ENT_QUOTES, 'UTF-8') . '</div>';
        }
        $map = $data['map'];
        if ($map === null) {
            self::placeholder();
        } else {
            $marker = '';
            // Oneself last: markers stack in flow order, the player stays over another on the same spot
            foreach ($map['others'] as $other) {
                $marker .= '<span class="hud-minimap-player'
                    . ($other['known'] ? '' : ' hud-minimap-player--far')
                    . '" style="left: ' . $other['x'] . '%; top: ' . $other['y']
                    . '%; --minimap-race: ' . htmlspecialchars($other['color'], ENT_QUOTES, 'UTF-8') . ';"></span>';
            }
            if ($map['me'] !== null) {
                $marker .= '<span class="hud-minimap-me" title="Vous êtes ici" style="left: '
                    . $map['me']['x'] . '%; top: ' . $map['me']['y'] . '%;"></span>';
            }
            $images = implode('', array_map(static fn (string $src): string => '<img src="' . $src . '" alt="" />', $map['layers']));

            /* data-ratio : js/hud.js dimensionne le wrapper pour tenir
             * dans la case en conservant la proportion de l'image, afin
             * que le marqueur en pourcentages tombe juste. */
            echo '<a href="' . $map['href'] . '" class="hud-minimap-map" data-ratio="' . $map['ratio'] . '"'
                . ' title="' . $map['title'] . '">'
                . $images . $marker . '</a>';
        }
        echo '</div>';

        echo Str::minify(ob_get_clean());
    }

    private static function placeholder(): void
    {
        echo '<a href="map.php" class="hud-minimap-placeholder" title="Ouvrir la carte">'
            . '<span class="ra ra-scroll-unfurled"></span> Carte</a>';
    }
}
