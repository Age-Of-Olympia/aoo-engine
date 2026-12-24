<?php
/**
 * The profile for the new board (module BoardV2), as the game's panel
 * shows it (load_account.php): the theme, then one row per option
 * (AccountOptions::rows), its label as HtmlTree, and the board's animation
 * rates. Switching an option, the theme or the name still posts to
 * account.php; moving the next turn to api/player/set_next_turn.php.
 */

use App\ReadModel\AccountOptions;
use App\Board\BoardRequest;
use App\Factory\PlayerFactory;
use App\Service\AdminAuthorizationService;
use App\View\AnimatedLayersView;
use App\ReadModel\HtmlTree;
use App\View\Hud\AnimationQualityView;
use Classes\Ui;

define('SESSION_READ_ONLY', true);
require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');

BoardRequest::answer(static function (BoardRequest $request): array {
    $player = $request->player;
    $player->get_data();

    return [
        'name' => (string) $player->data->name,
        // The name changes once; an admin allows another
        'renamed' => (bool) $player->have_option('alreadyChanged'),
        'theme' => Ui::theme(),
        'rows' => array_map(
            static fn (array $row): array => ['label' => HtmlTree::ofPost($row['label'])] + $row,
            AccountOptions::rows($player, AccountOptions::buildOptions($player), hudPanel: true)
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
    ];
}, PlayerFactory::legacy($_SESSION['playerId']));
