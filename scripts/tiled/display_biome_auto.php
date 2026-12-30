<?php
/* Biome auto: the zones the grounds, elements and trees suggest, shown on
   the board and on an overview of the plan before anything is saved */
$autoLabels = [
    'smallest' => ['Plus petite zone (cases)', 'Une tache plus petite rejoint sa voisine. Baisser pour garder plus de détails. Certains types ont leur propre minimum (admin, Biomes, Biome auto).'],
    'smoothing' => ['Lissage des bords', '0 : bords tels que peints. Les rivières ne sont jamais lissées.'],
    'patch' => ['Plus petite plaque de sol (cases)', '2 : une case isolée prend le sol qui l\'entoure, au moment de fondre les sols. 1 : tout garder.'],
    'trees' => ['Forêt à partir de (arbres pour 100 cases)', 'Baisser pour des forêts plus grandes.'],
];
echo '<details>';
echo '<summary><h3>Biome auto</h3></summary>';
echo '<div class="biome-auto-tool">
    <p class="palette-note" title="Le jeu lit les sols, les éléments et les arbres de la surface (z 0) de tout le plan. Les cases sans sol prennent le biome de l\'image de fond. Les plaques d\'un sol peintes dans le biome voisin deviennent des transitions : chaque case y suit sa tuile et rien n\'y pousse. Les bords proches d\'une falaise la suivent. Le biome de chaque sol se règle dans l\'admin, Biomes, Biome auto.">Propose les biomes de tout le plan d\'après ses sols. Rien ne change avant « Appliquer ».</p>';
foreach (\App\Service\Map\BiomeAutoService::SETTINGS as $name => $setting) {
    [$label, $help] = $autoLabels[$name];
    echo '<label title="' . htmlspecialchars($help) . '">' . $label
        . ' <input type="number" id="biome-auto-' . $name . '" value="' . $setting['default'] . '" min="' . $setting['min'] . '" max="' . $setting['max'] . '"></label><br>';
}
echo '<button type="button" id="biome-auto-propose">Proposer</button>
    <div id="biome-auto-result" hidden>
        <p id="biome-auto-count" class="palette-note"></p>
        <button type="button" id="biome-auto-overview">Voir tout le plan</button>
        <button type="button" id="biome-auto-apply">Appliquer</button>
        <button type="button" id="biome-auto-discard">Abandonner</button>
    </div>
    <p class="palette-note" title="Les tuiles de transition mélangent les images des sols qui se touchent. L\'eau, la lave et les falaises gardent leurs bords nets.">Fond les sols entre deux biomes et entre les nuances d\'un même biome, sur tout le plan. Le jeu garde les sols d\'origine.</p>
    <button type="button" id="biome-auto-blend">Fondre les transitions</button>
    <button type="button" id="biome-auto-unblend">Remettre les sols d\'origine</button>
</div>';
echo '</details>';
