<?php

namespace App\View;

use App\Action\DeathReport;
use Classes\Player;

final class DeathReportView
{
    /** @param list<DeathReport> $reports */
    public static function render(array $reports, Player $viewer): string
    {
        ob_start();

        foreach ($reports as $report) {
            echo '<b><font color="red">' . $report->headline() . '</font></b>';

            if ($report->outcome === DeathReport::KILLED) {
                echo '<div class="action-details">'
                    . 'Partage de ' . $report->xpShared . 'Xp'
                    . ($report->xpShared === 0 && $report->victimInactive ? ' (joueur inactif)' : '') . ':<br />';
                foreach ($report->xpGains as $gain) {
                    echo htmlspecialchars($gain['name']) . ' +' . $gain['xp'] . 'Xp' . ($gain['bonus'] ? ' bonus' : '') . '<br />';
                }
                echo '</div>';
            }
            if ($report->loot !== null) {
                echo '<div class="action-details">' . htmlspecialchars($report->loot) . '</div>';
            }

            // The board the viewer sees no longer holds the dead.
            OnHideReloadView::render($viewer);
        }

        return (string) ob_get_clean();
    }
}
