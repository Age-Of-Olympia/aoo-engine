<?php
use App\Factory\PlayerFactory;
use Classes\Ui;
use App\Service\AdminAuthorizationService;
require_once('config.php');

$player = PlayerFactory::legacy($_SESSION['playerId']);
$player->getCoords();

AdminAuthorizationService::DoAdminCheck();

// The editor's camera: the board is centred on it
$here = \App\Board\EditorView::camera($player->coords);

$ui = new Ui(title:"Éditeur de carte");

// Every plan but the tutorials' private copies, for the « Aller » control
$gotoPlans = [];
foreach (plans()->all() as $slug => $planData) {
    if (!str_starts_with($slug, 'tut_')) {
        $gotoPlans[$slug] = ($planData->name ?? $slug) . ' (' . $slug . ')';
    }
}
$gotoOptions = '';
foreach ($gotoPlans as $slug => $label) {
    $gotoOptions .= '<option value="' . htmlspecialchars($slug) . '"' . ($slug === (string) $here->plan ? ' selected' : '') . '>' . htmlspecialchars($label) . '</option>';
}


echo '
<link rel="stylesheet" href="css/modal.css" />
<link rel="stylesheet" href="css/board-dialog.css?v=20261224" />

<link rel="stylesheet" href="css/editor.css?v=20261230" />

<div class="editor-bar">
        <span class="editor-group"><a href="index.php"><button>← Retour</button></a></span>
        <span class="editor-group" title="Plan, niveau et case au centre de la vue">
            <select id="goto-plan" aria-label="Plan">' . $gotoOptions . '</select>
            <button type="button" id="goto-z-down" title="Niveau du dessous">▼</button>
            <span class="tiled-goto-z">z <input type="number" id="goto-z" value="' . (int) $here->z . '" aria-label="Niveau z"></span>
            <button type="button" id="goto-z-up" title="Niveau du dessus">▲</button>
            <input type="text" id="goto-xy" value="' . (int) $here->x . ',' . (int) $here->y . '" aria-label="Case x,y" title="Case au centre : x,y. Les flèches du clavier déplacent la vue de 5 cases, avec Maj d\'une seule">
            <button type="button" id="goto-apply">Aller</button>
            <button type="button" id="goto-self" title="Revenir sur la case de votre personnage">Mon personnage</button>
        </span>
        <span class="editor-group editor-group--first"><button type="button" id="tiled-undo" disabled>↶ Annuler</button></span>
        <span class="editor-group editor-group--first">
            <button id="tiled-zoom-in" type="button" title="Zoomer (Ctrl + molette)" aria-label="Zoomer">+</button>
            <button id="tiled-zoom-out" type="button" title="Dézoomer (Ctrl + molette)" aria-label="Dézoomer" disabled>−</button>
        </span>
        <span class="editor-group" title="Affichage">
            <button id="toggle-blocked-tiles" type="button" title="Afficher les cases bloquantes (murs, joueurs, déclencheurs « interdit »)">⛔ Cases bloquantes</button>
            '. (\App\Module\Modules::on(\App\Module\Module::Biomes, null, (string) $here->plan)
                ? '<button id="toggle-biomes" type="button" title="Colorer chaque case selon le biome qui s\'y applique (celui du dessus là où plusieurs se chevauchent)">🗺️ Biomes</button>'
                : '') .'
            <button id="dig-warnings" type="button" class="dig-warnings" hidden></button>
        </span>
';

include $_SERVER['DOCUMENT_ROOT'].'/scripts/tiled/display_mass_tools.php';

echo '</div>
'. (\App\Module\Modules::on(\App\Module\Module::Biomes, null, (string) $here->plan) ? '<div id="biome-legend" class="biome-legend" hidden></div>' : '') .'

<div class="tiled-container">
    <!-- Map view on the left -->
    <div id="map-view-container">
        ';

// Drawn by js/editor/ from api/board/editor.php
echo '<div id="view"><div id="svg-container" style="display:block;">'
    . '<svg id="svg-view" class="box-shadow" xmlns="http://www.w3.org/2000/svg" width="100%" height="100%"'
    . ' style="background: ' . \App\Board\Board::BACKGROUND . '"></svg></div></div>';

echo '
    </div>

    <!-- Tool palette sidebar on the right -->
    <div class="tool-sidebar">
        <div class="palette-head">';

include $_SERVER['DOCUMENT_ROOT'].'/scripts/tiled/display_tools.php';

echo '
        <input type="search" id="palette-search" class="palette-search" placeholder="Chercher dans la palette (nom de l\'image)" autocomplete="off">
        <p class="palette-status"><span id="palette-tool">Aucun outil : un clic centre la vue sur la case</span><span id="pointed-cell"></span></p>
        <div id="palette-recent" class="palette-recent" aria-label="Derniers outils"></div>
        </div>
        <p id="palette-search-empty" class="palette-search-empty" hidden>Aucune image ne correspond.</p>';

/* Images hidden from the palettes in admin → Tuiles & images: one query,
   then an isset() per thumbnail. Without the table, the palette stays whole. */
try {
    $hiddenTiles = (new \App\Service\TilePaletteVisibilityService())->hiddenByLayer();
} catch (Throwable $hiddenTilesError) {
    $hiddenTiles = [];
}

include $_SERVER['DOCUMENT_ROOT'].'/scripts/tiled/display_indestructibles.php';

if (\App\Module\Modules::on(\App\Module\Module::Biomes, null, (string) $here->plan)) {
    include $_SERVER['DOCUMENT_ROOT'].'/scripts/tiled/display_biome_brush.php';
    include $_SERVER['DOCUMENT_ROOT'].'/scripts/tiled/display_biome_auto.php';
}

include $_SERVER['DOCUMENT_ROOT'].'/scripts/tiled/display_plants.php';

include $_SERVER['DOCUMENT_ROOT'].'/scripts/tiled/display_resources.php';

include $_SERVER['DOCUMENT_ROOT'].'/scripts/tiled/display_buildings.php';

include $_SERVER['DOCUMENT_ROOT'].'/scripts/tiled/display_elements.php';

foreach (['materials' => 'Matières (pleines, à creuser)', 'marks' => 'Marques (sans effet, au-dessus des éléments)', 'routes' => 'Routes'] as $layer => $title) {
    include $_SERVER['DOCUMENT_ROOT'].'/scripts/tiled/display_palette.php';
}

include $_SERVER['DOCUMENT_ROOT'].'/scripts/tiled/display_triggers.php';

include $_SERVER['DOCUMENT_ROOT'].'/scripts/tiled/display_foregrounds.php';

echo '
    </div>
</div>

<div id="ajax-data">
    <button id="ajax-data-close" title="Fermer">✕</button>
</div>

<div id="admin-coords"></div>
';

use App\View\ModalView;
$modalView = new ModalView();
$modalView->displayModal('tile-info','info-display');

?>


<script src="js/zoom-gestures.js?v=<?= \App\View\Hud\HudLayoutView::VERSION ?>"></script>
<script type="importmap"><?= json_encode(['imports' => \App\Board\BoardModules::imports('board', 'editor')], JSON_UNESCAPED_SLASHES) ?></script>
<script type="module">
    import { mountEditor } from './js/editor/page.js';
    mountEditor();
</script>
