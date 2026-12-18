<?php
use App\Service\BuildingService;
use App\Service\ResourcePaletteService;
use App\Service\CellShadeService;
use App\Service\Map\ResourceObjectService;
use App\Service\Map\SceneryObjectService;
use Classes\Db;

if($_POST['type'] == 'eraser'){
    include 'erase_map.php';
} elseif($_POST['type'] === 'biome_brush'){

    /* One click paints the whole biome on top at the cell. In zone mode this
       script runs once per cell: a cell already painted by an earlier stroke
       of the same request is skipped. */
    $biomePainted ??= [];
    if (!isset($biomePainted[(int) $coordsId])) {
        try {
            $painted = ($biomeBrush ??= new \App\Service\Map\BiomeBrushService())->paintBiome((int) $coordsId);
            $biomePainted += array_fill_keys($painted['coords'], true);
            echo $painted['biome'] === null
                ? 'aucun biome sur cette case '
                : $painted['biome'] . ' : ' . count($painted['coords']) . ' case(s) peinte(s) ';
            if ($painted['generated'] > 0) {
                echo '(' . $painted['generated'] . ' transition(s) générée(s) vers les sols voisins) ';
            }
            foreach ($painted['missing'] as $corners) {
                echo '(transition manquante : ' . $corners . ') ';
            }
            foreach ($painted['errors'] as $error) {
                echo '(génération impossible : ' . $error . ') ';
            }
            if ($painted['unreadable'] !== []) {
                echo '(bord non raccordé : ' . implode(', ', $painted['unreadable'])
                    . ' n\'appartient à aucun terrain, classez-le dans Transitions de terrain) ';
            }
        } catch (\InvalidArgumentException $e) {
            echo 'refusé : ' . $e->getMessage() . ' ';
        }
    }
} elseif($_POST['type'] == 'buildings'){

    /* Poser un bâtiment = créer une ENTITÉ (PV du type, attaquable) — le
       service valide le type et l'occupation de la case. La cible se relit
       depuis $coordsId : en mode zone, seul lui est fiable par itération. */
    $res = (new Db())->exe('SELECT x, y, z, plan FROM coords WHERE id = ?', array($coordsId));
    $goCoords = (object) $res->fetch_assoc();

    try {
        /* Depuis l'éditeur, on pose PAR-DESSUS le décor : c'est un geste
         * d'animateur — cacher quelque chose derrière une statue — quand un
         * joueur, lui, ne bâtit pas au travers. */
        // "type@file": a brush carrying one of the type's stock images.
        [$buildingType, $imageFile] = array_pad(explode('@', (string) $_POST['src'], 2), 2, null);
        $buildingId = (new BuildingService())->place(
            $buildingType, $goCoords, null, '', null, overScenery: true,
            image: $imageFile === null ? null : 'img/avatars/' . $buildingType . '/' . basename($imageFile)
        );

        echo 'bâtiment #'. $buildingId .' ';

        $godId = (int) ($_POST['params'] ?? 0);
        if ($godId !== 0) {
            (new BuildingService())->setGod($buildingId, $godId);
            echo 'dieu #'. $godId .' ';
        }
    } catch (\InvalidArgumentException $e) {

        echo 'refusé : '. $e->getMessage() .' ';
    }

} else {


    if(!in_array($_POST['type'], array('tiles','foregrounds','resources','triggers','elements','marks','dialogs','plants','routes','materials'))){

        exit('error type');
    }

    // The angle the brush was turned to (mouse wheel); anything else lands straight
    $rotation = (int) ($_POST['rotation'] ?? 0);
    if(!in_array($rotation, \App\Service\TiledMapService::ROTATIONS, true)){
        $rotation = 0;
    }

    /* L'ombre n'est plus un decor mais une INTENSITE de case.
     *
     * Le geste de l'animateur ne change pas d'un poil : il prend le meme
     * pinceau dans la meme palette, et re-cliquer fonce davantage — c'est ce
     * qu'il faisait deja en empilant des lignes. Seul le stockage change :
     * un niveau sur la case au lieu de N lignes de decor.
     *
     * Le plafond est celui DU PLAN edite (CellShadeService : reglage de plan,
     * defaut du tableau de bord admin sinon) : au-dela, un clic reste sans
     * effet visible plutot que de gonfler un compteur sans fin. */
    if ($_POST['type'] === 'foregrounds' && $_POST['src'] === 'ombre') {
        $shadeMax = (new CellShadeService())->forPlan($player->coords->plan)['max'];

        (new Db())->exe(
            'UPDATE coords SET shade = LEAST(shade + 1, ?) WHERE id = ?',
            [$shadeMax, $coordsId]
        );
        \App\Service\Map\BoardChanges::cellId((int) $coordsId);

        echo 'ombre';

        /* `return` et non `exit` : ce fichier est INCLUS dans une boucle quand
           on peint une zone (tiled.php). Un exit s'arrêterait à la première
           case, et le pinceau de zone n'ombrerait qu'un carreau. */
        return;
    }

    // Only the types still laid as resources on this plan are accepted
    if($_POST['type'] == 'resources' && !ResourcePaletteService::isAuthorable($_POST['src'], $player->coords->plan)){

        exit('error: mur « '. $_POST['src'] .' » — les obstacles se posent en tant que bâtiments (admin → Bâtiments)');
    }


    $db = new Db();

    /* Un décor multi-cases se pose EN ENTIER.
     *
     * L'animateur prend un morceau dans la palette — n'importe lequel — et
     * clique : la figure se pose alignée pour que CE morceau tombe sur la
     * case visée. Le geste ne change pas, seul le résultat : il n'a plus à
     * placer quatorze morceaux à la main pour un fort, ni à se souvenir de
     * la découpe.
     *
     * Une famille sans découpe connue — décor d'une seule case, ou famille
     * que la carte ne permet pas de trancher — retombe sur la pose simple.
     * On ne devine pas une figure. */
    if ($_POST['type'] === 'foregrounds') {
        $origin = $db->exe('SELECT x, y, z, plan FROM coords WHERE id = ?', [$coordsId])->fetch_object();

        $placed = (new SceneryObjectService())->placeObject(
            $_POST['src'],
            (int) $origin->x,
            (int) $origin->y,
            (int) $origin->z,
            (string) $origin->plan
        );

        if ($placed > 0) {
            \App\Service\Map\BoardChanges::cellId((int) $coordsId);
            echo 'foregrounds (' . $placed . ' morceaux)';

            return;
        }
    }

    /* Une ressource est une ENTITÉ depuis sa conversion. La poser en ligne de
     * couche l'écrivait dans une table que plus personne ne lit : le pinceau
     * répondait « resources », et la partie ne voyait aucun arbre.
     *
     * Du champ « damages » de la palette il ne reste qu'un sens : -2 pose une
     * ressource déjà épuisée, qui repoussera à son heure. */
    if ($_POST['type'] === 'resources') {
        $resourceId = (new ResourceObjectService())->placeAt(
            $_POST['src'],
            (int) $coordsId,
            (int) ($_POST['params'] ?? -1) === -2
        );

        echo 'ressource #' . $resourceId;

        \App\Service\Map\BoardChanges::cellId((int) $coordsId);

        return;
    }

    /* Une plante est une ENTITÉ comme une ressource, à ceci près qu'on marche
       dessus : sa case prend `part`, et c'est son type qui dit qu'elle ne
       bloque pas. Le pinceau, lui, ne change pas de geste. */
    if ($_POST['type'] === 'plants') {
        $plantId = \App\Service\PlantsService::plantAt((string) $_POST['src'], (int) $coordsId);

        echo 'plante #' . $plantId;

        \App\Service\Map\BoardChanges::cellId((int) $coordsId);

        return;
    }

    /* A road is an entity like a plant is: walked on, blocking nothing, and
       now carrying life, an owner and decay. The brush is unchanged — the
       palette still says "routes" — only what the server stores differs, so
       whoever draws maps sees no difference. */
    if ($_POST['type'] === 'routes') {
        $laid = (new \App\Service\Map\GroundLayerService())->lay(
            'routes',
            (string) $_POST['src'],
            $db->exe('SELECT x, y, z, plan FROM coords WHERE id = ?', [$coordsId])->fetch_object(),
            (int) $player->id
        );

        echo $laid['ok'] ? 'route' : $laid['message'];

        return;
    }

    /* An element goes through the one door that knows the cell's rules:
       one element, and a floor under it. */
    if ($_POST['type'] === 'elements') {
        echo \Classes\Element::put($_POST['src'], (int) $coordsId, \Classes\Element::DURATION_INFINITE, $rotation)
            ? 'elements'
            : 'refusé : un autre élément occupe la case, ou elle n\'a pas de sol';

        return;
    }

    // A cell holds one material
    if ($_POST['type'] === 'materials') {
        (new \App\Service\Map\MaterialService())->paint((string) $_POST['src'], (int) $coordsId);
        \App\Service\Map\BoardChanges::cellId((int) $coordsId);
        echo 'matière';

        return;
    }

    $values = array(
        'name'=>$_POST['src'],
        'coords_id'=>$coordsId
    );
    if($_POST['type'] === 'tiles'){
        $values['rotation'] = $rotation;
        /* Tiles stack on purpose (a rune or a ladder over a cave floor), but
           the same tile twice on a cell is a click too many: it replaces itself */
        $db->exe('DELETE FROM map_tiles WHERE coords_id = ? AND name = ?', [(int) $coordsId, (string) $_POST['src']]);
    }

    echo $_POST['type'];

    $db->insert('map_'. $_POST['type'], $values);

    if(!empty($_POST['params'])){
        
        /* Le cas particulier des ressources (damages) a disparu avec la ligne
           de couche : la pose d'une ressource retourne plus haut, et son état
           part avec elle. */
        $lastId = $db->get_last_id('map_'. $_POST['type']);

        $sql = 'UPDATE map_'. $_POST['type'] .' SET params = ? WHERE id = ?';

        $db->exe($sql, array($_POST['params'], $lastId));

        echo '
            params: '. $_POST['params'];
    }
}

/* Idem à la pose : `BuildingService::place` rafraîchit déjà pour les
 * bâtiments, mais rien ne le faisait pour un sol, un décor ou une
 * ressource. */
\App\Service\Map\BoardChanges::cellId((int) $coordsId);
