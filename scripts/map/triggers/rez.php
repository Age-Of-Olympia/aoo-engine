<?php
use App\Service\FactionService;
use Classes\Log;
use Classes\View;

// The old gaia2 first-spawn branch (starter gold/stick/avatar + effect
// reset) was retired with the legacy tutorial. The new tutorial grants the
// starter pack via TutorialHelper::grantStarterPack() in the
// complete/skip/cancel endpoints. This trigger now only handles the
// faction-respawn teleport (underworld exit).

if (!isset($player->caracs)) {

    $player->get_caracs();
}
$up = (new \App\Service\UnderworldService())->gateLeadsUp($goCoords, (int) $player->data->rank, (int) $player->caracs->mvt);
if ($up !== null) {

    $goCoords = $up;
    $coordsId = View::get_free_coords_id_arround($goCoords, 1, avoidElements: true);
    \App\Service\Map\BoardChanges::cell($player->coords);

    return;
}

$factionJson = (new FactionService())->getFactionData($player->data->faction);


$spawnPlan = $factionJson->respawnPlan ?? plans()->worldPlan();


$spawnCoords = $factionJson->respawnCoords ?? (object) ['x' => 0, 'y' => 0, 'z' => 0];

$goCoords = (object) array(
    'x'=>$spawnCoords->x,
    'y'=>$spawnCoords->y,
    'z'=>$spawnCoords->z,
    'plan'=>$spawnPlan
);


$coordsId = View::get_free_coords_id_arround($goCoords);

// The event is logged on the arrival plan; go() still needs the cell left.
$leftPlan = $player->coords->plan;
$player->coords->plan = $spawnPlan;

$text = $player->data->name .' est arrivé sur Olympia.';

Log::put($player, $player, $text, type:"rez");

$player->coords->plan = $leftPlan;
