<?php
use App\Factory\PlayerFactory;
use Classes\Ui;
use Classes\View;
use App\Service\AdminAuthorizationService;
use App\Service\Map\BiomeAdminService;
use App\Service\Map\SceneryObjectService;
require_once('config.php');

$player = PlayerFactory::legacy($_SESSION['playerId']);
$player->getCoords();

AdminAuthorizationService::DoAdminCheck();

// The editor's camera: the board is centred on it
$here = \App\Board\EditorView::camera($player->coords);

/* Undo: the cells each change touches are copied first, in this session */
$_SESSION['tiled_undo'] ??= [];
$undo = new \App\Service\Map\TiledUndoService($_SESSION['tiled_undo']);
$undoType = static fn (): string => ($_POST['type'] ?? '') === 'foregrounds' && ($_POST['src'] ?? '') === 'ombre' ? 'shade' : (string) ($_POST['type'] ?? '');
if(($_POST['type'] ?? '') === 'undo'){
    exit($undo->undo());
}

/* « Aller » in the toolbar moves the camera, never the character; the page
   then reloads around it. « Mon personnage » brings the camera back */
if(($_POST['type'] ?? '') === 'goto'){
    $plan = trim((string) ($_POST['plan'] ?? ''));
    if(!plans()->exists($plan)){
        http_response_code(400);
        exit('Plan inconnu : ' . $plan);
    }
    $_SESSION['tiled_view'] = ['plan' => $plan, 'x' => (int) ($_POST['x'] ?? 0), 'y' => (int) ($_POST['y'] ?? 0), 'z' => (int) ($_POST['z'] ?? 0)];
    exit('ok');
}
if(($_POST['type'] ?? '') === 'goto_self'){
    unset($_SESSION['tiled_view']);
    exit('ok');
}

/* An outline drawn on the board, for a biome of the plan on screen or a new one */
if(($_POST['type'] ?? '') === 'biome_outline' && \App\Module\Modules::on(\App\Module\Module::Biomes, null, (string) $here->plan)){
    try {
        $saved = (new BiomeAdminService())->saveOutline(
            (string) $here->plan,
            (int) ($_POST['biome'] ?? 0),
            (string) ($_POST['zone'] ?? ''),
            (int) ($_POST['biome_type'] ?? 0),
            (string) ($_POST['name'] ?? '')
        );
    } catch (InvalidArgumentException $e) {
        http_response_code(400);
        exit($e->getMessage());
    }
    exit('Contour enregistré : le biome couvre ' . $saved['cells'] . ' case(s).');
}

/* The biome legend's « Niveaux » button; an empty answer: saved */
if(!empty($_POST['biome_levels'])){
    try {
        (new BiomeAdminService())->saveBiomeLevels(
            (int) $_POST['biome_levels'],
            BiomeAdminService::level($_POST['z_min'] ?? null),
            BiomeAdminService::level($_POST['z_max'] ?? null)
        );
    } catch (InvalidArgumentException $e) {
        echo $e->getMessage();
    }
    exit();
}

if(!empty($_POST['delete'])){
    $coordsId = $_POST['coord-id'];
    $type = $_POST['type'];
    $undo->record(in_array($type, \App\Service\Map\TiledUndoService::TABLES, true) ? 'delete' : 'delete_entity', [(int) $coordsId]);
    include $_SERVER['DOCUMENT_ROOT'].'/scripts/tiled/erase_case.php';
    exit();
}

if(!empty($_POST['zone']) && !empty($_POST['type']) && !empty($_POST['src'])){

    $zoneData = [
        'beginX' => intval($_POST['zone']['beginX']),
        'beginY' => intval($_POST['zone']['beginY']),
        'endX' => intval($_POST['zone']['endX']),
        'endY' => intval($_POST['zone']['endY'])
    ];
    
    $allCoords = [];
    
    for ($x = min($zoneData['beginX'], $zoneData['endX']); $x <= max($zoneData['beginX'], $zoneData['endX']); $x++) {
        for ($y = min($zoneData['beginY'], $zoneData['endY']); $y <= max($zoneData['beginY'], $zoneData['endY']); $y++) {

            $coords = clone $here;

            $coords->x = $x;
            $coords->y = $y;
    
            $coordsId = View::get_coords_id($coords);
    
            // keep all coords ids
            $allCoords[] =  $coordsId;
        }
    }
    
    
    $undo->record($undoType(), array_map('intval', $allCoords));

    // Create or erase tile for each in the coords zone
    foreach ($allCoords as $coordsId) {
       include $_SERVER['DOCUMENT_ROOT'].'/scripts/tiled/erase_or_create_tile.php';
    }




  exit();
}

if(!empty($_POST['coords']) && !empty($_POST['type']) && !empty($_POST['src'])){


    // A copy: go() needs the player's coords to still be the cell left.
    $coords = clone $here;

    $coords->x = explode(',', $_POST['coords'])[0];
    $coords->y = explode(',', $_POST['coords'])[1];

    $coordsId = View::get_coords_id($coords);


    if($_POST['type'] == 'tp'){
        
        $coords->coordsId = $coordsId;
        // Moving around the editor: no biome entry or exit for the admin's own character.
        // From the game board, a quick move to debug crosses the biomes as a step would
        $player->go($coords, ($_POST['events'] ?? '') === '1' ? \App\Service\Map\BiomeEvents::Cross : \App\Service\Map\BiomeEvents::None);
        unset($_SESSION['tiled_view']);
        exit('tp');
    }

    if($_POST['type'] == 'info'){
        include $_SERVER['DOCUMENT_ROOT'].'/scripts/tiled/tile_info.php';
        exit('infos');
    }

    /* Les deux gestes de l'éditeur d'objet : compléter une figure tronquée,
       ou la retirer en entier. Ils travaillent sur l'OBJET, pas sur la case —
       c'est ce qui manquait pour reprendre les 38 exemplaires incomplets. */
    if ($_POST['type'] === 'object_complete') {
        $undo->record('object_complete', [(int) $coordsId]);
        $placed = (new SceneryObjectService())->complete($coordsId, (string) $_POST['src']);
        \App\Service\Map\BoardChanges::cellId((int) $coordsId);

        exit($placed > 0 ? $placed . ' morceau(x) reposé(s)' : 'figure déjà complète');
    }
    
    if($_POST['type'] == 'harvest_mode'){
        $undo->record('harvest_mode', [(int) $coordsId]);
        include $_SERVER['DOCUMENT_ROOT'].'/scripts/tiled/tile_harvest_mode.php';
        exit('harvest');
    }

    $undo->record($undoType(), [(int) $coordsId]);
    include $_SERVER['DOCUMENT_ROOT'].'/scripts/tiled/erase_or_create_tile.php';

    exit();
}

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
<link rel="stylesheet" href="css/board-dialog.css?v=20261222" />

<link rel="stylesheet" href="css/editor.css?v=20261223" />

<div class="editor-bar">
        <span class="editor-group"><a href="index.php"><button>← Retour</button></a></span>
        <span class="editor-group" title="Plan, niveau et case au centre de la vue">
            <select id="goto-plan" aria-label="Plan">' . $gotoOptions . '</select>
            <button type="button" id="goto-z-down" title="Niveau du dessous">▼</button>
            <span class="tiled-goto-z">z <input type="number" id="goto-z" value="' . (int) $here->z . '" aria-label="Niveau z"></span>
            <button type="button" id="goto-z-up" title="Niveau du dessus">▲</button>
            <input type="text" id="goto-xy" value="' . (int) $here->x . ',' . (int) $here->y . '" aria-label="Case x,y" title="Case au centre : x,y">
            <button type="button" id="goto-apply">Aller</button>
            <button type="button" id="goto-self" title="Revenir sur la case de votre personnage">Mon personnage</button>
        </span>
        <span class="editor-group"><button type="button" id="tiled-undo" disabled>↶ Annuler</button></span>
        <span class="editor-group" title="Affichage">
            <button id="tiled-zoom-in" type="button" title="Zoomer (Ctrl + molette)" aria-label="Zoomer">+</button>
            <button id="tiled-zoom-out" type="button" title="Dézoomer (Ctrl + molette)" aria-label="Dézoomer" disabled>-</button>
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
    . ' style="background: ' . View::BOARD_BACKGROUND . '"></svg></div></div>';

echo '
    </div>

    <!-- Tool palette sidebar on the right -->
    <div class="tool-sidebar">
        <div class="palette-head">';

include $_SERVER['DOCUMENT_ROOT'].'/scripts/tiled/display_tools.php';

echo '
        <input type="search" id="palette-search" class="palette-search" placeholder="Chercher dans la palette (nom de l\'image)" autocomplete="off">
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
