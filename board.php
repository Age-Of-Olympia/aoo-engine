<?php
/**
 * The game's page with the new board (module BoardV2): the same HUD, its
 * board drawn by js/board/ from api/board/view.php, without the current
 * board's scripts. The game's page keeps the current board.
 */

use App\Board\BoardChoice;
use App\Board\Sight;
use App\Tutorial\TutorialGate;
use App\Tutorial\TutorialHelper;
use App\View\DeathView;
use App\View\ExchangePromptView;
use App\View\Hud\BoardSkeletonView;
use App\View\Hud\HudLayoutView;
use App\View\NewTurnView;
use Classes\Player;
use Classes\Ui;

require_once('config.php');

// Chosen with the top bar's toggle (?board=new): kept, then the plain page
if (BoardChoice::keepAsked()) {
    header('Location: board.php');
    exit();
}

$player = new Player(TutorialHelper::getActivePlayerId());
$player->get_data(false);
if (!BoardChoice::allows($player)) {
    header('Location: index.php');
    exit();
}
$tutorial = TutorialGate::of($player);

$imports = \App\Board\BoardModules::imports('board');
// Death screen dismissal: POST + redirect, before any output (as index.php)
DeathView::handleDismissRequest('board.php');

// In the page's <head>: in its body, Firefox would show the page before its stylesheets
ob_start();
?>
<?php /* Before the modules: one asked for first would keep its address without version, and be fetched twice */ ?>
<script type="importmap"><?= json_encode(['imports' => $imports], JSON_UNESCAPED_SLASHES) ?></script>
<?php /* Fetched at once, not one import at a time: the modules, the board's data they will ask for, the icons' font */ ?>
<?php foreach ($imports as $url) : ?>
<link rel="modulepreload" href="<?= $url ?>">
<?php endforeach ?>
<script>
    /* The board, asked for as js/board/api.js fetchBoard() will: with the levels around when the projection is on (js/board/projection.js) */
    (() => {
        let projection = false;
        try {
            projection = JSON.parse(localStorage.getItem('aooLevelProjection') || '{}').on === true;
        } catch { /* no saved state */ }
        document.head.append(Object.assign(document.createElement('link'), { rel: 'preload', as: 'fetch', crossOrigin: 'anonymous', href: 'api/board/view.php' + (projection ? '?projection=1' : '') }));
    })();
</script>
<link rel="preload" href="css/fonts/rpgawesome-webfont.woff?v=0.1.0" as="font" type="font/woff" crossorigin>
<?= HudLayoutView::stylesheet() ?>
<link rel="stylesheet" href="css/inventory.css?v=20261230b">
<link rel="stylesheet" href="css/board-dialog.css?v=20261224">
<link rel="stylesheet" href="css/board-skeleton.css?v=20261229">
<style>
    /* Over the panel and the result's sheet: what failed there is said here */
    #board-status { position: fixed; z-index: 90; pointer-events: none; left: 50%; bottom: 1em; transform: translateX(-50%); margin: 0;
        padding: .4em .8em; background: rgba(0, 0, 0, .7); color: #fff; font: 15px sans-serif; border-radius: 4px; }
    #board-status:empty { display: none; }
</style>
<?php
$ui = new Ui('Nouveau plateau', head: (string) ob_get_clean(), newBoard: true, tutorial: $tutorial->concerns());
if ($tutorial->concerns()) {
    echo $tutorial->values();
}

// As on the game's page: the death screen, then the turn the player's coming starts
DeathView::renderDeathScreen($player, 'board.php');
echo '<div id="new-turn">';
NewTurnView::renderNewTurn($player, 'board.php');
echo '</div>';

HudLayoutView::render($player, static function () use ($player): void {
    // The current board's frame and ids, for hud.css
    echo '<div id="game-map"><div id="view"><div id="svg-container" style="display:block;">'
        . BoardSkeletonView::board(Sight::of($player), !$player->have_option('hideBoardCoords'))
        . '</div></div></div>';
}, newBoard: true);
if (!TutorialHelper::isInTutorial() && (int) $player->id === TutorialHelper::getMainPlayerId()) {
    ExchangePromptView::render($player);
}
?>
<p id="board-status" role="status"></p>
<script>
    /* The parchment shows once it is there whole */
    (() => {
        const url = getComputedStyle(document.body).getPropertyValue('--paper-tex').match(/url\(["']?([^"')]+)/)?.[1];
        if (url) {
            document.documentElement.classList.add('paper-loading');
            const paper = Object.assign(new Image(), { src: url });
            paper.decode().catch(() => {}).finally(() => document.documentElement.classList.remove('paper-loading'));
        }
    })();
</script>
<script src="js/zoom-gestures.js?v=<?= HudLayoutView::VERSION ?>"></script>
<script src="js/action-frames.js?v=<?= HudLayoutView::VERSION ?>"></script>
<script type="module">
    import { mountPage } from './js/board/page.js';
    mountPage();
</script>
