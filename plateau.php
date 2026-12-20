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

// Each module of the new board at its file's date, so a new version is never served from cache
$imports = [];
foreach (glob('js/board/*.js') as $module) {
    $imports['./' . $module] = './' . $module . '?v=' . filemtime($module);
}
$ui = new Ui('Nouveau plateau');
?>
<style>
    .board-dialog { max-width: 28em; border: 0; border-radius: 6px; font: 15px sans-serif; white-space: pre-line; }
    .board-dialog::backdrop { background: rgba(0, 0, 0, .4); }
    .board-dialog button { padding: .4em 1em; font: inherit; cursor: pointer; }
    .board-dialog input { width: 100%; margin-bottom: .6em; box-sizing: border-box; }
    .board-dialog-buttons { display: flex; gap: .5em; justify-content: flex-end; }
    #board-status { position: fixed; left: 50%; bottom: 1em; transform: translateX(-50%); margin: 0;
        padding: .4em .8em; background: rgba(0, 0, 0, .7); color: #fff; font: 15px sans-serif; border-radius: 4px; }
    #board-status:empty { display: none; }
</style>
<?php
HudLayoutView::render($player, static function (): void {
    // The current board's frame and ids, for hud.css
    echo '<div id="game-map"><div id="view"><div id="svg-container" style="display:block;">'
        . '<svg id="svg-view" class="box-shadow" xmlns="http://www.w3.org/2000/svg" width="100%" height="100%"'
        . ' style="overflow: hidden; background: ' . \Classes\View::BOARD_BACKGROUND . '"></svg>'
        . '</div></div></div>';
}, newBoard: true);
?>
<p id="board-status" role="status"></p>
<script src="js/zoom-gestures.js?v=<?= HudLayoutView::VERSION ?>"></script>
<script type="importmap"><?= json_encode(['imports' => $imports], JSON_UNESCAPED_SLASHES) ?></script>
<script type="module">
    import { loadBoard } from './js/board/board.js';
    import { mountMapControls } from './js/board/map-controls.js';
    import { mountSidePanel } from './js/board/side-panel.js';
    import { mountPhone } from './js/board/phone.js';
    import { mountProjection } from './js/board/projection.js';
    const svg = document.getElementById('svg-view');
    const hud = document.getElementById('hud');
    const frame = mountMapControls(svg, document.getElementById('game-map'), hud);
    mountPhone(hud, frame.zoom);
    const projection = mountProjection(svg, document.getElementById('game-map'), frame.zoom.get);
    let board = null;
    const side = mountSidePanel({ onMessage: () => board?.refreshSelection() });
    board = await loadBoard(svg, document.getElementById('board-status'), {
        strip: document.getElementById('ajax-data'),
        actions: document.getElementById('hud-actions'),
    }, { onMoved: frame.recenter, onChanged: side.refresh, projection });
    frame.refit();
</script>
