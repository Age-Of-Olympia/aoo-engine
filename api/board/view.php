<?php
/**
 * What the character sees, as data, for the new board (module BoardV2):
 * cells, tiles, materials, elements and entities in world coordinates.
 */

use App\Board\BoardReader;
use App\Service\Map\BoardChanges;
use App\Board\Sight;
use App\Factory\EntityManagerFactory;
use App\Module\Module;
use App\Module\Modules;
use App\Service\Map\EntityTypeFootprintService;
use App\Tutorial\TutorialHelper;
use App\View\Hud\HudLayoutView;
use Classes\Player;

require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');
// The game's paths are relative to the site root (img/…), and PHP runs a script from its own folder
chdir($_SERVER['DOCUMENT_ROOT']);

header('Content-Type: application/json; charset=utf-8');

$player = new Player(TutorialHelper::getActivePlayerId());
$coords = $player->getCoords();
if (!Modules::on(Module::BoardV2, (int) $player->id, (string) $coords->plan)) {
    http_response_code(404);
    ExitError('Module désactivé');
}

$footprint = (new EntityTypeFootprintService())->catalogue()[(string) $player->data->race] ?? null;
$sight = Sight::around(
    (string) $coords->plan,
    (int) $coords->x,
    (int) $coords->y,
    (int) $coords->z,
    (int) $player->get_caracsJson()->p,
    $footprint?->width() ?? 1,
    $footprint?->height() ?? 1,
);

// The levels below show on the board (« vue des niveaux inférieurs ») and in the projection view, each by its module
$lowerView = Modules::on(Module::LevelLowerView, (int) $player->id, (string) $coords->plan);
$projection = Modules::on(Module::LevelProjection, (int) $player->id, (string) $coords->plan);
$board = (new BoardReader(EntityManagerFactory::getEntityManager()->getConnection()))->read($sight, (int) $player->id, $lowerView || $projection, $projection);
// The board polls whether something changed in what it shows since (js/board/live.js)
BoardChanges::drawn((int) $player->id, $sight->area());

// The display options the player switched on, as the layers popover shows them
$options = array_values(array_filter(array_keys(HudLayoutView::BOARD_OPTIONS), static fn (string $option): bool => $player->have_option($option)));

// During a tutorial the board marks its enemies, the step's highlights hang on them (js/board/tutorial-hooks.js)
$tutorial = empty($_SESSION['in_tutorial']) ? null : ['enemies' => array_keys(TutorialHelper::getSessionEnemyIds())];

// An admin gets the coordinate tool on a right click (js/board/admin-coords.js)
$admin = \App\Service\AdminAuthorizationService::isAdmin();

EchoCompressedJson((string) json_encode($board->jsonSerialize() + ['options' => $options, 'lowerView' => $lowerView, 'projection' => $projection, 'tutorial' => $tutorial, 'admin' => $admin]));
