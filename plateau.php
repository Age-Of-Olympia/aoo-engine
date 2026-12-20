<?php
/**
 * The game's page with the new board (module BoardV2): the same HUD, its
 * board drawn by js/board/ from api/board/view.php, without the current
 * board's scripts. The game's page keeps the current board.
 */

use App\Module\Module;
use App\Module\Modules;
use App\Tutorial\TutorialHelper;
use App\View\Hud\HudLayoutView;
use Classes\Player;
use Classes\Ui;

require_once('config.php');

$player = new Player(TutorialHelper::getActivePlayerId());
$player->get_data(false);
if (!Modules::on(Module::BoardV2, (int) $player->id, (string) $player->getCoords()->plan)) {
    header('Location: index.php');
    exit();
}

$script = 'js/board/board.js?v=' . filemtime('js/board/board.js');
$ui = new Ui('Nouveau plateau');
?>
<style>
    /* Until the HUD's cell card comes as data: the new board's own panel, in the selection strip */
    #ajax-data { overflow-y: auto; padding: .8em; font: 14px sans-serif; box-sizing: border-box; }
    .board-dialog { max-width: 28em; border: 0; border-radius: 6px; font: 15px sans-serif; white-space: pre-line; }
    .board-dialog::backdrop { background: rgba(0, 0, 0, .4); }
    .board-dialog button { padding: .4em 1em; font: inherit; cursor: pointer; }
    .board-dialog input { width: 100%; margin-bottom: .6em; box-sizing: border-box; }
    .board-dialog-buttons { display: flex; gap: .5em; justify-content: flex-end; }
        .board-card { display: flex; align-items: center; gap: .6em; margin-bottom: .6em; }
        .board-card img { width: 48px; height: 48px; object-fit: contain; }
        .board-other { width: 100%; border: 0; background: none; font: inherit; text-align: left; cursor: pointer; }
        .board-other:hover { background: #e6dcc3; }
        .board-note { margin: .4em 0; }
        .board-entity { margin-bottom: 1em; }
        .board-entity h2 { margin: .3em 0 0; font-size: 1.15em; }
        .board-type { margin: 0 0 .4em; color: #6b5a3e; }
        .board-portrait { width: 100%; max-height: 14em; object-fit: contain; }
        .board-health { height: 6px; background: linear-gradient(to right, #8b1a1a var(--pv), #d8c9a8 var(--pv)); border-radius: 3px; margin-bottom: .6em; }
        .board-actions { display: flex; flex-wrap: wrap; gap: .3em; }
        .board-action { padding: .3em .6em; font: inherit; cursor: pointer; }
        .board-action:disabled { opacity: .45; cursor: not-allowed; }
        .board-block { margin: .8em 0; }
        .board-block h3 { margin: 0 0 .3em; font-size: 1em; }
        .board-line { display: flex; align-items: center; gap: .4em; }
        .board-line img { max-height: 22px; }
        .board-take { margin-left: auto; cursor: pointer; }
                .board-report:not(:empty) { margin-top: .8em; padding-top: .6em; border-top: 1px solid #d8c9a8; }
        .board-dialog input { width: 100%; margin-bottom: .6em; box-sizing: border-box; }
        .board-dialog-buttons { display: flex; gap: .5em; justify-content: flex-end; }
        #board-status { position: fixed; left: 50%; bottom: 1em; transform: translateX(-50%); margin: 0;
            padding: .4em .8em; background: rgba(0, 0, 0, .7); color: #fff; font: 15px sans-serif; border-radius: 4px; }
        #board-status:empty { display: none; }
        .board-dialog { max-width: 28em; border: 0; border-radius: 6px; font: 15px sans-serif; white-space: pre-line; }
        .board-dialog::backdrop { background: rgba(0, 0, 0, .4); }
        .board-dialog button { padding: .4em 1em; font: inherit; cursor: pointer; }
</style>
<?php
HudLayoutView::render($player, static function (): void {
    // The current board's frame and ids, for hud.css
    echo '<div id="game-map"><div id="view"><div id="svg-container" style="display:block;">'
        . '<svg id="svg-view" class="box-shadow" xmlns="http://www.w3.org/2000/svg" width="100%" height="100%" style="overflow: hidden"></svg>'
        . '</div></div></div><div id="ajax-data"></div>';
}, newBoard: true);
?>
<p id="board-status" role="status"></p>
<script type="module">
    import { fitInto, loadBoard } from './<?= $script ?>';
    fitInto(document.getElementById('svg-view'), document.getElementById('game-map'));
    loadBoard(document.getElementById('svg-view'), document.getElementById('board-status'), document.getElementById('ajax-data'));
</script>
