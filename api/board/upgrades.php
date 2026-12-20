<?php
/**
 * The characteristics for the new board (module BoardV2), as the game's
 * panel shows them (load_upgrades.php): the XP progress, the Pi, and one
 * row per carac (UpgradesView::rows). A POST {carac} buys its next rank
 * (PlayerCaracsService::buyRank) and answers {message} or {refusal}.
 */

use App\Exception\RefusalException;
use App\Factory\PlayerFactory;
use App\Module\Module;
use App\Module\Modules;
use App\Service\PlayerCaracsService;
use App\View\UpgradesView;
use Classes\Str;

require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');
chdir($_SERVER['DOCUMENT_ROOT']);

header('Content-Type: application/json; charset=utf-8');

$player = PlayerFactory::legacy($_SESSION['playerId']);
$player->get_data();
$player->get_row();
$player->get_caracs();
if (!Modules::on(Module::BoardV2, (int) $player->id, (string) $player->getCoords()->plan)) {
    http_response_code(404);
    ExitError('Module désactivé');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // JSON only: a cross-site form cannot post it without a preflight
    $body = str_starts_with((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')
        ? json_decode((string) file_get_contents('php://input'), true) : null;
    if (!is_string($body['carac'] ?? null)) {
        http_response_code(400);
        ExitError('Invalid request');
    }
    try {
        echo json_encode(['message' => (new PlayerCaracsService())->buyRank($player, $body['carac'])], JSON_UNESCAPED_UNICODE);
    } catch (RefusalException $e) {
        echo json_encode(['refusal' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit();
}

echo json_encode([
    'xp' => (int) $player->data->xp,
    'nextXp' => (int) Str::get_next_xp($player->data->rank),
    // Null for a rank out of the grid: the bar then has no width, as on the game's page
    'progress' => Str::calculate_xp_percentage($player->data->xp, $player->data->rank),
    'rank' => (int) $player->data->rank,
    'pi' => (int) $player->row->pi,
    'rows' => UpgradesView::rows($player),
], JSON_UNESCAPED_UNICODE);
