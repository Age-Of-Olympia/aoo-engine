<?php
use App\Factory\PlayerFactory;
use Classes\Db;
use Classes\View;
use Classes\Log;
use Classes\Item;
use Classes\Element;
require_once('config.php');


/* A refused step: the alert, then the arrow js/view.js swapped for its
 * gear is given back — no reload. paid: the attempt spent something (a
 * failed dig), the pills and panels refresh in place (aooReload). */
function refuseStep(string $message, bool $paid = false): never
{
    echo '<script>aooAlert(' . json_encode($message, JSON_UNESCAPED_UNICODE) . ');'
        . '$("#go-img").attr("href", "img/ui/view/arrow.webp");'
        . 'if (typeof window.bindMapView === "function") { window.bindMapView(false, true); }'
        . ($paid ? 'aooReload();' : '')
        . '</script>';
    exit();
}


if(!isset($_POST['coords'])){

    exit('error coords');
}


$coords = explode(',', $_POST['coords']);

// Validate coords array has both x and y
if(count($coords) < 2){
    exit('error coords format');
}

$player = PlayerFactory::active();

if($player->getRemaining('mvt') < 1){

    refuseStep('Pas assez de Mouvements.');
}

$player->getCoords();


$goCoords = (object) array(
    'x'=>$coords[0],
    'y'=>$coords[1],
    'z'=>$player->coords->z,
    'plan'=>$player->coords->plan
);

$originalGooCoords=$goCoords;

if(!is_numeric($goCoords->x) || !is_numeric($goCoords->y)){

    exit('error coords numeric');
}


// distance
if(View::get_distance($player->coords, $goCoords) > 1){

    exit('error distance');
}


$coordsId = View::get_coords_id($goCoords);
$goCoords->coordsId=$coordsId;

$db = new Db();


/* La règle du pas vit désormais dans TileOccupancyService — source unique,
 * appelable, testée. Elle était ici en deux morceaux : cette requête, et le
 * script inclus plus bas pour les cases interdites.
 *
 * Elle change sur un point, et c'est voulu : la sous-requête d'entités était
 * construite DANS le `if ($planJson = …)`, si bien que sur les vingt plans
 * sans fichier JSON aucune entité ne bloquait le pas — on traversait les murs
 * de praetorium_save, praetorium_dark, temple… 2 819 entités concernées.
 *
 * La règle est maintenant « bloquer, c'est être vu » : les structures font
 * partie du décor et bloquent toujours, les personnages suivent la visibilité
 * du plan et leur mode discret. Sortir simplement la sous-requête du `if`
 * aurait produit l'inverse — le rendu cache les joueurs de ces plans, on
 * aurait obtenu des murs invisibles. */
$planJson = plans()->read($player->coords->plan);

$refusal = (new \App\Service\Map\TileOccupancyService())->stepRefusal(
    (int) $coordsId,
    (int) $player->id,
    \App\Service\Map\TileOccupancyService::charactersVisibleOn($planJson ?: null)
);

if($refusal !== null){

    refuseStep($refusal);
}


/* Les plantes ont quitté cette union : marcher sur une fleur ne la cueille
   plus. Elle rejoint la bourse au sol, et le bouton la ramasse — comme un
   objet posé là. Restent les déclencheurs, qui eux se déclenchent au pas. */
$sql = '
SELECT *, "triggers" AS whichTable FROM map_triggers WHERE coords_id = ?

ORDER BY id DESC
';

$res = $db->exe($sql, array($coordsId));
$db->beginTransaction();
if($res->num_rows){


    while($row = $res->fetch_object()){


        $path = 'scripts/map/triggers/'. $row->name .'.php';

        /* Un déclencheur dont le gestionnaire n'existe plus ne fait rien, il
         * n'arrête pas le joueur. Trois noms ont survécu au retrait de leur
         * code — altar, enter, exit — et marcher sur l'un d'eux répondait
         * « error trigger path » au lieu du déplacement. Le nom reste posé et
         * visible dans les éditeurs, pour qu'on puisse le retirer.
         *
         * `grow` passe aussi par là sans être une anomalie : c'est un point de
         * pousse, lu par le cron des plantes, jamais au pas. D'où le journal
         * réservé aux noms dont PLUS PERSONNE ne se sert. */
        if(!file_exists($path)){

            if(!\App\Service\TriggerPaletteService::isKnown($row->name)){

                error_log('[go] déclencheur sans consommateur, ignoré : '. $row->name);
            }

            continue;
        }

        $triggerId = $row->id;
        $params = $row->params;

        include($path);

        // A trigger that moved the player elsewhere (`elevate`) ends the cell's triggers
        if (!empty($stopTriggers)) {
            break;
        }
    }
}


// A full cell, underground or of a material: the step digs it
if((new \App\Service\Map\SolidGroundService())->isFull($goCoords)){


    if(!isset($player->caracs)){


        $player->get_caracs();
    }


    // Forbidden by the material: said before asking to dig bare-handed
    $digRefusal = (new \App\Service\Map\MaterialService())->digRefusal($goCoords);
    if($digRefusal !== null){

        refuseStep($digRefusal);
    }

    // Too much dug around, or in the biome: admins too, walls raise the local limit
    $digLimit = (new \App\Service\Map\DigLimitService())->refusal($goCoords);
    if($digLimit !== null){

        refuseStep($digLimit);
    }

    /* Creuser sans Pioche inflige un malus : confirmation AVANT
     * de dépenser quoi que ce soit — annuler ne creuse pas. La
     * confirmation re-poste le même déplacement avec le drapeau. */
    if($player->emplacements->main1->data->name != 'Pioche' && empty($_POST['digConfirmed'])){

        $digCoords = addslashes($_POST['coords']);

        echo '<script>
        aooConfirm("Vous n\'avez pas de Pioche en main : creuser à mains nues fatigue (malus).\n\nCreuser quand même ?").then(function(ok){
            if(!ok){
                /* view.js a déjà montré l\'engrenage et débranché la
                 * flèche : restaurer l\'état cliquable sans recharger. */
                $("#go-img").attr("href", "img/ui/view/arrow.webp");
                if(typeof window.bindMapView === "function"){ window.bindMapView(); }
                return;
            }
            $.post("go.php", {"coords": "'. $digCoords .'", "digConfirmed": 1}, function(data){
                if($.trim(data) !== ""){ $("#ajax-data").html(data); return; }
                if(typeof window.hudRefreshAfterMove === "function"){ window.hudRefreshAfterMove(); }
                else{ document.location.reload(); }
            });
        });
        </script>';
        exit();
    }


    /* Le creusement est l'ACTION `creuser` du catalogue, démarrée
     * par le déplacement (cadrage 2026-07-19 : le mouvement lance
     * des actions) : coût 1 A, pierre, malus sans Pioche et galerie
     * vivent dans ses conditions/instructions — go.php ne fait que
     * fournir la case visée et raconter le résultat. */
    $digAction = (new \App\Service\ActionService())->getActionByName('creuser');
    if($digAction === null){

        exit('error creuser action missing (run migrations)');
    }

    $digExecutor = new \App\Service\ActionExecutorService($digAction, $player, $player, input: ['digX' => $goCoords->x, 'digY' => $goCoords->y]);
    $digResults = $digExecutor->executeAction();
    // Creuser peut coûter la vie : l'exécuteur tranche, la page affiche.
    echo \App\View\DeathReportView::render($digExecutor->getDeathReports(), $player);

    /* Une action laisse TOUJOURS un événement, d'où qu'elle parte —
     * ici du déplacement (récap détaillé : le même rendu
     * qu'action.php, sans l'écho). */
    \App\Service\Action\ActionEventLogger::write(
        $digAction,
        $digResults,
        $player,
        $player,
        (new \App\View\ActionResultsView($digResults))->getActionResults()
    );

    if($digResults->isBlocked() || !$digResults->isSuccess()){

        $reason = 'Impossible de creuser ici.';
        foreach ($digResults->getConditionsResultsArray() as $conditionResult) {
            foreach (($conditionResult->getConditionFailureMessages() ?? []) as $message) {
                $reason = $message;
                break 2;
            }
        }

        refuseStep($reason, paid: true);
    }

    if($player->emplacements->main1->data->name != 'Pioche'){

        echo '<script>aooAlert("Creuser sans Pioche, qu\'est-ce que ça fatigue !").then(function(){document.location.reload();});</script>';
    }
}

// sky
elseif($goCoords->z > 0){


    if(!Element::hasFloor($db, (int) $coordsId) && !$player->effectService->grantsFlight($player->getEffects())){

        $falls = new \App\Service\Map\FallService();
        if(!$falls->isEmpty($goCoords)){

            refuseStep('Il faut pouvoir voler pour accéder à ce lieu.');
        }

        $landing = $falls->landing($goCoords);
        if($landing === null){

            refuseStep('Il n\'y a rien en dessous pour se poser.');
        }

        /* A jump is chosen: asked before anything is spent, the answer
         * re-posts the same step with the flag (as digging bare-handed). */
        if(empty($_POST['jumpConfirmed'])){

            $levels = (int) $goCoords->z - (int) $landing->z;
            $question = 'Il n\'y a pas de sol ici : vous allez tomber de '. $levels .' niveau'. ($levels > 1 ? 'x' : '') .".\n\nSauter ?";
            echo '<script>
            aooConfirm('. json_encode($question, JSON_UNESCAPED_UNICODE) .').then(function(ok){
                if(!ok){
                    $("#go-img").attr("href", "img/ui/view/arrow.webp");
                    if(typeof window.bindMapView === "function"){ window.bindMapView(); }
                    return;
                }
                $.post("go.php", {"coords": '. json_encode((string) $_POST['coords']) .', "jumpConfirmed": 1}, function(data){
                    if($.trim(data) !== ""){ $("#ajax-data").html(data); return; }
                    if(typeof window.hudRefreshAfterMove === "function"){ window.hudRefreshAfterMove(); }
                    else{ document.location.reload(); }
                });
            });
            </script>';
            exit();
        }
        $jumping = true;
    }
}



/* Marcher sur une case n'en ramasse plus le contenu : c'est le bouton qui
   ramasse, et lui seul (pickup.php). Traverser un butin n'est pas le
   prendre — ce que voulait déjà la case observée, qui montre ce qui traîne
   au sol sans y toucher. */

// Tutorial mode: Check if movements should be consumed for current step
$consumeMovement = false;
// Check if player is on a tutorial plan (either 'tutorial' or plans starting with 'tut_')
$isTutorial = ($player->coords->plan === 'tutorial' || strpos($player->coords->plan, 'tut_') === 0);
if ($isTutorial) {
    // Check tutorial context to see if movements should be limited
    if (!empty($_SESSION['in_tutorial']) && !empty($_SESSION['tutorial_session_id'])) {
        // Tutorial can disable movement consumption for certain steps (unlimited movement)
        // By default, tutorial does NOT consume movements (legacy behavior)
        // Steps can enable consumption via context_changes['consume_movements'] = true
        $consumeMovement = !empty($_SESSION['tutorial_consume_movements']);
        error_log("[go.php] Tutorial mode: player={$player->id}, plan={$player->coords->plan}, consume_movements=" . ($consumeMovement ? 'true' : 'false'));
    }
}

// A step costs a movement on a plan that has a row, unless the biome stepped from, or
// else the plan, says moves are free (tutorial, test and showcase plans); a tutorial step can ask
// for the cost anyway
$freeMoves = (new \App\Service\Map\BiomeRulesService())->freeMoves($player->coords) ?? !empty($planJson->free_moves);
if(($planJson && !$freeMoves) || $consumeMovement){
    // cost (neg bonus)
    $bonus = array('mvt'=>-1);
    $player->putBonus($bonus);

    // Usure : un déplacement ARME les objets équipés à
    // déclencheur « move » (bottes…) — le décrément tombe au tour.
    (new \App\Service\WearService())->arm($player->id, 'move');

    // CRITICAL: Regenerate JSON cache after consuming movement
    // This ensures load_caracs.php shows correct movement count
    $player->get_caracs();

    if ($consumeMovement) {
        error_log("[go.php] Consumed movement for tutorial player {$player->id}, regenerated cache");
    }
}

if(!$player->have_option('incognitoMode') && !$player->have_option('invisibleMode')
    && !$player->effectService->grantsFlight($player->getEffects()))
{
    $footstep='trace_pas_';
    if($originalGooCoords->y>$player->coords->y){
        $footstep.='n';
    }
    elseif($originalGooCoords->y<$player->coords->y){
        $footstep.='s';
    }
    if($originalGooCoords->x>$player->coords->x){
        $footstep.='e';
    }
    elseif($originalGooCoords->x<$player->coords->x){
        $footstep.='o';
    }

    /* A footstep lasts a turn, plus what the effects the walker carries
     * add to it (mud: effects.mark_turns). */
    $footstepDuration = 1 + $player->effectService->markTurns($player->getEffects());
    /* Sans direction, pas de trace : emprunter le passage de SA case
     * (escalier, tp) n'est pas un pas. */
    if($footstep !== 'trace_pas_' && !$player->have_effect("leger")){
        $marks = new \App\Service\MapElementService();
        $marks->putMark($footstep, (int) $player->data->coords_id, $footstepDuration, (int) $player->id);
        // Free moves: no movement count to limit the walk, so the plan limits the trail
        if($freeMoves){
            $marks->keepLastFootsteps((int) $player->id, (string) $player->coords->plan, (int) ($planJson->footsteps_kept ?? 10));
        }
    }
    
}
$db->commit();
$stepNotices = $player->go($goCoords);
if(!empty($jumping)){

    // Off the edge: down to the first ground below; the death is settled just after
    array_push($stepNotices, ...(new \App\Service\Map\FallService())->fall($player, settleDeath: false));
}

/* A successful step that breaks contact cancels character exchanges. */
(new \App\Service\PlayerExchangeService())->cancelOpenExchangesAfterMove($player, $goCoords);

// The cell's element may have taken the last PV (effects.pv_on_apply).
if ($player->getRemaining('pv') < 1) {
    \App\Service\PlayerService::processSelfDeath($player, !empty($jumping) ? \App\Service\Map\FallService::DEATH_CAUSE : 'aux éléments');
    // The death page is armed: a reload shows it, no alert in between.
    echo '<script>document.location.reload();</script>';
    exit();
}

/* Walking a road keeps it: the step pushes its horizon AND mends the wear,
   which is the only upkeep a road has. Silent for anything not enrolled, so
   the map editor's roads are untouched. */
foreach ((new \App\Service\Map\GroundLayerService())->roadsOn((int) View::get_coords_id($goCoords)) as $roadId) {
    (new \App\Service\Decay\StructureDecayService())->touchAndHeal($roadId);
}
/* HUD: the board, the feed and the new cell's observation come back with
 * the step, instead of three more requests (App\View\Hud\MoveResponseView).
 * Only when the step printed nothing: an alert (dig without a pickaxe…)
 * keeps its old path, the page reloads once it is closed. */
$printed = ob_get_level() > 0 ? ob_get_contents() : null;
if (($_POST['hud'] ?? '') === '1' && $printed !== null && trim($printed) === '') {
    ob_clean();
    header('Content-Type: application/json; charset=utf-8');
    // The ground's notice opens a window; what the biomes changed goes in the banner with the biome's name
    $json = (string) json_encode(\App\View\Hud\MoveResponseView::render($player, (int) ($_POST['feedLogId'] ?? 0))
        + ['notice' => implode("\n", $stepNotices), 'biome' => $player->biomeNotices]);
    /* The host's proxy compresses HTML but not JSON, and strips
     * Accept-Encoding before PHP sees it: a missing header means "hidden",
     * so only a client that lists encodings without gzip gets it raw.
     * ~500 KB raw, ~35 KB gzipped. */
    if (str_contains($_SERVER['HTTP_ACCEPT_ENCODING'] ?? 'gzip', 'gzip')) {
        header('Content-Encoding: gzip');
        header('Vary: Accept-Encoding');
        $json = (string) gzencode($json);
    }
    echo $json;
}
elseif ([...$player->biomeNotices, ...$stepNotices] !== []) {
    // The step printed something (an alert): view.js then skips its refresh, so reload here.
    echo '<script>aooAlert(' . json_encode(implode("\n", [...$player->biomeNotices, ...$stepNotices])) . ', {html: true}).then(function(){document.location.reload();});</script>';
}
