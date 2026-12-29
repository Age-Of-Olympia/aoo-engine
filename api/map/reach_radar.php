<?php
/**
 * The colours of the reach radar (js/reach-radar.js) on the line to the
 * target: how far the active player's dice carry the action they are about
 * to confirm. Answers null when there is nothing to draw.
 */

use App\Factory\PlayerFactory;
use App\Service\Action\ReachRadarService;
use App\Service\ActionService;
use App\Service\EntityVisibility;
use App\Tutorial\TutorialHelper;
use Classes\Player;

require_once($_SERVER['DOCUMENT_ROOT'] . '/config.php');

header('Content-Type: application/json; charset=utf-8');

$player = new Player(TutorialHelper::getActivePlayerId());
$player->get_data();
$player->get_caracs();

$action = (new ActionService())->getActionByName((string) ($_GET['action'] ?? ''));
$targetId = (int) ($_GET['targetId'] ?? 0);
if ($action === null || $targetId === 0 || $targetId === (int) $player->id) {
    exit('null');
}

// A target the player does not see is not told about.
$visibility = new EntityVisibility($player);
$target = PlayerFactory::legacy($targetId);
$at = $target->getCoords();
if ($at === null || !$visibility->seesEntity($targetId)
    || !$visibility->seesCell((int) $at->x, (int) $at->y, (int) $at->z, (string) $at->plan)) {
    exit('null');
}

echo json_encode((new ReachRadarService())->scan($player, $action, $target));
