<?php

namespace App\ReadModel;

use App\Service\AltarControlService;
use App\Service\ViewService;
use Classes\Db;
use Classes\Player;

/** The minimap: its layers, the others on it, oneself. */
final class Minimap
{
    public const WORLD_LAYERS = ['tiles', 'elements', 'routes', 'buildings', 'locations'];
    /** Couches statiques empilées, dans l'ordre de dessin de map.php. */
    public const LOCAL_LAYERS = ['tiles', 'elements', 'resources', 'routes', 'buildings'];

    /**
     * The minimap as data: the plan's divine status, and the map (null
     * where the plan has none: the pictogram stands in) with its layers,
     * their ratio, the other characters and oneself, in percentages.
     *
     * @return array{status: ?string, map: ?array{href: string, title: string, ratio: string, layers: list<string>, others: list<array{x: float, y: float, known: bool, color: string}>, me: ?array{x: float, y: float}}}
     */
    public static function of(Player $player): array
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
}
