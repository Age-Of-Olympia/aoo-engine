<?php
use Classes\View;

/* params: "z,rank,days[,question]". A player of at least that rank goes up
 * to level z of this plan, as far from this cell as `days` days of their
 * walk reach, on a floor (ElevationService); the cell's other triggers then
 * stop. A lower rank passes: the cell's next trigger (a `rez`) acts. With a
 * question, the player chooses first: yes goes up, no passes too. The
 * question may hold commas: it is everything after the third one. */
$elevateParams = explode(',', (string) $params, 4);
[$elevateZ, $elevateRank, $elevateDays] = array_map('intval', array_slice($elevateParams, 0, 3) + ['0', '0', '0']);
$elevateQuestion = trim((string) ($elevateParams[3] ?? ''));

if ((int) $player->data->rank < $elevateRank) {
    return;
}

if ($elevateQuestion !== '') {

    // Asked before anything happens; the answer re-posts the same step
    if (!isset($_POST['elevateChoice'])) {

        echo '<script>
        aooConfirm('. json_encode($elevateQuestion, JSON_UNESCAPED_UNICODE) .').then(function(ok){
            $.post("go.php", {"coords": '. json_encode((string) $_POST['coords']) .', "elevateChoice": ok ? 1 : 0}, function(data){
                if($.trim(data) !== ""){ $("#ajax-data").html(data); return; }
                if(typeof window.hudRefreshAfterMove === "function"){ window.hudRefreshAfterMove(); }
                else{ document.location.reload(); }
            });
        });
        </script>';
        exit();
    }

    if ((int) $_POST['elevateChoice'] !== 1) {
        return;
    }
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
