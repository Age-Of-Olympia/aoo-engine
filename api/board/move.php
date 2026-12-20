<?php
/**
 * A step for the new board (module BoardV2): the same rules as go.php
 * (StepService), the result as JSON. The body is JSON: {x, y} and, once a
 * question was answered, its field (digConfirmed, jumpConfirmed,
 * elevateChoice).
 */

use App\Module\Module;
use App\Module\Modules;
use App\Service\Map\Step\StepRequest;
use App\Service\Map\Step\StepService;
use App\Tutorial\TutorialHelper;
use Classes\Player;

require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');
// The game's paths are relative to the site root (img/…), and PHP runs a script from its own folder
chdir($_SERVER['DOCUMENT_ROOT']);

header('Content-Type: application/json; charset=utf-8');

// JSON only: a cross-site form cannot post it without a preflight
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !str_starts_with((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) {
    http_response_code(400);
    ExitError('Invalid request');
}

$player = new Player(TutorialHelper::getActivePlayerId());
if (!Modules::on(Module::BoardV2, (int) $player->id, (string) $player->getCoords()->plan)) {
    http_response_code(404);
    ExitError('Module désactivé');
}

$body = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($body) || !is_int($body['x'] ?? null) || !is_int($body['y'] ?? null)) {
    http_response_code(400);
    ExitError('Invalid request');
}

echo json_encode((new StepService())->step($player, new StepRequest(
    $body['x'],
    $body['y'],
    digConfirmed: !empty($body['digConfirmed']),
    jumpConfirmed: !empty($body['jumpConfirmed']),
    elevateChoice: isset($body['elevateChoice']) ? (int) $body['elevateChoice'] : null,
    tutorialCostsMoves: TutorialHelper::movesCost((string) $player->getCoords()->plan),
)), JSON_UNESCAPED_UNICODE);
