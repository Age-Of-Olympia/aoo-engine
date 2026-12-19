<?php
use Classes\View;

/* params: "z,rank,days". A player of at least that rank goes up to level z
 * of this plan, as far from this cell as `days` days of their walk reach,
 * on a floor (ElevationService); the cell's other triggers then stop. A
 * lower rank passes: the cell's next trigger (a `rez`) acts. */
[$elevateZ, $elevateRank, $elevateDays] = array_map('intval', explode(',', (string) $params) + ['0', '0', '0']);

if ((int) $player->data->rank < $elevateRank) {
    return;
}

if (!isset($player->caracs)) {

    $player->get_caracs();
}
// One cell short: the player lands on a free cell next to the target, never on it
$elevation = (new \App\Service\Map\ElevationService())->landing(
    $goCoords,
    $elevateZ,
    max(1, $elevateDays * (int) $player->caracs->mvt - 1)
);
if ($elevation === null) {
    return;
}

$goCoords = $elevation;
$coordsId = View::get_free_coords_id_arround($goCoords, 1, avoidElements: true);
\App\Service\Map\BoardChanges::cell($player->coords);
$stopTriggers = true;
