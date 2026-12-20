<?php
/**
 * What the character sees on a cell in sight, for the new board (module
 * BoardV2): ?x=&y= on the character's level, &entity= to look at one of
 * several entities there. The same rules as observe.php.
 */

use App\Board\CellObserver;
use App\Factory\EntityManagerFactory;
use App\Module\Module;
use App\Module\Modules;
use App\Tutorial\TutorialHelper;
use Classes\Player;

// Reads the session only: its lock is released at once (config.php)
define('SESSION_READ_ONLY', true);
require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');
// The game's paths are relative to the site root (img/…), and PHP runs a script from its own folder
chdir($_SERVER['DOCUMENT_ROOT']);

header('Content-Type: application/json; charset=utf-8');

$player = new Player(TutorialHelper::getActivePlayerId());
$player->get_data();
if (!Modules::on(Module::BoardV2, (int) $player->id, (string) $player->getCoords()->plan)) {
    http_response_code(404);
    ExitError('Module désactivé');
}
if (filter_var($_GET['x'] ?? null, FILTER_VALIDATE_INT) === false || filter_var($_GET['y'] ?? null, FILTER_VALIDATE_INT) === false) {
    http_response_code(400);
    ExitError('Invalid request');
}

$observation = (new CellObserver(EntityManagerFactory::getEntityManager()->getConnection()))
    ->observe($player, (int) $_GET['x'], (int) $_GET['y'], (int) ($_GET['entity'] ?? 0));
if ($observation === null) {
    http_response_code(403);
    ExitError('Cette case est hors de votre vue.');
}

echo json_encode($observation, JSON_UNESCAPED_UNICODE);
