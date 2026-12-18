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

/* The editor's camera: the board is centred on it. It starts on the admin's
   character; « Aller » moves it without moving the character */
$here = clone $player->coords;
$camera = $_SESSION['tiled_view'] ?? null;
if (is_array($camera) && plans()->exists((string) $camera['plan'])) {
    $here->plan = (string) $camera['plan'];
    $here->x = (int) $camera['x'];
    $here->y = (int) $camera['y'];
    $here->z = (int) $camera['z'];
}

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
if(($_POST['type'] ?? '') === 'biome_outline' && \App\Module\Modules::on(\App\Module\Module::Biomes)){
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




/** Fewest cells shown around the editor on each side; a character who sees farther keeps their Perception */
const TILED_MIN_VIEW_RANGE = 10;
/** Extra cells of biome data past the view: a viewer wider than one cell sees farther, and a border leaving the view is followed to its edge */
const TILED_BIOME_MARGIN = 5;

$viewRange = max(TILED_MIN_VIEW_RANGE, (int) ($player->get_caracsJson()->p ?? 0));
$view = new View($here, p:$viewRange, tiled:true);

$data = $view->get_view();

/* Biomes of the area on screen, sent with the view so the overlay follows an
 * AJAX refresh: the script repaints right after the board is replaced. */
$biomeReach = $viewRange + TILED_BIOME_MARGIN;
$biomeCoverage = (new \App\Service\Map\BiomeCellService())->coverage((string) $here->plan, (int) $here->z, [
    'xMin' => (int) $here->x - $biomeReach, 'xMax' => (int) $here->x + $biomeReach,
    'yMin' => (int) $here->y - $biomeReach, 'yMax' => (int) $here->y + $biomeReach,
]);
$biomeLevels = \App\Module\Modules::on(\App\Module\Module::Biomes)
    ? (new BiomeAdminService())->levelsOnPlan((string) $here->plan)
    : [];
$data .= '<script>window.tiledBiomes = ' . json_encode($biomeCoverage, JSON_HEX_TAG | JSON_HEX_APOS)
    . '; window.tiledBiomeLevels = ' . json_encode($biomeLevels, JSON_HEX_TAG | JSON_HEX_APOS | JSON_FORCE_OBJECT)
    . '; if (window.paintBiomes) { window.paintBiomes(); } if (window.drawOutline) { window.drawOutline(); } if (window.applyTiledZoom) { window.applyTiledZoom(); }</script>';

/* Where this level already passes a digging limit: sent with the view so
 * the warning follows each change; warned, never refused */
$digWarnings = (new \App\Service\Map\DigLimitService())->breaches((string) $here->plan, (int) $here->z);
$where = $here->plan . ' · z ' . $here->z . ' · centre ' . $here->x . ',' . $here->y;
$data .= '<script>window.tiledDigWarnings = ' . json_encode($digWarnings, JSON_HEX_TAG | JSON_HEX_APOS)
    . '; window.tiledWhere = ' . json_encode($where, JSON_HEX_TAG | JSON_HEX_APOS)
    . '; window.tiledUndoNext = ' . json_encode($undo->next(), JSON_HEX_TAG | JSON_HEX_APOS)
    . '; if (window.showDigWarnings) { window.showDigWarnings(); }</script>';

// View-only mode: return just the map view HTML for AJAX refresh
if(!empty($_GET['view_only'])){
    echo $data;
    exit();
}

// The page head comes after the refresh branch: a refreshed board brings no second copy of the page's scripts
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

<style>
    .dig-warnings{background:#fff3cd;border:1px solid #d9a400;color:#6b4e00;border-radius:4px;padding:2px 8px;cursor:pointer}
    .dig-warnings[hidden]{display:none}
    .biome-legend[hidden]{display:none}
    .tiled-where{font-weight:bold;padding:2px 6px;white-space:nowrap}
    .tiled-goto{display:inline-flex;align-items:center;gap:3px;white-space:nowrap}
    .tiled-goto select{max-width:170px}
    .tiled-goto input[type=number]{width:3.5em}
    .tiled-goto #goto-xy{width:5.5em}
    .palette-search{width:100%;box-sizing:border-box;margin:4px 0 8px;padding:4px 8px}
    .palette-search-empty{font-size:.85em;opacity:.7}
    .palette-hidden{display:none !important}
    /* Emprise d\'un objet de décor, entourée sur le damier.
       Elle n\'était visible nulle part : on posait et on effaçait des
       morceaux sans jamais voir la figure. Le liseré plein dit ce qui est
       posé, le liseré d\'alerte les cases où il MANQUE un morceau. */
    .case.zone-pick { fill: rgba(255, 196, 0, 0.35); stroke: #d99a00; stroke-width: 2; }
    .case.scenery-outline {
        outline: 2px solid rgba(60, 130, 220, 0.9);
        outline-offset: -2px;
    }
    .case.scenery-hole {
        outline: 2px dashed rgba(220, 70, 70, 0.95);
        outline-offset: -2px;
    }

    /* Palette : une vignette par OBJET, pas par morceau. */
    .scenery-palette .scenery-object {
        border: 1px solid rgba(0, 0, 0, 0.15);
        margin: 1px;
        vertical-align: top;
    }

    /* Les morceaux qui composent la vignette ne reçoivent PAS le clic.
       Sans cela l\'événement a pour cible l\'image intérieure, que le
       désélecteur global ne reconnaît pas comme un outil de palette : la
       sélection était retirée aussitôt posée, et plus rien n\'était
       sélectionnable. */
    .scenery-palette .scenery-object img {
        pointer-events: none;
    }

    /* Découpe inconnue : la vignette groupe les morceaux mais la pose reste
       morceau par morceau — le liseré le dit. */
    .scenery-palette .scenery-object--unknown {
        border-style: dashed;
        border-color: rgba(180, 140, 60, 0.7);
    }

    /* Tiled editor specific layout - override body centering and ensure no overflow */
    html, body {
        height: 100%;
        overflow: hidden;
    }

    body {
        max-width: 100% !important;
        margin: 0 !important;
        padding: 0 !important;
    }

    /* Top toolbar for global tools - compact layout */
    .top-toolbar {
        background: rgba(255, 255, 255, 0.3);
        border-bottom: 2px solid #333;
        padding: 5px 15px;
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 15px;
        box-shadow: 0 2px 4px rgba(0,0,0,0.2);
        flex-wrap: nowrap;
    }

    .top-toolbar h3 {
        margin: 0;
        font-size: 12px;
        font-weight: bold;
    }

    /* Main layout container - perfectly fits remaining screen */
    .tiled-container {
        display: flex;
        height: calc(100vh - 50px); /* Account for compact toolbar */
        overflow: hidden;
    }

    /* Map container - left side. position:relative so the
       blocked-tile markers (position:absolute) anchor here and
       scroll with the map natively. */
    #map-view-container {
        position: relative;
        flex: 0 0 70%;
        overflow: auto;
        padding: 10px;
        box-sizing: border-box;
        background: rgba(255, 255, 255, 0.1);
    }

    /* The editor container scrolls a zoomed board, not the inner #view */
    #map-view-container #view {
        overflow: visible;
    }

    /* Tool palette - fixed right sidebar */
    .tool-sidebar {
        flex: 0 0 30%;
        overflow-y: auto;
        overflow-x: hidden;
        padding: 15px;
        background: var(--veil-light, rgba(255, 255, 255, 0.25));
        border-left: 3px solid rgba(0, 0, 0, 0.3);
        box-sizing: border-box;
    }

    .tool-sidebar h2 {
        position: sticky;
        top: 0;
        background: var(--surface, rgba(255, 255, 255, 0.95));
        color: var(--ink, inherit);
        margin: 0 0 15px 0;
        padding: 10px 0;
        z-index: 10;
        border-bottom: 2px solid #333;
        font-size: 18px;
        font-family: goudy;
        text-align: center;
        user-select: none;
        box-shadow: 0 2px 4px rgba(0,0,0,0.1);
    }

    .tool-sidebar details {
        margin-bottom: 15px;
    }

    .tool-sidebar summary {
        background: rgba(0, 0, 0, 0.1);
        padding: 8px;
        border-radius: 4px;
        margin-bottom: 5px;
        cursor: pointer;
    }

    .tool-sidebar summary:hover {
        background: rgba(0, 0, 0, 0.15);
    }

    .tool-sidebar img {
        max-width: 50px;
        height: auto;
    }

    #ajax-data {
        position: fixed;
        bottom: 10px;
        left: 10px;
        background: var(--surface, rgba(255, 255, 255, 0.95));
        color: var(--ink, inherit);
        padding: 10px;
        padding-top: 25px;
        border: 2px solid #333;
        border-radius: 4px;
        z-index: 100;
        box-shadow: 0 2px 8px rgba(0,0,0,0.3);
        display: none;
    }

    #ajax-data.has-content {
        display: block;
    }

    #ajax-data-close {
        position: absolute;
        top: 2px;
        right: 5px;
        background: transparent;
        border: none;
        font-size: 18px;
        cursor: pointer;
        padding: 0;
        width: 20px;
        height: 20px;
        line-height: 1;
        color: var(--ink, #333);
    }

    #ajax-data-close:hover {
        color: red;
    }

    .back-button {
        margin-right: 10px;
    }

    #tool-div {
        display: flex;
        gap: 5px;
        align-items: center;
        flex-wrap: nowrap;
        flex-direction: column;
    }

    #tool-div h3 {
        text-align: center;
        width: 100%;
    }

    #tool-div > div {
        display: flex;
        gap: 5px;
        align-items: center;
        justify-content: center;
    }

    .zone-tools-container {
        display: flex;
        gap: 5px;
        align-items: center;
        flex-wrap: wrap;
        max-width: 400px;
    }

    .zone-tools-container input {
        width: 60px;
        padding: 2px 4px;
        font-size: 12px;
    }

    .zone-tools-container button {
        padding: 4px 8px;
        font-size: 12px;
    }

    /* Tablet view */
    @media (max-width: 1024px) {
        .tiled-container {
            flex-direction: column;
        }

        #map-view-container {
            flex: 0 0 55%;
            height: 55vh;
        }

        .tool-sidebar {
            flex: 0 0 45%;
            height: calc(45vh - 70px);
            border-left: none;
            border-top: 3px solid rgba(0, 0, 0, 0.3);
        }

        .top-toolbar {
            flex-direction: row;
            justify-content: flex-start;
        }

        #tool-div {
            flex-direction: column;
            align-items: flex-start;
        }
    }

    /* Mobile view - optimized for touch */
    @media (max-width: 768px) {
        .back-button {
            position: fixed;
            top: 5px;
            left: 5px;
            z-index: 200;
            margin: 0;
        }

        .back-button button {
            padding: 6px 10px;
            font-size: 11px;
            min-height: 32px;
            opacity: 0.85;
        }

        .top-toolbar {
            padding: 5px;
            flex-direction: row;
            align-items: center;
            justify-content: center;
            gap: 5px;
            background: rgba(255, 255, 255, 0.9);
            border-bottom: 3px solid #333;
            flex-wrap: nowrap;
        }

        #tool-div {
            flex: 1 1 auto;
            justify-content: center;
            flex-wrap: nowrap;
            padding: 4px;
            background: rgba(0, 0, 0, 0.05);
            border-radius: 4px;
            gap: 3px;
        }

        #tool-div img {
            max-width: 32px;
            max-height: 32px;
        }

        .zone-tools-container {
            display: none !important;
        }

        .tiled-container {
            flex-direction: column;
            height: calc(100vh - 45px);
        }

        #map-view-container {
            flex: 0 0 30%;
            padding: 5px;
        }

        .tool-sidebar {
            flex: 0 0 70%;
            padding: 8px;
            -webkit-overflow-scrolling: touch;
            overflow-y: scroll;
        }

        .tool-sidebar h2 {
            font-size: 13px;
            padding: 6px 0;
            margin-bottom: 8px;
            background: rgba(255, 255, 255, 1);
            border: 1px solid #666;
            text-align: center;
        }

        .tool-sidebar img {
            max-width: 45px;
            min-height: 45px;
        }

        .tool-sidebar details {
            margin-bottom: 8px;
        }

        .tool-sidebar summary {
            padding: 10px 6px;
            font-size: 13px;
            min-height: 40px;
            display: flex;
            align-items: center;
        }

        button {
            padding: 8px 10px;
            font-size: 13px;
            min-height: 38px;
        }
    }

    /* Large phones - more balanced split */
    @media (min-width: 481px) and (max-width: 768px) {
        #map-view-container {
            flex: 0 0 45%;
        }

        .tool-sidebar {
            flex: 0 0 55%;
        }
    }

    /* Very small screens - prioritize tiles more */
    @media (max-width: 480px) {
        .top-toolbar {
            min-height: auto;
        }

        .tool-sidebar img {
            max-width: 35px;
        }

        #map-view-container {
            flex: 0 0 25%;
        }

        .tool-sidebar {
            flex: 0 0 75%;
        }
    }

    /* Very tall screens (like modern phones in portrait) - give more space to map */
    @media (min-height: 700px) and (max-width: 768px) {
        #map-view-container {
            flex: 0 0 40%;
        }

        .tool-sidebar {
            flex: 0 0 60%;
        }
    }

</style>

<!-- Top toolbar for global/zone tools -->
<div class="top-toolbar">
    <div class="back-button">
        <a href="index.php"><button>← Retour</button></a>
        <span id="tiled-where" class="tiled-where" hidden></span>
        <span class="tiled-goto" title="Plan, niveau et case au centre de la vue">
            <select id="goto-plan" aria-label="Plan">' . $gotoOptions . '</select>
            <button type="button" id="goto-z-down" title="Niveau du dessous">▼</button>
            <span class="tiled-goto-z">z <input type="number" id="goto-z" value="' . (int) $here->z . '" aria-label="Niveau z"></span>
            <button type="button" id="goto-z-up" title="Niveau du dessus">▲</button>
            <input type="text" id="goto-xy" value="' . (int) $here->x . ',' . (int) $here->y . '" aria-label="Case x,y" title="Case au centre : x,y">
            <button type="button" id="goto-apply">Aller</button>
            <button type="button" id="goto-self" title="Revenir sur la case de votre personnage">Mon personnage</button>
        </span>
        <button type="button" id="tiled-undo" disabled>↶ Annuler</button>
        <button id="tiled-zoom-in" type="button" title="Zoomer (Ctrl + molette)" aria-label="Zoomer">+</button>
        <button id="tiled-zoom-out" type="button" title="Dézoomer (Ctrl + molette)" aria-label="Dézoomer" disabled>-</button>
        <button id="toggle-blocked-tiles" type="button" title="Afficher les cases bloquantes (murs, joueurs, déclencheurs « interdit »)">⛔ Cases bloquantes</button>
        '. (\App\Module\Modules::on(\App\Module\Module::Biomes)
            ? '<button id="toggle-biomes" type="button" title="Colorer chaque case selon son biome (celui du dessus là où plusieurs se chevauchent ; une case rayée appartient à chacun de ses biomes)">🗺️ Biomes</button>'
                . '<span id="biome-legend" class="biome-legend" hidden></span>'
            : '') .'
        <button id="dig-warnings" type="button" class="dig-warnings" hidden></button>
    </div>

    <div id="tool-div">';

include $_SERVER['DOCUMENT_ROOT'].'/scripts/tiled/display_tools.php';

echo '</div>

    <div class="zone-tools-container">';

include $_SERVER['DOCUMENT_ROOT'].'/scripts/tiled/display_mass_tools.php';

echo '</div>
</div>

<div class="tiled-container">
    <!-- Map view on the left -->
    <div id="map-view-container">
        <script src="js/modal.js?v=20261218"></script>
        ';

echo $data;

echo '
    </div>

    <!-- Tool palette sidebar on the right -->
    <div class="tool-sidebar">
        <h2>🎨 Palette</h2>
        <input type="search" id="palette-search" class="palette-search" placeholder="Chercher dans la palette (nom de l\'image)" autocomplete="off">
        <p id="palette-search-empty" class="palette-search-empty" hidden>Aucune image ne correspond.</p>';

/* Images hidden from the palettes in admin → Tuiles & images: one query,
   then an isset() per thumbnail. Without the table, the palette stays whole. */
try {
    $hiddenTiles = (new \App\Service\TilePaletteVisibilityService())->hiddenByLayer();
} catch (Throwable $hiddenTilesError) {
    $hiddenTiles = [];
}

include $_SERVER['DOCUMENT_ROOT'].'/scripts/tiled/display_indestructibles.php';

if (\App\Module\Modules::on(\App\Module\Module::Biomes)) {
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

<script>
/* The digging limits this level already passes: a button that says how many, the list on a click */
window.showDigWarnings = function () {
    const button = document.getElementById("dig-warnings");
    const lines = window.tiledDigWarnings || [];
    button.hidden = lines.length === 0;
    button.textContent = "⚠ Limites de creusage dépassées (" + lines.length + ")";
    button.title = lines.join("\n");
    document.getElementById("tiled-where").textContent = window.tiledWhere || "";
    const undoButton = document.getElementById("tiled-undo");
    undoButton.disabled = !window.tiledUndoNext;
    undoButton.title = window.tiledUndoNext ? "Annuler : " + window.tiledUndoNext + " (Ctrl + Z)" : "Rien à annuler";
};

/* Undo the last change: the server says what it took back, the board follows */
const tiledUndo = function () {
    if (!window.tiledUndoNext) {
        return;
    }
    $.post("tiled.php", {type: "undo"}, function (answer) {
        showTiledMessage(answer);
        $.get("tiled.php", {view_only: 1}, replaceBoard);
    });
};
document.getElementById("tiled-undo").addEventListener("click", tiledUndo);
document.addEventListener("keydown", function (e) {
    if ((e.ctrlKey || e.metaKey) && !e.shiftKey && e.key.toLowerCase() === "z" && !e.target.closest("input, textarea, select")) {
        e.preventDefault();
        tiledUndo();
    }
});
document.getElementById("dig-warnings").addEventListener("click", function () {
    aooAlert("Les galeries de ce niveau dépassent déjà les limites de creusage. Les joueurs ne pourront pas creuser à ces endroits.\n\n" + (window.tiledDigWarnings || []).join("\n"));
});
window.showDigWarnings();

/* « Aller » : the camera moves there, then the whole page reloads (the palette depends on the plan and level) */
(function () {
    const go = function () {
        const xy = document.getElementById("goto-xy").value.split(",").map(function (v) { return v.trim(); });
        if (xy.length !== 2 || !/^-?\d+$/.test(xy[0]) || !/^-?\d+$/.test(xy[1]) || !/^-?\d+$/.test(document.getElementById("goto-z").value)) {
            aooAlert("Indiquez la case en x,y et le niveau en nombres entiers, par exemple 4,-2.");
            return;
        }
        $.post("tiled.php", {type: "goto", plan: document.getElementById("goto-plan").value, z: document.getElementById("goto-z").value, x: xy[0], y: xy[1]})
            .done(function () { location.reload(); })
            .fail(function (r) { aooAlert(r.responseText || "Déplacement impossible."); });
    };
    const step = function (delta) {
        const z = document.getElementById("goto-z");
        z.value = (parseInt(z.value, 10) || 0) + delta;
        go();
    };
    document.getElementById("goto-apply").addEventListener("click", go);
    document.getElementById("goto-self").addEventListener("click", function () {
        $.post("tiled.php", {type: "goto_self"}).done(function () { location.reload(); });
    });
    document.getElementById("goto-plan").addEventListener("change", go);
    document.getElementById("goto-z-down").addEventListener("click", function () { step(-1); });
    document.getElementById("goto-z-up").addEventListener("click", function () { step(1); });
    ["goto-z", "goto-xy"].forEach(function (id) {
        document.getElementById(id).addEventListener("keydown", function (e) { if (e.key === "Enter") { go(); } });
    });
})();
</script>

<script>
// Close ajax-data box when clicking the X button
document.addEventListener("DOMContentLoaded", function() {
    const closeBtn = document.getElementById("ajax-data-close");
    const ajaxData = document.getElementById("ajax-data");

    if(closeBtn && ajaxData) {
        closeBtn.addEventListener("click", function(e) {
            e.stopPropagation();
            ajaxData.innerHTML = \'<button id="ajax-data-close" title="Fermer">✕</button>\';
            ajaxData.classList.remove("has-content");
            // Re-bind the close button
            const newCloseBtn = document.getElementById("ajax-data-close");
            if(newCloseBtn) {
                newCloseBtn.addEventListener("click", arguments.callee);
            }
        });
    }
});
</script>
';

use App\View\ModalView;
$modalView = new ModalView();
$modalView->displayModal('tile-info','info-display');

?>


<style>
.custom-cursor {
    position: absolute;
    width: 50px;
    height: 50px;
    pointer-events: none;
    z-index: 1000;
}

/* Curseur d\'OBJET : la figure entière, à l\'échelle de la carte.
   Le curseur simple est une image de 50×50 ; il ne montrait qu\'un morceau,
   si bien qu\'on posait un fort de quatorze cases en ne voyant qu\'un pan de
   mur. Celui-ci porte les morceaux à leur place, en semi-transparence pour
   qu\'on distingue la carte dessous. */
.custom-cursor--object {
    width: auto;
    height: auto;
    opacity: 0.75;
}
</style>

<script src="js/admin-tools.js?v=20261218"></script>
<script src="js/blocked-tiles.js?v=20260727"></script>
<script src="js/tiled.js?v=20261218d"></script>
<script src="js/zoom-gestures.js?v=<?= \App\View\Hud\HudLayoutView::VERSION ?>"></script>
<script>
/* Zoom of the board, as on the game board: the buttons and Ctrl+wheel or
   pinch (js/zoom-gestures.js). Zoom 1 is the board's own fit; beyond, the
   SVG gets an explicit size and the container scrolls, the point at its
   centre staying there. Applied again after each AJAX refresh of the board. */
document.addEventListener("DOMContentLoaded", function() {
    var container = document.getElementById("map-view-container");
    var ZOOM_STEP = 1.25;
    var ZOOM_MAX = 4;
    var zoom = 1;

    window.applyTiledZoom = function() {
        var svg = document.getElementById("svg-view");
        if (!svg) return;
        /* Zoom 1 fits the view's width, at most the board's own size; computed
           rather than measured, so the scroll stays put through a refresh */
        var viewBox = svg.viewBox.baseVal;
        var fitted = Math.min(document.getElementById("view").clientWidth, viewBox.width);
        svg.style.width = zoom > 1 ? fitted * zoom + "px" : "";
        svg.style.height = zoom > 1 ? fitted * zoom * viewBox.height / viewBox.width + "px" : "";
        svg.style.maxWidth = zoom > 1 ? "none" : "";
        document.getElementById("tiled-zoom-in").disabled = zoom >= ZOOM_MAX;
        document.getElementById("tiled-zoom-out").disabled = zoom <= 1;
        /* the blocked-tile markers are placed in pixels: redrawn on resize */
        window.dispatchEvent(new Event("resize"));
    };

    function setZoom(z) {
        var cx = (container.scrollLeft + container.clientWidth / 2) / container.scrollWidth;
        var cy = (container.scrollTop + container.clientHeight / 2) / container.scrollHeight;
        zoom = Math.min(ZOOM_MAX, Math.max(1, z));
        window.applyTiledZoom();
        container.scrollLeft = cx * container.scrollWidth - container.clientWidth / 2;
        container.scrollTop = cy * container.scrollHeight - container.clientHeight / 2;
    }

    document.getElementById("tiled-zoom-in").addEventListener("click", function() { setZoom(zoom * ZOOM_STEP); });
    document.getElementById("tiled-zoom-out").addEventListener("click", function() { setZoom(zoom / ZOOM_STEP); });
    window.zoomGestures(container, function() { return zoom; }, setZoom, ZOOM_STEP);
});
</script>
<script>
/* Tiled editor: toggle the "blocked tiles" overlay so admins can
   verify forbidden triggers / walls / players visually. Reuses
   the same blocked-tile-marker class as in-game and the tutorial
   so the visual is identical everywhere — tiled has no concurrent
   tutorial or showBlockedTiles caller, so no marker collision. */
document.addEventListener("DOMContentLoaded", function() {
    var btn = document.getElementById("toggle-blocked-tiles");
    if (!btn) return;
    var $container = $("#map-view-container");
    var on = false;
    function redraw() {
        if (on) window.drawBlockedTileMarkers(null, "blocked-tile-marker", $container);
    }
    btn.addEventListener("click", function() {
        on = !on;
        btn.classList.toggle("active", on);
        if (on) {
            redraw();
        } else {
            window.clearBlockedTileMarkers("blocked-tile-marker");
        }
    });
    /* Markers live inside #map-view-container (position:absolute),
       so scrolling the container moves them natively — no scroll
       listener needed. Resize still requires a redraw because the
       container dimensions change. */
    window.addEventListener("resize", redraw);
});
</script>
<script>
/* Tiled editor: tint each cell with the colour of its top biome, draw the
   borders where the top biome changes, stripe the cells under several
   biomes and list the biomes on screen. The data comes with the view (window.tiledBiomes); the view
   calls paintBiomes again after each AJAX refresh of the board. */
document.addEventListener("DOMContentLoaded", function() {
    const button = document.getElementById("toggle-biomes");
    if (!button) return;
    const legend = document.getElementById("biome-legend");
    const SVG_NS = "http://www.w3.org/2000/svg";
    const BORDER_WIDTH = 3;
    let on = false;

    const STRIPE_WIDTH = 6;

    function paintCell(rect, biomeIds, biomes) {
        if (!on || !biomeIds) {
            rect.setAttribute("fill", "transparent");
            rect.removeAttribute("fill-opacity");
            return;
        }
        rect.setAttribute("fill", biomeIds.length > 1
            ? "url(#" + stripes(rect.ownerSVGElement, biomeIds, biomes) + ")"
            : biomes[biomeIds[0]].color);
        rect.setAttribute("fill-opacity", "0.45");
    }

    /* A cell under several biomes belongs to each of
       them: diagonal stripes of their colours, one pattern per set of biomes */
    function stripes(svg, biomeIds, biomes) {
        const id = "biome-stripes-" + biomeIds.join("-");
        if (svg.getElementById(id)) return id;
        const defs = svg.querySelector("defs") || svg.insertBefore(document.createElementNS(SVG_NS, "defs"), svg.firstChild);
        const pattern = document.createElementNS(SVG_NS, "pattern");
        pattern.setAttribute("id", id);
        pattern.setAttribute("patternUnits", "userSpaceOnUse");
        pattern.setAttribute("width", STRIPE_WIDTH * biomeIds.length);
        pattern.setAttribute("height", STRIPE_WIDTH);
        pattern.setAttribute("patternTransform", "rotate(45)");
        biomeIds.forEach(function(biomeId, i) {
            const band = document.createElementNS(SVG_NS, "rect");
            band.setAttribute("x", STRIPE_WIDTH * i);
            band.setAttribute("width", STRIPE_WIDTH);
            band.setAttribute("height", STRIPE_WIDTH);
            band.setAttribute("fill", biomes[biomeId].color);
            pattern.appendChild(band);
        });
        defs.appendChild(pattern);
        return id;
    }

    /* Where the top biome changes between two cells, a line on their shared
       side: the border follows the zone's outline, whatever the ground. A cell
       under several biomes is striped in all their colours. */
    function drawBorders(rects, cells, biomes) {
        const axes = screenAxes(rects);
        rects.forEach(function(rect, key) {
            const ids = cells[key] || [];
            if (ids.length === 0) return;
            const [x, y] = key.split(",").map(Number);
            [[1, 0], [-1, 0], [0, 1], [0, -1]].forEach(function([dx, dy]) {
                const neighbourKey = (x + dx) + "," + (y + dy);
                const neighbourTop = (cells[neighbourKey] || [])[0];
                if (!rects.has(neighbourKey) || neighbourTop === ids[0]) return;
                const color = borderColor(biomes[ids[0]].color, biomes[neighbourTop === undefined ? ids[0] : neighbourTop].color);
                rect.parentNode.appendChild(side(rect, {x: dx * axes.x, y: dy * axes.y}, color));
            });
        });
    }

    /* Which way x and y run on screen (+1 or -1), read from two neighbouring
       cells: the board draws y upwards, the SVG counts it downwards */
    function screenAxes(rects) {
        for (const [key, rect] of rects) {
            const [x, y] = key.split(",").map(Number);
            const right = rects.get((x + 1) + "," + y);
            const above = rects.get(x + "," + (y + 1));
            if (right && above) {
                const box = boxOf(rect);
                return {x: Math.sign(boxOf(right).x - box.x), y: Math.sign(boxOf(above).y - box.y)};
            }
        }
        return {x: 1, y: -1};
    }

    /* Opposite hue of the two biomes' mix, fully saturated: it stands out
       against both tints, where a plain RGB inversion of a mid tone is grey. */
    function borderColor(colorA, colorB) {
        const rgb = hex => [1, 3, 5].map(i => parseInt(hex.slice(i, i + 2), 16));
        const [r, g, b] = rgb(colorA).map((channel, i) => (channel + rgb(colorB)[i]) / 2);
        const max = Math.max(r, g, b);
        const delta = max - Math.min(r, g, b);
        /* Hue in sixths of the circle, from whichever channel is strongest */
        let sixths = 0;
        if (delta > 0 && max === r) {
            sixths = ((g - b) / delta) % 6;
        } else if (delta > 0 && max === g) {
            sixths = (b - r) / delta + 2;
        } else if (delta > 0) {
            sixths = (r - g) / delta + 4;
        }
        return "hsl(" + Math.round(sixths * 60 + 180) + ", 100%, 50%)";
    }

    /* The cell's whole side in screen direction `toward` */
    function side(rect, toward, color) {
        const box = boxOf(rect);
        const centre = {x: box.x + box.size / 2, y: box.y + box.size / 2};
        const sideX = centre.x + toward.x * box.size / 2;
        const sideY = centre.y + toward.y * box.size / 2;
        return line(toward.x !== 0
            ? {x1: sideX, x2: sideX, y1: box.y, y2: box.y + box.size}
            : {x1: box.x, x2: box.x + box.size, y1: sideY, y2: sideY}, color);
    }

    function line(ends, color) {
        const element = document.createElementNS(SVG_NS, "line");
        Object.entries(ends).forEach(([name, value]) => element.setAttribute(name, value));
        element.setAttribute("class", "biome-border");
        element.setAttribute("stroke", color);
        element.setAttribute("stroke-width", BORDER_WIDTH);
        element.setAttribute("stroke-linecap", "round");
        element.setAttribute("pointer-events", "none");
        return element;
    }

    function boxOf(rect) {
        return {x: +rect.getAttribute("x"), y: +rect.getAttribute("y"), size: +rect.getAttribute("width")};
    }

    function fillLegend(shownIds, biomes) {
        const levels = window.tiledBiomeLevels || {};
        legend.replaceChildren(...[...shownIds].map(function(id) {
            const chip = document.createElement("span");
            chip.className = "biome-chip";
            chip.style.setProperty("--biome-color", biomes[id].color);
            chip.textContent = biomes[id].name;
            /* A type found by default on this level has no levels of its own */
            if (levels[id]) addLevels(chip, levels[id]);
            return chip;
        }));
        const elsewhere = Object.entries(levels).filter(([id, biome]) =>
            !shownIds.has(id) && (biome.z_min !== null || biome.z_max !== null));
        if (elsewhere.length > 0) {
            const group = document.createElement("span");
            group.textContent = "Limités à certains niveaux, hors de cette vue : ";
            elsewhere.forEach(function([, biome]) {
                const chip = document.createElement("span");
                chip.className = "biome-chip";
                chip.textContent = biome.name;
                addLevels(chip, biome);
                group.appendChild(chip);
            });
            legend.appendChild(group);
        }
        legend.hidden = !on || legend.childElementCount === 0;
    }

    function levelsText(biome) {
        if (biome.z_min === null && biome.z_max === null) return "tous niveaux";
        if (biome.z_min === biome.z_max) return "z " + biome.z_min;
        if (biome.z_min === null) return "z " + biome.z_max + " et moins";
        if (biome.z_max === null) return "z " + biome.z_min + " et plus";
        return "z " + biome.z_min + " à " + biome.z_max;
    }

    function addLevels(chip, biome) {
        const button = document.createElement("button");
        button.type = "button";
        button.className = "biome-levels";
        button.title = "Changer les niveaux de ce biome";
        button.textContent = levelsText(biome);
        button.addEventListener("click", () => askLevels(biome));
        chip.appendChild(button);
    }

    async function askLevels(biome) {
        const ask = (which, value) => aooPrompt("Niveau z le plus " + which + " de « " + biome.name + " » (vide : aucune limite)", value === null ? "" : value);
        const zMin = await ask("bas", biome.z_min);
        if (zMin === null) return;
        const zMax = await ask("haut", biome.z_max);
        if (zMax === null) return;
        if (![zMin, zMax].every(z => /^\s*(-?\d+)?\s*$/.test(z))) {
            aooAlert("Un niveau z est un nombre entier.");
            return;
        }
        const refusal = await $.post("tiled.php", {biome_levels: biome.id, z_min: zMin, z_max: zMax});
        if (refusal) {
            aooAlert(refusal);
            return;
        }
        $.get("tiled.php", {view_only: 1}, replaceBoard);
    }

    window.paintBiomes = function() {
        const data = window.tiledBiomes || {biomes: {}, cells: {}};
        const shownIds = new Set();
        const rects = new Map();
        document.querySelectorAll("#map-view-container .biome-border").forEach(line => line.remove());
        document.querySelectorAll("#map-view-container rect.case[data-coords]").forEach(function(rect) {
            const biomeIds = data.cells[rect.dataset.coords];
            rects.set(rect.dataset.coords, rect);
            paintCell(rect, biomeIds, data.biomes);
            if (on && biomeIds) biomeIds.forEach(id => shownIds.add(id));
        });
        if (on) drawBorders(rects, data.cells, data.biomes);
        fillLegend(shownIds, data.biomes);
    };

    button.addEventListener("click", function() {
        on = !on;
        button.classList.toggle("active", on);
        window.paintBiomes();
    });
});
</script>
<style>
#toggle-biomes.active {
    background: #3f6b4f;
    color: #fff;
}
.biome-legend {
    display: inline-flex;
    flex-wrap: wrap;
    gap: 4px;
    margin-left: 6px;
    vertical-align: middle;
}
.biome-levels {
    margin-left: 6px;
    padding: 0 4px;
    font-size: 11px;
    cursor: pointer;
}
.biome-chip {
    border-left: 12px solid var(--biome-color);
    background: rgba(255, 255, 255, 0.85);
    padding: 0 6px;
    font-size: 12px;
}
#toggle-blocked-tiles.active {
    background: #c0392b;
    color: #fff;
}
</style>




