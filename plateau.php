<?php
/**
 * The game's page with the new board (module BoardV2): the same HUD, its
 * board drawn by js/board/ from api/board/view.php, without the current
 * board's scripts. The game's page keeps the current board.
 */

use App\Board\BoardChoice;
use App\Module\Module;
use App\Module\Modules;
use App\Tutorial\TutorialHelper;
use App\View\DeathView;
use App\View\Hud\HudLayoutView;
use App\View\NewTurnView;
use Classes\Player;
use Classes\Ui;

require_once('config.php');

// Chosen with the top bar's toggle (?board=new): kept, then the plain page
if (BoardChoice::keepAsked()) {
    header('Location: plateau.php');
    exit();
}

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
// Death screen dismissal: POST + redirect, before any output (as index.php)
DeathView::handleDismissRequest('plateau.php');

$ui = new Ui('Nouveau plateau');

// As on the game's page: the death screen, then the turn the player's coming starts
DeathView::renderDeathScreen($player, 'plateau.php');
echo '<div id="new-turn">';
NewTurnView::renderNewTurn($player, 'plateau.php');
echo '</div>';
?>
<?php /* Fetched at once, not one import at a time: the modules, and the board's data they will ask for */ ?>
<?php foreach ($imports as $url) : ?>
<link rel="modulepreload" href="<?= $url ?>">
<?php endforeach ?>
<link rel="preload" href="api/board/view.php" as="fetch" crossorigin>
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
    import { mountPage } from './js/board/page.js';
    mountPage();
</script>
