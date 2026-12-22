<?php

echo '<details>';
echo '<summary><h3>Éléments (donnent un effet, on y marche)</h3></summary>';

echo '
<div>
';

$elementImages = new \App\Service\MapElementService();
foreach($elementImages->placeableNames() as $name){

    if(isset($hiddenTiles['elements'][$name])){

        continue;
    }


    // One image per name, the one the board draws
    echo '<img
        class="map ele"
        data-type="elements"
        data-element="'. $name .'"
        data-name="'. $name .'"
        src="'. $elementImages->imagePath($name) .'"
        loading="lazy"
    />';
}

echo '
</div>
</details>
';


