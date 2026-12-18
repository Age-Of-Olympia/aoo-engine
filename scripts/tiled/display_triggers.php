<?php
use App\Service\TriggerPaletteService;

echo '<details>';
echo '<summary style="cursor: pointer; font-weight: bold; margin: 10px 0;"><h3 style="display: inline;">Déclencheurs (invisibles)</h3></summary>';

echo '
<div>
';

/* La palette suit les gestionnaires, pas les images : une image survit au
   retrait du code qui l'exécute, et proposait des déclencheurs inertes. */
foreach(TriggerPaletteService::playableNames() as $e){

    if(isset($hiddenTiles['triggers'][$e])){

        continue;
    }



    $params = '';


    if($e == 'tp'){

        $params = 'x,y,z,plan';
    }
    elseif($e == 'need'){

        $params = 'item:name:n,spell:spell_name';
    }
    elseif($e == 'grow'){

        /* Growth spot: params is the plant the nightly cron sows here */
        $params = 'adonis';
    }


    echo '<img
        class="map trigger select-name"
        data-type="triggers"
        data-params="'. $params .'"
        data-name="'. $e .'"
        src="img/triggers/'. $e .'.png"
        loading="lazy"
    />';
}


echo '<div><label>Paramètre <input type="text" id="triggers-params" /></label></div>';

/* The prefilled template shows one format only; the variants are listed
   next to the palette that asks for them. */
echo '<details class="palette-note"><summary>Formats du paramètre</summary>'
    . '<code>tp</code> : <code>x,y,z,plan</code> ; mettez <code>-</code> à la place d\'une valeur pour garder celle du joueur.'
    . ' En cinquième, une condition facultative :'
    . ' <code>x,y,z,plan,item:clef:1</code> ; si le personnage ne la remplit pas, le jeu refuse le passage.<br />'
    . '<code>need</code> : <code>item:nom:n,spell:nom</code> — le personnage doit remplir chacun d\'eux.<br />'
    . '<code>grow</code> : le nom de la plante qui pousse là.'
    . '</details>';


echo '
</div>
</details>
';

