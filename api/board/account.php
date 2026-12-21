<?php
/**
 * The profile for the new board (module BoardV2), as the game's panel
 * shows it (load_account.php): the theme, then one row per option
 * (AccountView::rows), its label as HtmlTree, and the board's animation
 * rates. Switching an option, the theme or the name still posts to
 * account.php; moving the next turn to api/player/set_next_turn.php.
 */

use App\Factory\PlayerFactory;
use App\Module\Module;
use App\Module\Modules;
use App\Service\AdminAuthorizationService;
use App\View\AccountView;
use App\View\Hud\AnimationQualityView;
use App\View\HtmlTree;
use App\View\AnimatedLayersView;
use Classes\Ui;

// Reads the session only: its lock is released at once (config.php)
define('SESSION_READ_ONLY', true);
require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');
chdir($_SERVER['DOCUMENT_ROOT']);

header('Content-Type: application/json; charset=utf-8');

$player = PlayerFactory::legacy($_SESSION['playerId']);
$player->get_data();
if (!Modules::on(Module::BoardV2, (int) $player->id, (string) $player->getCoords()->plan)) {
    http_response_code(404);
    ExitError('Module désactivé');
}

echo json_encode([
    'name' => (string) $player->data->name,
    // The name changes once; an admin allows another
    'renamed' => (bool) $player->have_option('alreadyChanged'),
    'theme' => Ui::theme(),
    'rows' => array_map(
        static fn (array $row): array => ['label' => HtmlTree::ofPost($row['label'])] + $row,
        AccountView::rows($player, AccountView::buildOptions($player), hudPanel: true)
    ),
    'console' => AdminAuthorizationService::canElevate(),
    'animation' => [
        'default' => (string) AnimatedLayersView::STEPS_PER_SECOND,
        'rates' => array_map(
            static fn ($quality, array $rate): array => ['quality' => (string) $quality, 'label' => $rate[0], 'hint' => $rate[1]],
            array_keys(AnimationQualityView::QUALITIES),
            AnimationQualityView::QUALITIES
        ),
    ],
], JSON_UNESCAPED_UNICODE);
