<?php
/* The biome brush: each clicked cell (or each cell of the zone) takes the
   ground its top biome's palette gives it, transitions included. */
$brushIcon = 'data:image/svg+xml,' . rawurlencode(
    '<svg xmlns="http://www.w3.org/2000/svg" width="50" height="50"><text x="6" y="38" font-size="34">🖌️</text></svg>'
);

echo '<details>';
echo '<summary style="cursor: pointer; font-weight: bold; margin: 10px 0;"><h3 style="display: inline;">Pinceau de biome</h3></summary>';
echo '<div>
    <img class="map select-name" data-type="biome_brush" data-name="biome_brush" src="' . $brushIcon . '" title="Peindre tout le biome de la case avec sa palette" />
    <p class="palette-note" title="Un clic repeint tout le biome de cette case sur ce niveau, selon sa palette (Le monde &gt; Biomes), et remplace le sol posé à la main. Au bord, le pinceau raccorde le biome au sol voisin. Repeindre redonne le même dessin ; pour en avoir un autre, cliquez « Nouveau tirage » sur la fiche du biome.">Un clic repeint tout le biome de la case, sur ce niveau.</p>
</div>';
echo '</details>';

/* The outline tool: each click on the board puts a corner on the nearest
   corner of the clicked cell; the outline then goes to a biome of this plan
   or to a new one */
$outlineIcon = 'data:image/svg+xml,' . rawurlencode(
    '<svg xmlns="http://www.w3.org/2000/svg" width="50" height="50"><path d="M8 40 L14 10 L40 16 L36 42 Z" fill="none" stroke="#c0392b" stroke-width="3" stroke-dasharray="5 3"/></svg>'
);
$outlineAdmin = new \App\Service\Map\BiomeAdminService();
$outlineTargets = '<option value="0">Nouveau biome</option>';
foreach ($outlineAdmin->biomes((string) $here->plan) as $biome) {
    $outlineTargets .= '<option value="' . $biome['id'] . '" data-zone="' . htmlspecialchars($biome['zone']) . '">' . htmlspecialchars($biome['name'] . ' (' . $biome['type'] . ')') . '</option>';
}
$outlineTypes = '';
foreach ($outlineAdmin->types() as $type) {
    $outlineTypes .= '<option value="' . $type['id'] . '">' . htmlspecialchars($type['label']) . '</option>';
}
echo '<details>';
echo '<summary style="cursor: pointer; font-weight: bold; margin: 10px 0;"><h3 style="display: inline;">Contour de biome</h3></summary>';
echo '<div class="biome-outline-tool">
    <img class="map select-name" data-type="biome_outline" data-name="biome_outline" src="' . $outlineIcon . '" title="Tracer un contour de biome : un clic par coin" />
    <p class="palette-note" title="Choisissez l\'outil, puis cliquez les coins du contour dans l\'ordre : chaque clic prend le coin de la case le plus proche. Pour tracer au-delà de la vue, déplacez-la avec « Aller ». Le contour vaut pour tous les niveaux du biome. Pour retoucher un biome : choisissez-le, cliquez « Reprendre ce contour », puis cliquez un coin du tracé pour le choisir ; le clic suivant le déplace.">Un clic par coin ; un clic sur un coin le choisit, le suivant le déplace.</p>
    <div id="biome-outline-controls" hidden>
    <p id="biome-outline-count" class="palette-note">Aucun coin.</p>
    <label>Biome <select id="biome-outline-target">' . $outlineTargets . '</select></label>
    <span id="biome-outline-new"><br><label>Type <select id="biome-outline-type">' . $outlineTypes . '</select></label>
    <br><label>Nom <input type="text" id="biome-outline-name" placeholder="Nom du nouveau biome"></label></span>
    <br><button type="button" id="biome-outline-load" hidden>Reprendre ce contour</button>
    <span id="biome-outline-picked" hidden><button type="button" id="biome-outline-remove">Retirer ce coin</button>
    <button type="button" id="biome-outline-insert">Insérer un coin après</button></span>
    <br><button type="button" id="biome-outline-back">Retirer le dernier coin</button>
    <button type="button" id="biome-outline-clear">Recommencer</button>
    <button type="button" id="biome-outline-save">Enregistrer le contour</button>
    </div>
</div>';
echo '</details>';
