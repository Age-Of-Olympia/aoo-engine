<?php
use App\Service\BuildingService;
use App\Service\Map\StructureTypeService;
use App\Service\ResourcePaletteService;
use Classes\File;


echo '<details>';
echo '<summary><h3>Ressources (récoltables &amp; spéciaux)</h3></summary>';

echo '
<div>
<p class="palette-note">Les obstacles et le décor (murs, statues, coffres…) se trouvent dans la palette Bâtiments, plus bas.</p>
';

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
    if(!ResourcePaletteService::isAuthorable($e, $here->plan)){

        continue;
    }

    $shown[$e] = true;

    echo '<img
        class="map wall select-name"
        data-type="resources"
        data-params=""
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

    if(!ResourcePaletteService::isAuthorable($name, $here->plan)){

        continue;
    }

    $sprite = BuildingService::resolveAvatar($name);

    if($sprite === BuildingService::NO_IMAGE){

        continue;
    }

    echo '<img
        class="map wall select-name"
        data-type="resources"
        data-params=""
        data-name="'. $name .'"
        src="'. $sprite .'"
        loading="lazy"
    />';
}
// -2 places it exhausted: it grows back in its time
echo '<div><label><input type="checkbox" id="resources-params" value="-2"> Poser épuisée (elle repoussera plus tard)</label></div>';



echo '
</div>
</details>
';
