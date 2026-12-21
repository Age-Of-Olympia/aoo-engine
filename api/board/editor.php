<?php
/**
 * The map editor's board, as data: the new board's view (api/board/view.php)
 * centred on the editor's camera, with what only the editor shows (painted
 * materials, triggers, dialogs, weather marks) and what it draws over it.
 */

use App\Board\BoardReader;
use App\Board\EditorView;
use App\Board\Sight;
use App\Factory\EntityManagerFactory;
use App\Service\AdminAuthorizationService;
use App\Service\Map\TiledUndoService;
use Classes\Player;

require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');

// The game's paths are relative to the site root (img/…), and PHP runs a script from its own folder
chdir($_SERVER['DOCUMENT_ROOT']);
header('Content-Type: application/json; charset=utf-8');

if (!AdminAuthorizationService::isAdmin()) {
    http_response_code(403);
    ExitError('Action réservée aux admin');
}

$player = new Player((int) $_SESSION['playerId']);
$here = EditorView::camera($player->getCoords());
$range = EditorView::range((int) ($player->get_caracsJson()->p ?? 0));
$sight = Sight::around((string) $here->plan, (int) $here->x, (int) $here->y, (int) $here->z, $range);

// As the editor's page: no viewer, so every character shows, and no level below
$board = (new BoardReader(EntityManagerFactory::getEntityManager()->getConnection()))->read($sight, null, editor: true);

$_SESSION['tiled_undo'] ??= [];
$overlays = EditorView::overlays($here, $range, new TiledUndoService($_SESSION['tiled_undo']));

EchoCompressedJson((string) json_encode($board->jsonSerialize() + ['editor' => $overlays]));
