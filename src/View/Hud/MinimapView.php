<?php

namespace App\View\Hud;

use App\Service\AltarControlService;
use App\Service\ViewService;
use Classes\Db;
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
    /** Couches statiques empilées, dans l'ordre de dessin de map.php. */
    private const LOCAL_LAYERS = ['tiles', 'elements', 'resources', 'routes', 'buildings'];
    private const WORLD_LAYERS = ['tiles', 'elements', 'routes', 'buildings', 'locations'];

    /**
     * The minimap as data: the plan's divine status, and the map (null
     * where the plan has none: the pictogram stands in) with its layers,
     * their ratio, the other characters and oneself, in percentages.
     *
     * @return array{status: ?string, map: ?array{href: string, title: string, ratio: string, layers: list<string>, others: list<array{x: float, y: float, known: bool, color: string}>, me: ?array{x: float, y: float}}}
     */
    public static function data(Player $player): array
    {
        $coords = $player->getCoords();
        $status = null;
        try {
            $planJson = plans()->read($coords->plan);
            if (!is_object($planJson)) {
                throw new \RuntimeException('plan sans carte');
            }
            $planId = $coords->plan;
            $status = (new AltarControlService())->planControlMessage($planId, $player);

            $viewService = new ViewService(new Db(), $coords->x, $coords->y, $coords->z, $player->id, $planId, $player->traitBonus('vue'));
            if ($viewService->isWorldPlan()) {
                $mapResult = $viewService->getGlobalMap();
                $layers = self::WORLD_LAYERS;
                $href = 'map.php?world';
                /* Couches jamais générées (environnement neuf : rien ne
                 * les crée avant la première visite de map.php) : la
                 * couche de base manquante déclenche une génération
                 * unique — les hits suivants repassent par le glob. */
                if (!isset($mapResult['tiles'])) {
                    $viewService->generateGlobalMap($layers);
                    $mapResult = $viewService->getGlobalMap();
                } elseif (!isset($mapResult['buildings'])) {
                    // seule la nouvelle couche manque : ne régénérer qu'elle
                    $viewService->generateGlobalMap(['buildings']);
                    $mapResult = $viewService->getGlobalMap();
                }
            } else {
                /* Plan sans carte locale configurée (pas de z_levels dans
                 * son JSON — instances de tutoriel notamment) : même repli
                 * que map.php, le pictogramme. */
                if (!$viewService->isLocalMapAvailable()) {
                    throw new \RuntimeException('plan sans carte locale');
                }
                $mapResult = $viewService->getLocalMap();
                $layers = self::LOCAL_LAYERS;
                $href = 'map.php?local=1';
                if (!isset($mapResult['tiles'])) {
                    $viewService->generateLocalMap($layers);
                    $mapResult = $viewService->getLocalMap();
                } elseif (!isset($mapResult['buildings'])) {
                    // seule la nouvelle couche manque : ne régénérer qu'elle
                    $viewService->generateLocalMap(['buildings']);
                    $mapResult = $viewService->getLocalMap();
                }
            }

            $images = [];
            $aspect = '';
            /* Calque bâtiments masquable (option hideBuildingsLayer,
             * popover de calques du HUD) — décision du 2026-07-19. */
            $hideBuildings = (bool) $player->have_option('hideBuildingsLayer');
            foreach ($layers as $layer) {
                if ($layer === 'buildings' && $hideBuildings) {
                    continue;
                }
                $imagePath = $mapResult[$layer]['imagePath'] ?? null;
                if ($imagePath && file_exists($_SERVER['DOCUMENT_ROOT'] . $imagePath)) {
                    /* Ratio pris sur la première couche : le wrapper doit
                     * avoir la proportion exacte de l'image pour que le
                     * marqueur en pourcentages tombe juste (pas de
                     * letterbox object-fit). */
                    if ($aspect === '') {
                        [$w, $h] = getimagesize($_SERVER['DOCUMENT_ROOT'] . $imagePath);
                        $aspect = (string) round($w / max(1, $h), 4);
                    }
                    $images[] = (string) $imagePath;
                }
            }
            if ($images === []) {
                return ['status' => $status, 'map' => null];
            }

            /* Les autres personnages : mêmes règles de visibilité que le
             * calque GD de la grande carte — c'est la même méthode qui
             * les décide (ViewService::visiblePlayers). On en prend
             * seulement la projection en pourcentages, pour poser des
             * repères CSS plutôt que de produire une image GD à chaque
             * affichage du HUD. */
            $others = array_map(static fn (array $other): array => [
                'x' => round($other['x'], 2),
                'y' => round($other['y'], 2),
                'known' => (bool) $other['known'],
                'color' => (string) $other['color'],
            ], $viewService->getVisiblePlayersPercent());
            $pos = $viewService->getPositionPercent();

            return ['status' => $status, 'map' => [
                'href' => $href,
                'title' => 'Ouvrir la carte de ' . $planJson->name,
                'ratio' => $aspect,
                'layers' => $images,
                'others' => $others,
                'me' => $pos === null ? null : ['x' => round($pos['x'], 2), 'y' => round($pos['y'], 2)],
            ]];
        } catch (\Throwable $e) {
            return ['status' => $status, 'map' => null];
        }
    }

    public static function render(Player $player): void
    {
        $data = self::data($player);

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
