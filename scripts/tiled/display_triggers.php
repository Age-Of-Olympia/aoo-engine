<?php
use App\Service\TriggerPaletteService;

echo '<details>';
echo '<summary><h3>Déclencheurs (invisibles)</h3></summary>';

echo '
<div>
';

/* La palette suit les gestionnaires, pas les images : une image survit au
   retrait du code qui l'exécute, et proposait des déclencheurs inertes. */
foreach(TriggerPaletteService::playableNames() as $e){

    if(isset($hiddenTiles['triggers'][$e])){

        continue;
    }



    // Shown in the empty field, never placed: what the setting looks like
    $hint = match($e){
        'tp' => 'x,y,z,plan',
        'need' => 'item:nom:nombre,spell:nom',
        'grow' => 'nom de la plante, ex. adonis',
        'elevate' => 'z,rang,jours',
        'restore' => 'rang maximum (facultatif)',
        default => null,
    };


    echo '<img
        class="map trigger select-name"
        data-type="triggers"
        '. ($hint === null ? '' : 'data-params="" data-hint="'. htmlspecialchars($hint) .'"') .'
        data-name="'. $e .'"
        src="img/triggers/'. $e .'.png"
        loading="lazy"
    />';
}


echo '<div><label>Paramètre <input type="text" id="triggers-params" data-own /></label></div>';

/* The prefilled template shows one format only; the variants are listed
   next to the palette that asks for them. */
echo '<details class="palette-note"><summary>Formats du paramètre</summary>'
    . '<code>tp</code> : <code>x,y,z,plan</code> ; un <code>-</code> à la place d\'une valeur garde celle du joueur.'
    . ' En cinquième, une condition facultative :'
    . ' <code>x,y,z,plan,item:clef:1</code> ; si le personnage ne la remplit pas, le jeu refuse le passage.<br />'
    . '<code>need</code> : <code>item:nom:n,spell:nom</code> — le personnage doit remplir chacun d\'eux.<br />'
    . '<code>grow</code> : le nom de la plante qui pousse là.'
    . '</details>';


echo '
</div>
</details>
';

