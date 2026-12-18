<?php
use App\Service\BuildingService;
use App\Service\RaceService;

/* Palette des types de structure (mêmes entrées que admin → Bâtiments) :
   poser une tuile crée une ENTITÉ bâtiment (BuildingService::place),
   pas une ligne map_*. La gomme et « info » savent les retirer. */

echo '<details>';
echo '<summary style="cursor: pointer; font-weight: bold; margin: 10px 0;"><h3 style="display: inline;">Bâtiments (murs, statues, coffres…)</h3></summary>';

echo '
<div>
<p class="palette-note" title="Chaque bâtiment posé a les PV de son type et peut être attaqué. On règle le propriétaire, la faction et le dialogue dans Administration → Bâtiments.">Propriétaire, faction et dialogue : Administration → Bâtiments.</p>
';

/* L'emprise du type accompagne l'outil (data-figure) : le curseur d'objet
   de l'éditeur montre la figure entière avant la pose — même source que la
   pose elle-même. */
$footprints = (new \App\Service\Map\EntityTypeFootprintService())->catalogue();
$images = new \App\Service\RaceImageService();

foreach((new RaceService())->getBuildingTypes() as $race){

    $name = $race->getName();

    if($race->isTiledHidden()){

        continue; /* masqué dans admin → Bâtiments */
    }
    $sprite = BuildingService::resolveAvatar($name);

    if($sprite === BuildingService::NO_IMAGE){

        continue; /* sans visuel : posable via admin → Bâtiments, pas au pinceau */
    }

    $footprint = $footprints[$name] ?? null;
    $multiCell = $footprint !== null && $footprint->cells() > 1;

    /* One brush per stock image ("type@file"): the copies drawn with it keep
     * that image. A multi-cell type is drawn from its cut pieces: one brush. */
    $brushes = [$name => $sprite];
    try {
        $stock = $multiCell ? [] : $images->imagePaths(\App\Enum\ImageType::AVATAR, $name);
    } catch (\RuntimeException) {
        $stock = []; // name outside the stock convention: no stock folder
    }
    if (count($stock) > 1) {
        $brushes = [];
        foreach ($stock as $path) {
            $brushes[$name . '@' . basename($path)] = $path;
        }
    }

    foreach ($brushes as $brush => $brushSprite) {
        echo '<img
            class="map wall select-name"
            data-type="buildings"
            data-name="'. htmlspecialchars($brush, ENT_QUOTES) .'"'
            . (in_array($name, BuildingService::GOD_TYPES, true) ? ' data-params=""' : '')
            . ($multiCell
                ? ' data-figure=\''. json_encode([
                    'w' => $footprint->width(),
                    'h' => $footprint->height(),
                    'img' => $brushSprite,
                ], JSON_UNESCAPED_SLASHES) .'\''
                : '') . '
            title="'. htmlspecialchars($race->getLabel() . ($brush !== $name ? ' — ' . basename($brushSprite) : ''), ENT_QUOTES) .'"
            src="'. $brushSprite .'"
            loading="lazy"
        />';
    }

}

echo '<div>Dieu de l\'autel : <select id="buildings-params"><option value="">— aucun —</option>';
foreach ((new BuildingService())->gods() as $godId => $godName) {
    echo '<option value="'. $godId .'">'. htmlspecialchars($godName, ENT_QUOTES) .' (#'. $godId .')</option>';
}
echo '</select></div>';
echo '<p class="palette-note" title="Seuls les dieux avec l\'option prayable sont proposés (Administration → Joueurs → Accès et options).">Dieux proposés : ceux qui ont l\'option <code>prayable</code>.</p>';

echo '
</div>
</details>
';
