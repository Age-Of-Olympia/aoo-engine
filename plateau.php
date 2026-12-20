<?php
/**
 * The new board on its own (module BoardV2): drawn by js/board/ from
 * api/board/view.php. The game's page keeps the current board.
 */

use App\Module\Module;
use App\Module\Modules;
use App\Tutorial\TutorialHelper;
use Classes\Player;

require_once('config.php');

$player = new Player(TutorialHelper::getActivePlayerId());
if (!Modules::on(Module::BoardV2, (int) $player->id, (string) $player->getCoords()->plan)) {
    header('Location: index.php');
    exit();
}

$script = 'js/board/board.js?v=' . filemtime('js/board/board.js');
?><!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Age of Olympia - Nouveau plateau</title>
    <style>
        html, body { margin: 0; height: 100%; background: #b5b5b5; }
        #board { display: block; width: 100%; height: 100%; }
        #board-status { position: fixed; left: 50%; bottom: 1em; transform: translateX(-50%); margin: 0;
            padding: .4em .8em; background: rgba(0, 0, 0, .7); color: #fff; font: 15px sans-serif; border-radius: 4px; }
        #board-status:empty { display: none; }
        .board-dialog { max-width: 28em; border: 0; border-radius: 6px; font: 15px sans-serif; white-space: pre-line; }
        .board-dialog::backdrop { background: rgba(0, 0, 0, .4); }
        .board-dialog form { display: flex; gap: .5em; justify-content: flex-end; }
        .board-dialog button { padding: .4em 1em; font: inherit; cursor: pointer; }
    </style>
</head>
<body>
    <svg id="board" xmlns="http://www.w3.org/2000/svg"></svg>
    <p id="board-status" role="status"></p>
    <script type="module">
        import { loadBoard } from './<?= $script ?>';
        loadBoard(document.getElementById('board'), document.getElementById('board-status'));
    </script>
</body>
</html>
