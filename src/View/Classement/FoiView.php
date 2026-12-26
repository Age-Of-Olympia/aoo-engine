<?php

namespace App\View\Classement;

use App\Service\PantheonService;
use App\Service\CultService;
use App\Service\AltarControlService;
use DateTimeImmutable;
use DateTimeZone;

class FoiView
{
    public const CACHE = 'datas/public/classements/foi.html';

    /** @param array<int,object> $players */
    public static function renderFoi(array $players=[]): void
    {
        echo '<h1>Classement de la Foi</h1>';

        RankingCache::serve(self::CACHE, __FILE__, static function (): void {
            $ranking = PantheonService::faithRanking((new AltarControlService())->seasonPlans());

            echo '
            <h2>Dieux les plus vénérés</h2>
            <table border="1" align="center" class="marbre" cellspacing="0">
            <tr>
                <th>#</th>
                <th>Dieu</th>
                <th>Affinité positive cumulée</th>
                <th>Fidèles</th>
                <th>Fidèle parmi les fidèles</th>
                <th>Plans contrôlés</th>
            </tr>';

            foreach ($ranking as $index => $row) {
                echo '
                <tr>
                    <td align="center">'. ($index + 1) .'</td>
                    <td><a href="infos.php?targetId='. $row['id'] .'">'. htmlspecialchars($row['name']) .'</a></td>
                    <td align="center">'. number_format($row['total_affinity'], 0, ',', ' ') .'</td>
                    <td align="center">'. $row['followers'] .'</td>
                    <td><a href="infos.php?targetId='. $row['top_id'] .'">'. htmlspecialchars($row['top_name']) .'</a></td>
                    <td>'. $row['controlled_plans'] .'</td>
                </tr>';
            }

            echo '</table><br /><h3>';
            $leaders = PantheonService::territorialLeaders($ranking);
            if (!$leaders) {
                echo "Aucun Dieu ne contrôle de plan actuellement.";
            } elseif (count($leaders) > 1) {
                echo "Aucun Dieu ne contrôle plus de plans que les autres.";
            } else {
                $name = htmlspecialchars($leaders[0]['name']);
                $count = $leaders[0]['controlled_plans'];
                echo "Le Dieu qui contrôle le plus de plans est $name avec $count "
                    . ($count === 1 ? 'plan contrôlé.' : 'plans contrôlés.');
            }
            echo '</h3><br />';
        });

        $nextDistribution = (new DateTimeImmutable('now', new DateTimeZone('Europe/Paris')))
            ->modify('first day of next month')
            ->setTime(0, 0);
        echo '<h3 class="faith-reward-countdown" data-faith-reward-countdown data-deadline="'
            . $nextDistribution->getTimestamp() . '">'
            . 'Temps restant avant la prochaine distribution de récompenses : '
            . '<span data-countdown-value></span></h3>';

        echo '<h2>Théologiens les plus érudits</h2>';
        $counts=CultService::db()->fetchAllKeyValue('SELECT g.player_id,COUNT(DISTINCT g.god_id)
            FROM player_gods g JOIN cults c ON c.god_id=g.god_id GROUP BY g.player_id');
        $rows=[];
        foreach ($players as $player) {
            if (isset($counts[$player->id])) {
                $row=clone $player;
                $row->discoveries=(int)$counts[$player->id];
                $rows[]=$row;
            }
        }
        // Stable sort preserves the common name/id order of get_player_list.
        usort($rows,static fn($a,$b)=>$b->discoveries <=> $a->discoveries);
        if ($rows) {
            PlayersTableView::render($rows);
        } else {
            echo '<p>Aucun joueur n’a encore découvert de divinité.</p>';
        }
    }
}
