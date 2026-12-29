<?php

require_once('config.php');

use App\Factory\PlayerFactory;
use App\Service\Action\ActionRunResult;
use App\Service\Action\ActionRunService;
use App\View\ActionResultsView;
use App\View\DeathReportView;
use App\View\OnHideReloadView;

ob_start();

/*
 * ACTION CHECK
 */

// action
if(!isset($_POST['action'])){
    exit('error action');
}

// player
$player = PlayerFactory::active();

/* The checks and the run live in ActionRunService; this page shows the
 * result to the current board. A target left out is oneself (a build from
 * the inventory, any self action started outside the cell panel). */
$selfDefaulted = !isset($_POST['targetId']);
$run = (new ActionRunService())->run(
    $player,
    (string) $_POST['action'],
    $selfDefaulted ? null : (int) $_POST['targetId'],
    isset($_POST['coordsX'])
        ? (object) ['x' => $_POST['coordsX'], 'y' => $_POST['coordsY'] ?? null, 'z' => $_POST['coordsZ'] ?? null, 'plan' => $_POST['coordsPlan'] ?? null]
        : null,
    $_POST
);
if (in_array($run->status, [ActionRunResult::INVALID, ActionRunResult::REFUSED], true)) {
    exit($run->message);
}
$target = $run->target;
$targetPvBefore = $run->targetPvBefore;
$targetPvAfter = $run->targetPvAfter;

/*
 * action details
 */
echo '<style>.action-details{display: none;}</style>';
if($player->have_option('showActionDetails')){
    echo '<style>.action-details{display: block;}</style>';
}

if ($run->status === ActionRunResult::FAILED) {
    echo $run->message;
} else {
    // Rendered now, placed below: the reload reads the board as the deaths left it.
    $deathHtml = DeathReportView::render($run->deathReports, $player);
    (new ActionResultsView($run->results))->displayActionResults();
    if ($run->monsterPaths !== []) {
        // The board draws them cell by cell when it refreshes
        $deathHtml .= '<script>window.hudMonsterPaths = ' . json_encode((object) $run->monsterPaths) . ';</script>';
    }
    if (!$run->results->isBlocked() && $player->have_option('deathScreenPending')) {
        // Closing the result opens the death screen
        $deathHtml .= '<p class="hud-reload-on-close"><b>Vous êtes mort.</b></p>';
    }
    if ($run->redraw) {
        OnHideReloadView::render($player);
    }
    if (!$run->repeatable) {
        // Read by js/hud.js: no « Refaire »
        echo '<span class="hud-no-repeat"></span>';
    }
}

/* La mort appartient à l'exécuteur (ActionExecutorService::resolveDeaths) :
 * la page ne fait que placer le compte rendu. */
echo $deathHtml ?? '';

if($targetPvBefore != $targetPvAfter){

    // update pv red filter
    $maxPv = $target->caracs->pv ?? 0;
    if ($maxPv > 0) {
        $pvPct = floor($targetPvAfter / $maxPv * 100);
    } else {
        // If max PV is 0, target is dead or invalid
        $pvPct = 0;
    }
    $height = floor((100 - $pvPct) * 225 / 100);
    $height = min($height, 225);

    /* Structure encore debout : son sprite a pu basculer (blessé/réparé,
     * refreshWoundSprite) — patcher son <image> du damier en place, relu
     * en base car le memo $target->data date d'avant le coup. À la mort,
     * OnHideReloadView redessine déjà tout le plateau. */
    $boardSpritePatch = '';
    if ($targetPvAfter >= 1
        && \App\Enum\EntityCategory::fromPlayerType($target->data->player_type ?? 'real') === \App\Enum\EntityCategory::Structure) {

        $freshAvatar = (string) ((new Classes\Db())->exe(
            'SELECT avatar FROM players WHERE id = ?', $target->id
        )->fetch_object()->avatar ?? '');

        if ($freshAvatar !== '') {
            $boardSpritePatch = 'window.aooUpdateBoardSprite && aooUpdateBoardSprite('
                . (int) $target->id . ', ' . json_encode($freshAvatar) . ');';
        }
    }

    ?>
    <script>
    $(document).ready(function(){
        <?php echo $boardSpritePatch ?>

        var height = <?php echo $height ?>;
        if(height >= 225){
            $('.card-portrait').addClass('dead');
            $('#red-filter').hide();
        } else {
            $('#red-filter').css({'height':height +'px'});
        }
        $('body').append('<div class="clicked-cases-reseter" data-coords="<?php echo $target->coords->x .','. $target->coords->y ?>"></div>');
    });
    </script>
    <?php
}

