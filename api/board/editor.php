<?php
/**
 * The map editor's board, as data: the new board's view (api/board/view.php)
 * centred on the editor's camera, with what only the editor shows (painted
 * materials, triggers, dialogs, weather marks) and what it draws over it.
 */

use App\Board\EditorView;
use App\Service\AdminAuthorizationService;
use Classes\Player;

require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');

// The game's paths are relative to the site root (img/…), and PHP runs a script from its own folder
chdir($_SERVER['DOCUMENT_ROOT']);
header('Content-Type: application/json; charset=utf-8');

if (!AdminAuthorizationService::isAdmin()) {
    http_response_code(403);
    ExitError('Action réservée aux admin');
}

EchoCompressedJson((string) json_encode(EditorView::board(new Player((int) $_SESSION['playerId']))));
