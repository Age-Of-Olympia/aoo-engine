<?php
use Classes\File;

echo '<details>';
echo '<summary><h3>Plantes (récoltables, on y marche)</h3></summary>';

echo '
<div>
';

foreach(File::scan_dir('img/plants/', without:".png") as $e){

    if(isset($hiddenTiles['plants'][$e])){

        continue;
    }


    echo '<img
        class="map plants select-name"
        data-type="plants"
        data-name="'. $e .'"
        src="img/plants/'. $e .'.png"
        loading="lazy"
    />';
}

echo '
</div>
</details>
';

