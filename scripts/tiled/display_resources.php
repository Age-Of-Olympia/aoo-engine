<?php
use App\Service\BuildingService;
use App\Service\Map\StructureTypeService;
use App\Service\ResourcePaletteService;
use Classes\File;


echo '<details>';
echo '<summary style="cursor: pointer; font-weight: bold; margin: 10px 0;"><h3 style="display: inline;">Ressources (récoltables &amp; spéciaux)</h3></summary>';

echo '
<div>
<p style="font-size: 0.85em; color: var(--muted, #999); margin: 5px 0;">Les obstacles et le décor (murs, statues, coffres…) sont des entités : ils se posent dans la palette Bâtiments ci-dessous.</p>
';

$hidden = 0;
$shown = [];

foreach(File::scan_dir('img/walls/', $without=".png") as $e){


    $url = 'img/walls/'. $e .'.png';

    if(!file_exists($url)){

        continue;
    }

    if(isset($hiddenTiles['resources'][$e])){

        continue;
    }

    // Only the types still laid as resources on this plan are offered
    if(!ResourcePaletteService::isAuthorable($e, $player->coords->plan)){

        $hidden++;
        continue;
    }

    $shown[$e] = true;

    echo '<img
        class="map wall select-name"
        data-type="resources"
        data-params="damages"
        data-name="'. $e .'"
        src="'. $url .'"
        loading="lazy"
    />';


}

/* Harvestable types not found in img/walls/: their sprite comes from the
   image stock, resolved like a building's. */
foreach(StructureTypeService::names() as $name){

    if(isset($shown[$name]) || isset($hiddenTiles['resources'][$name]) || !StructureTypeService::isHarvestable($name)){

        continue;
    }

    if(!ResourcePaletteService::isAuthorable($name, $player->coords->plan)){

        continue;
    }

    $sprite = BuildingService::resolveAvatar($name);

    if($sprite === BuildingService::NO_IMAGE){

        continue;
    }

    echo '<img
        class="map wall select-name"
        data-type="resources"
        data-params="damages"
        data-name="'. $name .'"
        src="'. $sprite .'"
        loading="lazy"
    />';
}
/* Le champ ne porte plus des « damages » : une ressource posée est debout,
   et le seul réglage qui reste est de la poser déjà sèche (-2), pour qu'elle
   repousse à son heure au lieu d'être récoltable tout de suite. */
echo '<div><label><input type="checkbox" onchange="document.getElementById(\'resources-params\').value = this.checked ? \'-2\' : \'\'"> Poser épuisée (elle repoussera plus tard)</label>'
    . '<input type="hidden" id="resources-params" value="" /></div>';

if($hidden > 0){

    echo '<p style="font-size: 0.85em; color: var(--muted, #999);">'. $hidden .' obstacle(s) : posez-les maintenant depuis la palette Bâtiments.</p>';
}

echo '
</div>
</details>
';
