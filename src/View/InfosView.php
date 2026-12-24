<?php

namespace App\View;

use App\ReadModel\Matricule;
use Classes\Player;
use Classes\Str;
use App\Service\PlayerService;
use App\Service\RaceService;

class InfosView
{
    public static function renderInfos(Player $player): void
    {
        $player->get_data(false);


        $raceJson = (new RaceService())->getRaceData($player->data->race);


        $lastPostJson = json()->decode('forum', 'lastPosts');


        // Degenerate shape — no cached forum summary yet, or a bad JSON
        // file. Fall back to empty values so the profile still renders.
        $lastPostTime = $lastPostJson?->general?->time ?? 0;
        $lastPost     = $lastPostJson?->general?->text ?? '';

        if (!empty($lastPostJson->{$player->data->faction})) {

            if ($lastPostJson->{$player->data->faction}->time > $lastPostTime) {
                $lastPostTime = $lastPostJson->{$player->data->faction}->time;
                $lastPost = $lastPostJson->{$player->data->faction}->text;
            }
        }

        if (!empty($player->data->secretFaction) && !empty($lastPostJson->{$player->data->secretFaction})) {
            if ($lastPostJson->{$player->data->secretFaction}->time > $lastPostTime) {
                $lastPostTime = $lastPostJson->{$player->data->secretFaction}->time;
                $lastPost = $lastPostJson->{$player->data->secretFaction}->text;
            }
        }


        ob_start();


        echo '
    <div id="top-menu-button"><a id="index-banner" href="index.php?menu"><img src="img/ui/bg/index.webp" /></a></div>';


        $timeToNextTurn = Str::convert_time($player->data->nextTurnTime - time());
        $adminInfos = '';
        if ($player->id == $_SESSION['originalPlayerId']) {
            $_SESSION['nonewturn'] = false;
        } else if (isset($_SESSION['nonewturn']) && $_SESSION['nonewturn']) {
            $adminInfos = ' <a href="#" onclick="navigator.clipboard.writeText(\'session open ' . $player->id . ' -reactive\');" class="tx-danger" title="Nouveau Tour Désactivé (click to copy command)">⌀</a>';
        }

        echo '
    <table border="0" align="center">
        <tr>

            <td align="left" class="player-info">
                <a href="infos.php?targetId=' . $player->id . '">' . $player->data->name . '</a> (mat.' . Matricule::label($player) . ')<br />
                <!--sup>' . $raceJson->name . ' Rang ' . $player->data->rank . '</sup-->
                <sup>Prochain tour à <a href="#" id="next-turn-timer" title="dans ' . $timeToNextTurn . '">' . date('H:i', $player->data->nextTurnTime) . "</a>" . $adminInfos . '</sup>
            </td>
            <td>
                <div id="player-avatar" data-id="' . $player->id . '" data-new-mails="' . htmlspecialchars((string) json_encode($player->get_new_mails(all: true))) . '">
                    <a href="pnjs.php"><img src="' . $player->data->avatar . '" /></a>
                </div>
            </td>

            <td align="left" class="player-info">
                <a href="forum.php?lastPosts">Derniers messages</a> du <a href="forum.php">Forum</a><br />
                <sup><i>' . $lastPost . '</i></sup>
            </td>
        </tr>
    </table>
    ';


        echo Str::minify(ob_get_clean());
    }
}
