<?php
/**
 * The characteristics for the new board (module BoardV2), as the game's
 * panel shows them (load_upgrades.php): the XP progress, the Pi, and one
 * row per carac (UpgradesView::rows). A POST {carac} buys its next rank
 * (PlayerCaracsService::buyRank) and answers {message} or {refusal}.
 */

use App\Board\BoardRequest;
use App\Factory\PlayerFactory;
use App\Service\PlayerCaracsService;
use App\View\UpgradesView;
use Classes\Str;

// Reading writes nothing in the session
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    define('SESSION_READ_ONLY', true);
}
require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');

BoardRequest::answer(static function (BoardRequest $request): array {
    $player = $request->player;
    $player->get_data();
    $player->get_row();
    $player->get_caracs();
    if ($request->posted) {
        return ['message' => (new PlayerCaracsService())->buyRank($player, $request->text('carac'))];
    }

    return [
        'xp' => (int) $player->data->xp,
        'nextXp' => (int) Str::get_next_xp($player->data->rank),
        // Null for a rank out of the grid: the bar then has no width, as on the game's page
        'progress' => Str::calculate_xp_percentage($player->data->xp, $player->data->rank),
        'rank' => (int) $player->data->rank,
        'pi' => (int) $player->row->pi,
        'rows' => UpgradesView::rows($player),
    ];
}, PlayerFactory::legacy($_SESSION['playerId']));
