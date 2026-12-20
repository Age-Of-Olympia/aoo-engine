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
    <link rel="stylesheet" href="css/rpg-awesome.min.css">
    <style>
        html, body { margin: 0; height: 100%; background: #b5b5b5; }
        body { display: grid; grid-template: auto 1fr / 1fr auto; }
        #board-bar { grid-column: 1 / -1; display: flex; flex-wrap: wrap; align-items: center; gap: .4em; padding: .4em .8em; background: #3b2f22; color: #f3ecdc; font: 14px sans-serif; }
        .board-pill { padding: .15em .5em; border-radius: 1em; color: #3b2f22; background: linear-gradient(to left, #c9b89a var(--missing, 0%), #f3ecdc var(--missing, 0%)); }
        .board-pill--warn { background: #e9a8a0; }
        .board-pill--bonus { background: #b7d7a8; }
        .board-pill-label { font-weight: bold; margin-right: .3em; }
        #board { display: block; min-width: 0; width: 100%; height: 100%; min-height: 0; overflow: hidden; }
        #board-panel { width: 18em; overflow-y: auto; padding: .8em; background: #f3ecdc; font: 14px sans-serif; box-sizing: border-box; }
        #board-panel[hidden] { display: none; }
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
        @media (max-width: 700px) {
            body { grid-template: auto 1fr auto / 1fr; }
            #board-panel { width: 100%; max-height: 40vh; }
        }
        #board-status { position: fixed; left: 50%; bottom: 1em; transform: translateX(-50%); margin: 0;
            padding: .4em .8em; background: rgba(0, 0, 0, .7); color: #fff; font: 15px sans-serif; border-radius: 4px; }
        #board-status:empty { display: none; }
        .board-dialog { max-width: 28em; border: 0; border-radius: 6px; font: 15px sans-serif; white-space: pre-line; }
        .board-dialog::backdrop { background: rgba(0, 0, 0, .4); }
        .board-dialog button { padding: .4em 1em; font: inherit; cursor: pointer; }
    </style>
</head>
<body>
    <header id="board-bar"></header>
    <svg id="board" xmlns="http://www.w3.org/2000/svg"></svg>
    <aside id="board-panel" hidden></aside>
    <p id="board-status" role="status"></p>
    <script type="module">
        import { loadBoard } from './<?= $script ?>';
        loadBoard(
            document.getElementById('board'),
            document.getElementById('board-status'),
            document.getElementById('board-panel'),
            document.getElementById('board-bar'),
        );
    </script>
</body>
</html>
