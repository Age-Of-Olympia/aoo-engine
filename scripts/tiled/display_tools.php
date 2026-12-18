<?php


echo '<h3 style="text-align: center; margin: 0 0 5px 0;">Outils</h3>';

echo '
<div>
';

echo '
<img
    class="map dialog select-name"
    data-type="dialogs"
    data-params="dialog"
    data-name="question"
    title="Dialogue" alt="Dialogue"
    src="img/dialogs/question.png"
    />
    
<img
    class="map eraser select-name"
    data-type="eraser"
    data-params="eraser"
    data-name="erase"
    title="Gomme : vide toute la case" alt="Gomme"
    src="img/tools/eraser.png"
    />
    
<img
    class="map harvest_mode select-name"
    data-type="harvest_mode"
    data-params="harvest_mode"
    data-name="harvest_mode"
    title="Épuiser une ressource ou la faire repousser" alt="Épuiser"
    src="img/tools/scythe.png"
    />
    
<img
    class="map info select-name"
    data-type="infos"
    data-params="info"
    data-name="info"
    title="Inspecter la case" alt="Inspecter"
    src="img/tools/glass.png"
    />    
';

echo '<div id="dialogs-params-row" hidden><label>Dialogue <input type="text" id="dialogs-params" placeholder="nom du dialogue" /></label></div>';

echo '
</div>
';
