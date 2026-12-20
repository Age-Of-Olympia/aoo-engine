<?php
/**
 * What the character sees, as data, for the new board (module BoardV2):
 * cells, tiles, materials, elements and entities in world coordinates.
 */

use App\Board\BoardReader;
use App\Board\Sight;
use App\Factory\EntityManagerFactory;
use App\Module\Module;
use App\Module\Modules;
use App\Service\Map\EntityTypeFootprintService;
use App\Tutorial\TutorialHelper;
use App\View\Hud\HudLayoutView;
use App\View\LowerLevelView;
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

$board = (new BoardReader(EntityManagerFactory::getEntityManager()->getConnection()))->read(
    $sight,
    (int) $player->id,
    Modules::on(Module::LevelLowerView, (int) $player->id, (string) $coords->plan),
);

/* The projection view's planes (module « Niveaux : vue en projection »), as
 * the current board's server draws them: one SVG per level in sight, cut to
 * the sight; '' with the module off */
$planes = (new LowerLevelView())->planes(
    (object) ['x' => $sight->x, 'y' => $sight->y, 'z' => $sight->z, 'plan' => $sight->plan],
    $sight->x - $sight->minX,
    $sight->maxX - $sight->minX + 1,
    $sight->maxY - $sight->minY + 1,
    (int) $player->id,
);

// The display options the player switched on, as the layers popover shows them
$options = array_values(array_filter(array_keys(HudLayoutView::BOARD_OPTIONS), static fn (string $option): bool => $player->have_option($option)));

EchoCompressedJson((string) json_encode(get_object_vars($board) + ['planes' => $planes, 'options' => $options]));
